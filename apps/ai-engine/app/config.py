import os
from dataclasses import dataclass, field


def _env(name: str, default: str) -> str:
    return os.getenv(name, default)


def _env_float(name: str, default: float) -> float:
    return float(os.getenv(name, str(default)))


def _env_int(name: str, default: int) -> int:
    return int(os.getenv(name, str(default)))


def _env_csv(name: str, default: str) -> tuple[str, ...]:
    return tuple(h.strip().lower() for h in os.getenv(name, default).split(",") if h.strip())


def _env_bool(name: str, default: bool) -> bool:
    return os.getenv(name, str(default)).strip().lower() in {"1", "true", "yes", "on"}


@dataclass(frozen=True)
class Settings:
    """Settings are read from the environment at instantiation time (not import time)."""

    webhook_hmac_secret: str = field(default_factory=lambda: _env("WEBHOOK_HMAC_SECRET", "dev-hmac-secret-123"))
    internal_api_token: str = field(default_factory=lambda: _env("INTERNAL_API_TOKEN", "dev-internal-token-123"))
    erp_internal_base_url: str = field(
        default_factory=lambda: _env("ERP_INTERNAL_BASE_URL", "http://127.0.0.1:8000/api/internal")
    )
    openai_api_key: str = field(default_factory=lambda: _env("OPENAI_API_KEY", ""))
    anthropic_api_key: str = field(default_factory=lambda: _env("ANTHROPIC_API_KEY", ""))
    primary_llm_model: str = field(default_factory=lambda: _env("PRIMARY_LLM_MODEL", "gpt-4o-mini"))
    fallback_llm_model: str = field(default_factory=lambda: _env("FALLBACK_LLM_MODEL", "claude-3-5-haiku-latest"))
    prompt_version: str = field(default_factory=lambda: _env("PROMPT_VERSION", "v1.0.0"))

    # ERP Tool Calling (FastAPI -> Laravel): internal network, fast DB lookups -> short timeouts.
    erp_connect_timeout_s: float = field(default_factory=lambda: _env_float("ERP_CONNECT_TIMEOUT_S", 2.0))
    erp_read_timeout_s: float = field(default_factory=lambda: _env_float("ERP_READ_TIMEOUT_S", 5.0))
    erp_write_timeout_s: float = field(default_factory=lambda: _env_float("ERP_WRITE_TIMEOUT_S", 2.0))
    erp_pool_timeout_s: float = field(default_factory=lambda: _env_float("ERP_POOL_TIMEOUT_S", 2.0))
    erp_max_attempts: int = field(default_factory=lambda: _env_int("ERP_MAX_ATTEMPTS", 3))
    erp_backoff_initial_s: float = field(default_factory=lambda: _env_float("ERP_BACKOFF_INITIAL_S", 0.5))
    erp_backoff_max_s: float = field(default_factory=lambda: _env_float("ERP_BACKOFF_MAX_S", 4.0))
    erp_total_budget_s: float = field(default_factory=lambda: _env_float("ERP_TOTAL_BUDGET_S", 8.0))

    # Invoice document retrieval (presigned Object Storage URL, or local path in dev).
    allowed_document_hosts: tuple[str, ...] = field(
        default_factory=lambda: _env_csv("ALLOWED_DOCUMENT_HOSTS", "localhost,127.0.0.1,minio")
    )
    allow_local_file_paths: bool = field(default_factory=lambda: _env_bool("ALLOW_LOCAL_FILE_PATHS", True))
    document_max_bytes: int = field(default_factory=lambda: _env_int("DOCUMENT_MAX_BYTES", 10 * 1024 * 1024))
    document_connect_timeout_s: float = field(default_factory=lambda: _env_float("DOCUMENT_CONNECT_TIMEOUT_S", 2.0))
    document_read_timeout_s: float = field(default_factory=lambda: _env_float("DOCUMENT_READ_TIMEOUT_S", 10.0))


def get_settings() -> Settings:
    return Settings()
