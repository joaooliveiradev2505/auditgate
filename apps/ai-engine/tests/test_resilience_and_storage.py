from __future__ import annotations

import httpx
import pymupdf
import pytest

from app.config import Settings
from app.schemas import AuditRequest
from app.services.llm_auditor import AuditOrchestrator
from app.services.pdf_extractor import DocumentFetchError, extract_text_from_source
from app.tools.erp_client import ErpContractError, ErpToolClient, ErpUnavailableError


def _build_pdf_bytes(text: str) -> bytes:
    doc = pymupdf.open()
    page = doc.new_page()
    page.insert_text((50, 72), text)
    pdf_bytes = doc.tobytes()
    doc.close()
    return pdf_bytes


def test_erp_client_retries_transient_503_and_succeeds_without_retrying_404() -> None:
    calls = {"po": 0, "missing": 0}
    sleeps: list[float] = []

    def handler(request: httpx.Request) -> httpx.Response:
        if "PO-2026-0001" in str(request.url):
            calls["po"] += 1
            if calls["po"] < 3:
                return httpx.Response(503, json={"message": "temporary DB spike"})
            return httpx.Response(200, json={"po_number": "PO-2026-0001", "total_amount": "100.00", "items": []})

        calls["missing"] += 1
        return httpx.Response(404, json={"message": "PO not found"})

    settings = Settings(internal_api_token="t", erp_max_attempts=3, erp_backoff_initial_s=0.1, erp_backoff_max_s=0.5)
    client = ErpToolClient(settings=settings, transport=httpx.MockTransport(handler), sleep=sleeps.append)

    po = client.get_purchase_order("PO-2026-0001")
    assert po is not None and po["po_number"] == "PO-2026-0001"
    assert calls["po"] == 3
    assert len(sleeps) == 2

    # 404 is a valid business outcome -> must NOT be retried
    missing = client.get_purchase_order("PO-2026-9999")
    assert missing is None
    assert calls["missing"] == 1


def test_erp_client_does_not_retry_401_contract_errors() -> None:
    attempts = 0

    def handler(_: httpx.Request) -> httpx.Response:
        nonlocal attempts
        attempts += 1
        return httpx.Response(401, json={"message": "Unauthorized"})

    settings = Settings(internal_api_token="wrong", erp_max_attempts=3)
    client = ErpToolClient(settings=settings, transport=httpx.MockTransport(handler), sleep=lambda _: None)

    with pytest.raises(ErpContractError):
        client.check_duplicate_invoice("12345678000190", "NF-1001")

    assert attempts == 1


def test_orchestrator_fails_closed_to_human_review_when_erp_times_out() -> None:
    attempts = 0

    def timeout_handler(request: httpx.Request) -> httpx.Response:
        nonlocal attempts
        attempts += 1
        raise httpx.ReadTimeout("MySQL lock timeout", request=request)

    settings = Settings(
        internal_api_token="t",
        openai_api_key="",
        anthropic_api_key="",
        erp_max_attempts=3,
        erp_backoff_initial_s=0.05,
        erp_backoff_max_s=0.1,
        erp_total_budget_s=5.0,
    )
    erp = ErpToolClient(settings=settings, transport=httpx.MockTransport(timeout_handler), sleep=lambda _: None)
    orch = AuditOrchestrator(erp_client=erp, settings=settings)

    invoice_text = (
        "INVOICE #: NF-1001\n"
        "CNPJ: 12.345.678/0001-90\n"
        "PO: PO-2026-0001\n"
        "SRV-CLD-01 | Managed Kubernetes Cluster | Qty: 1 | Unit: 1250.00 | Tax: 5.00%\n"
        "TOTAL AMOUNT: R$ 1250.00\n"
    )

    result, _ = orch.run_audit(invoice_text)

    assert attempts == 3
    assert result.decision == "human_review"
    assert result.confidence_score <= 0.5
    assert "ERP tools unavailable" in result.reasoning_summary


def test_presigned_url_extraction_and_ssrf_protection() -> None:
    pdf_bytes = _build_pdf_bytes("INVOICE #: NF-777\nPO: PO-2026-0001\nTOTAL AMOUNT: R$ 500.00")

    def s3_handler(request: httpx.Request) -> httpx.Response:
        if request.url.host == "minio":
            return httpx.Response(200, content=pdf_bytes, headers={"Content-Type": "application/pdf"})
        return httpx.Response(404)

    settings = Settings(allowed_document_hosts=("minio", "*.amazonaws.com"), allow_local_file_paths=False)

    text = extract_text_from_source(
        file_url="http://minio:9000/ledgerguard-invoices/invoices/inv-777.pdf?X-Amz-Signature=abc",
        settings=settings,
        transport=httpx.MockTransport(s3_handler),
    )
    assert "NF-777" in text

    # SSRF attempt against cloud metadata endpoint -> blocked before network call
    with pytest.raises(DocumentFetchError, match="ALLOWED_DOCUMENT_HOSTS"):
        extract_text_from_source(
            file_url="http://169.254.169.254/latest/meta-data/iam/security-credentials/",
            settings=settings,
            transport=httpx.MockTransport(s3_handler),
        )

    # Local path disabled in cloud mode -> blocked
    with pytest.raises(DocumentFetchError, match="ALLOW_LOCAL_FILE_PATHS"):
        extract_text_from_source(file_path="/etc/passwd", settings=settings)


def test_audit_request_accepts_presigned_url_without_file_path() -> None:
    req = AuditRequest(
        invoice_id=42,
        file_url="https://bucket.s3.amazonaws.com/invoices/42.pdf?X-Amz-Signature=xyz",
        callback_url="http://erp-api:8000/api/webhooks/audit-completed",
    )
    assert req.file_url is not None and req.file_path is None

    with pytest.raises(ValueError, match="file_url"):
        AuditRequest(invoice_id=42, callback_url="http://erp-api:8000/api/webhooks/audit-completed")
