"""Retry/backoff policy shared by every outbound HTTP call of the AI Engine (built on tenacity).

Rules:
- Short, granular timeouts (connect / read / write / pool) so a slow dependency fails fast.
- Retry ONLY transient failures: timeouts, network errors and 429/5xx. Never 4xx (contract/data errors).
- Exponential backoff with jitter, so many workers do not hit the ERP in the same millisecond.
- A total time budget per call (`stop_before_delay`), so retries can never hold a worker longer than it.
- Honors `Retry-After` on 429/503 (capped by `backoff_max_s`).
"""

from __future__ import annotations

import time
from dataclasses import dataclass
from typing import Callable

import httpx
from tenacity import (
    RetryCallState,
    Retrying,
    retry_if_exception,
    stop_after_attempt,
    stop_before_delay,
    wait_exponential_jitter,
)

RETRYABLE_STATUS = frozenset({429, 500, 502, 503, 504})


@dataclass(frozen=True)
class RetryPolicy:
    max_attempts: int = 3
    backoff_initial_s: float = 0.5
    backoff_max_s: float = 4.0
    total_budget_s: float = 8.0


def is_retryable_error(exc: BaseException) -> bool:
    """Transient = worth retrying. 400/401/403/404/422 are logic/data errors and fail immediately."""
    if isinstance(exc, (httpx.TimeoutException, httpx.NetworkError, httpx.RemoteProtocolError)):
        return True
    if isinstance(exc, httpx.HTTPStatusError):
        return exc.response.status_code in RETRYABLE_STATUS
    return False


class _WaitRetryAfterOrJitter:
    """Uses the server's Retry-After header when present, otherwise exponential backoff + jitter."""

    def __init__(self, policy: RetryPolicy):
        self._max = policy.backoff_max_s
        self._fallback = wait_exponential_jitter(multiplier=policy.backoff_initial_s, max=policy.backoff_max_s)

    def __call__(self, retry_state: RetryCallState) -> float:
        exc = retry_state.outcome.exception() if retry_state.outcome else None
        if isinstance(exc, httpx.HTTPStatusError):
            raw = exc.response.headers.get("Retry-After", "").strip()
            if raw.isdigit():
                return min(float(raw), self._max)
        return self._fallback(retry_state)


def build_retrying(policy: RetryPolicy, sleep: Callable[[float], None] = time.sleep) -> Retrying:
    return Retrying(
        stop=stop_after_attempt(policy.max_attempts) | stop_before_delay(policy.total_budget_s),
        wait=_WaitRetryAfterOrJitter(policy),
        retry=retry_if_exception(is_retryable_error),
        sleep=sleep,
        reraise=True,
    )


def attempts_made(retrying: Retrying) -> int:
    return int(retrying.statistics.get("attempt_number", 1))
