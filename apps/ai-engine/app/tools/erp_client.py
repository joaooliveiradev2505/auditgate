from __future__ import annotations

import logging
import time
from functools import lru_cache
from typing import Any, Callable
from urllib.parse import quote

import httpx

from app.config import Settings, get_settings
from app.resilience import RetryPolicy, attempts_made, build_retrying, is_retryable_error

logger = logging.getLogger("ledgerguard.erp_client")


class ErpToolError(Exception):
    """Base error for ERP Tool Calling failures. The orchestrator fails closed (human_review) on it."""


class ErpUnavailableError(ErpToolError):
    """Transient failure (timeouts, network, 5xx/429) that persisted after all retries / time budget."""


class ErpContractError(ErpToolError):
    """Non-retryable 4xx (bad token, validation error): a configuration or contract bug, not a blip."""


class ErpToolClient:
    """Client for the Core ERP (Laravel) internal Tools.

    - One reusable httpx.Client (connection pooling) with granular timeouts.
    - tenacity retries (exponential backoff + jitter) only for transient failures.
    - Total time budget per call, so a slow ERP never holds an AI worker indefinitely.
    """

    def __init__(
        self,
        settings: Settings | None = None,
        transport: httpx.BaseTransport | None = None,
        sleep: Callable[[float], None] = time.sleep,
    ):
        self.settings = settings or get_settings()
        self.policy = RetryPolicy(
            max_attempts=self.settings.erp_max_attempts,
            backoff_initial_s=self.settings.erp_backoff_initial_s,
            backoff_max_s=self.settings.erp_backoff_max_s,
            total_budget_s=self.settings.erp_total_budget_s,
        )
        self._sleep = sleep
        self._client = httpx.Client(
            base_url=self.settings.erp_internal_base_url.rstrip("/") + "/",
            headers={"X-Internal-Token": self.settings.internal_api_token, "Accept": "application/json"},
            timeout=httpx.Timeout(
                connect=self.settings.erp_connect_timeout_s,
                read=self.settings.erp_read_timeout_s,
                write=self.settings.erp_write_timeout_s,
                pool=self.settings.erp_pool_timeout_s,
            ),
            transport=transport,
        )

    def close(self) -> None:
        self._client.close()

    def __enter__(self) -> "ErpToolClient":
        return self

    def __exit__(self, *_: object) -> None:
        self.close()

    def _get(self, operation: str, path: str, params: dict[str, Any] | None = None, allow_404: bool = False) -> Any:
        retrying = build_retrying(self.policy, sleep=self._sleep)

        def attempt() -> Any:
            resp = self._client.get(path, params=params)
            # 404 is a valid business answer (e.g. PO not found), never an error to retry.
            if allow_404 and resp.status_code == 404:
                return None
            resp.raise_for_status()
            return resp.json()

        started = time.monotonic()
        try:
            return retrying(attempt)
        except httpx.HTTPStatusError as exc:
            attempts = attempts_made(retrying)
            elapsed = time.monotonic() - started
            status = exc.response.status_code
            if is_retryable_error(exc):
                logger.warning("ERP %s unavailable: HTTP %s after %s attempt(s) in %.2fs", operation, status, attempts, elapsed)
                raise ErpUnavailableError(f"{operation}: HTTP {status} after {attempts} attempt(s)") from exc
            logger.error("ERP %s contract error: HTTP %s", operation, status)
            raise ErpContractError(f"{operation}: HTTP {status}") from exc
        except httpx.HTTPError as exc:
            attempts = attempts_made(retrying)
            elapsed = time.monotonic() - started
            logger.warning("ERP %s unavailable: %s after %s attempt(s) in %.2fs", operation, type(exc).__name__, attempts, elapsed)
            raise ErpUnavailableError(f"{operation}: {type(exc).__name__} after {attempts} attempt(s)") from exc

    def get_purchase_order(self, po_number: str) -> dict[str, Any] | None:
        return self._get("get_purchase_order", f"purchase-orders/{quote(po_number, safe='')}", allow_404=True)

    def check_duplicate_invoice(self, vendor_tax_id: str, invoice_number: str) -> dict[str, Any]:
        return self._get(
            "check_duplicate_invoice",
            "invoices/check-duplicate",
            params={"vendor_tax_id": vendor_tax_id, "invoice_number": invoice_number},
        )

    def get_vendor_price_history(self, vendor_tax_id: str, sku: str | None = None) -> dict[str, Any]:
        return self._get(
            "get_vendor_price_history",
            f"vendors/{quote(vendor_tax_id, safe='')}/history",
            params={"sku": sku} if sku else None,
        )


@lru_cache(maxsize=4)
def get_shared_erp_client(settings: Settings) -> ErpToolClient:
    """Process-wide client per settings, so the connection pool is reused across audits."""
    return ErpToolClient(settings=settings)
