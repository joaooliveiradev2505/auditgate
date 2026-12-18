from __future__ import annotations

from pathlib import Path
from urllib.parse import urlparse

import httpx
import pymupdf

from app.config import Settings, get_settings
from app.resilience import RetryPolicy, build_retrying


class DocumentFetchError(Exception):
    """Raised when an invoice PDF cannot be fetched or fails SSRF / signature / size checks."""


def _is_allowed_host(hostname: str, allowed_hosts: tuple[str, ...]) -> bool:
    host = hostname.lower()
    for pattern in allowed_hosts:
        if pattern == "*":
            return True
        if pattern.startswith("*.") and (host == pattern[2:] or host.endswith(pattern[1:])):
            return True
        if host == pattern:
            return True
    return False


def download_pdf_from_presigned_url(
    url: str,
    settings: Settings | None = None,
    transport: httpx.BaseTransport | None = None,
) -> bytes:
    """Downloads a PDF from a presigned Object Storage URL (S3 / MinIO) with SSRF & size guards."""
    cfg = settings or get_settings()
    parsed = urlparse(url)

    if parsed.scheme not in {"http", "https"} or not parsed.hostname:
        raise DocumentFetchError(f"Invalid document URL scheme or host: {url}")

    if not _is_allowed_host(parsed.hostname, cfg.allowed_document_hosts):
        raise DocumentFetchError(
            f"Document host '{parsed.hostname}' is not in ALLOWED_DOCUMENT_HOSTS {cfg.allowed_document_hosts}."
        )

    policy = RetryPolicy(max_attempts=3, backoff_initial_s=0.3, backoff_max_s=2.0, total_budget_s=12.0)
    timeout = httpx.Timeout(
        connect=cfg.document_connect_timeout_s,
        read=cfg.document_read_timeout_s,
        write=2.0,
        pool=2.0,
    )

    with httpx.Client(timeout=timeout, follow_redirects=False, transport=transport) as client:

        def _fetch() -> bytes:
            with client.stream("GET", url) as resp:
                resp.raise_for_status()
                chunks: list[bytes] = []
                total = 0
                for chunk in resp.iter_bytes():
                    total += len(chunk)
                    if total > cfg.document_max_bytes:
                        raise DocumentFetchError(
                            f"Invoice PDF exceeds maximum size ({cfg.document_max_bytes} bytes)."
                        )
                    chunks.append(chunk)
                return b"".join(chunks)

        retrying = build_retrying(policy)
        pdf_bytes = retrying(_fetch)

    if not pdf_bytes.startswith(b"%PDF-"):
        raise DocumentFetchError("Downloaded object is not a valid PDF (missing %PDF- signature).")

    return pdf_bytes


def extract_text_from_pdf_bytes(pdf_bytes: bytes) -> str:
    """Extracts raw text from in-memory PDF bytes without touching shared local disk."""
    if not pdf_bytes.startswith(b"%PDF-"):
        raise DocumentFetchError("Provided bytes do not start with a %PDF- header.")

    pages: list[str] = []
    with pymupdf.open(stream=pdf_bytes, filetype="pdf") as doc:
        for page in doc:
            text = page.get_text("text").strip()
            if text:
                pages.append(text)
    return "\n\n".join(pages)


def extract_text_from_pdf(file_path: str | Path) -> str:
    """Extrai o texto bruto de todas as páginas de um PDF local preservando quebras de linha."""
    path = Path(file_path)
    if not path.exists():
        raise FileNotFoundError(f"Invoice PDF not found at: {path}")

    pages: list[str] = []
    with pymupdf.open(path) as doc:
        for page in doc:
            text = page.get_text("text").strip()
            if text:
                pages.append(text)

    return "\n\n".join(pages)


def extract_text_from_source(
    *,
    file_url: str | None = None,
    file_path: str | Path | None = None,
    settings: Settings | None = None,
    transport: httpx.BaseTransport | None = None,
) -> str:
    """Prefers presigned Object Storage URL (cloud-native); falls back to local file_path in dev."""
    cfg = settings or get_settings()
    if file_url:
        pdf_bytes = download_pdf_from_presigned_url(file_url, settings=cfg, transport=transport)
        return extract_text_from_pdf_bytes(pdf_bytes)

    if file_path:
        if not cfg.allow_local_file_paths:
            raise DocumentFetchError("Local file_path access is disabled (ALLOW_LOCAL_FILE_PATHS=false).")
        return extract_text_from_pdf(file_path)

    raise DocumentFetchError("Neither file_url nor file_path was provided.")
