# LedgerGuard AI — Hybrid ERP & Applied AI Invoice Auditing Engine

[![CI](https://github.com/joaooliveiradev2505/ledgerguard_ai_applied/actions/workflows/ci.yml/badge.svg)](https://github.com/joaooliveiradev2505/ledgerguard_ai_applied/actions/workflows/ci.yml)

**LedgerGuard AI** is an Accounts Payable (AP) auditing system. It automates **Two-Way / Three-Way Matching** between unstructured PDF invoices and ERP Purchase Orders to catch overbilling, phantom line items, tax discrepancies and duplicate invoice payouts.

It is not a generic "chat-with-PDF" wrapper. LedgerGuard AI keeps three concerns separate: **semantic extraction (LLMs)**, **exact financial math (`Decimal`)** and **transactional state machines**. They communicate asynchronously through **idempotent webhooks signed with HMAC-SHA256**.

---

## Project Status

| Phase | Scope | Status |
| :-: | :--- | :-: |
| 1 | Core ERP & database (vendors, POs, invoices, audit runs, internal Tool API, upload queue) | ✅ Done |
| 2 | AI Engine & Tool Calling (FastAPI, PyMuPDF, Pydantic v2 schemas, `Decimal` math) | ✅ Done |
| 3 | Security, resilience & observability (bidirectional HMAC, idempotent webhook, LLM fallback, FinOps metrics) | ✅ Done |
| 4 | Evals suite & CI (18-PDF golden dataset, eval gate on every push) | ✅ Done |
| — | API test & security suite (user-error cases, MITM, SQLi, auth bypass, PDF signature validation) | ✅ Done |
| 5 | Operator UI (Vue 3 + Tailwind): invoice list, HITL review queue, FinOps dashboard | ⏳ Next |
| 6 | Full multi-container Docker setup (PHP-FPM, nginx, queue worker, healthchecks) | ⏳ Pending |
| 7 | Final polish (one-command setup, HITL demo GIF, DoD checklist) | ⏳ Pending |

---

## Architecture Overview

```text
[Frontend: Vue 3 + Pinia + Tailwind]          (Phase 5 — planned)
                 │
                 ▼ (REST API)
+-------------------------------------------------------+
|       CORE ERP & ORCHESTRATOR (Laravel 13 / PHP 8.3)  |
|  • Vendors, Purchase Orders, Invoices, State Machine  |
|  • PDF upload hardening (MIME + %PDF- magic bytes)    |
|  • Async Queue Jobs (DispatchInvoiceAuditJob + Retry) |
|  • Idempotent Webhook Receiver (HMAC-SHA256 + Locks)  |
|  • Protected Internal Tool API (POs, Duplicates, SKU) |
|  • FinOps Observability (Tokens, Cost USD, Latency)   |
+-------------------------------------------------------+
       │ (1. Signed Async Job)          ▲ (2. ERP Tool Calling)
       ▼                                │ (3. Signed Result Webhook)
+-------------------------------------------------------+
|          AI AUDIT ENGINE (Python 3.12 / FastAPI)      |
|  • PDF Text Extraction (PyMuPDF)                      |
|  • Structured Outputs (Pydantic v2 + Literal Quotes)  |
|  • Multi-Model Resilience (OpenAI -> Anthropic ->     |
|    Heuristic fallback)                                |
|  • Deterministic Decimal Math & HITL Risk Governance  |
|  • Automated Evals Suite (Golden Dataset + Recall CI) |
+-------------------------------------------------------+
```

### Key Engineering Highlights
- **No LLM arithmetic hallucinations:** LLMs only extract unstructured fields and align line descriptions. Python `Decimal` computes line totals, tax rates and quantity caps, and applies the >10% critical-variance threshold.
- **Cryptographic and idempotent boundaries:** Payloads are verified in both directions with `HMAC-SHA256` (`hash_equals` / `hmac.compare_digest`). An `X-Idempotency-Key` combined with row-level `SELECT ... FOR UPDATE` locking blocks replay attacks and prevents duplicate audit records when the network retries.
- **Hardened document intake:** Uploads must pass three checks: `mimes:pdf`, `mimetypes:application/pdf` and a `%PDF-` file-signature rule ([`PdfMagicBytes`](apps/erp-api/laravel/app/Rules/PdfMagicBytes.php)). Renamed binaries are rejected before they reach storage or the queue.
- **Evidence grounding against hallucinations:** Every flagged discrepancy must include a verbatim `evidence_quote` taken from the invoice.
- **Risk-aware Human-in-the-Loop (HITL):**
  - `auto_approve`: zero discrepancies, `confidence_score >= 0.95` and a `low`-risk vendor.
  - `human_review`: minor or medium discrepancies, missing PO, medium/high-risk vendor, or `confidence_score < 0.95`.
  - `auto_reject`: confirmed duplicate invoice, or a critical financial discrepancy above 10% of the PO total.
  - A human decision (`approved_by_human`) is **never overwritten** by a late AI webhook.

---

## Invoice Lifecycle

```text
POST /api/invoices ──► processing ──► (AI Engine audit) ──► auto_approved
     (202 Accepted)                                    ├──► needs_review ──► approved_by_human (Phase 5)
                                                       └──► rejected
```

| Endpoint | Auth | Purpose |
| :--- | :--- | :--- |
| `POST /api/invoices` | — (Sanctum planned in Phase 5) | Upload a PDF invoice (max 10 MB) and queue the audit |
| `POST /api/webhooks/audit-completed` | `X-Signature` (HMAC-SHA256) + `X-Idempotency-Key` | Receive the AI Engine result |
| `GET /api/internal/purchase-orders/{poNumber}` | `X-Internal-Token` | Tool: PO with vendor and line items |
| `GET /api/internal/invoices/check-duplicate` | `X-Internal-Token` | Tool: duplicate invoice detection |
| `GET /api/internal/vendors/{taxId}/history` | `X-Internal-Token` | Tool: vendor price history per SKU |
| `POST /v1/audits/process` (AI Engine :8001) | `X-Signature` (HMAC-SHA256) | Start an audit (called by the queue worker) |

---

## Quality & Testing

### Test suites

| Suite | Tool | Coverage | Result |
| :--- | :--- | :--- | :-: |
| ERP API (`apps/erp-api/laravel/tests`) | PHPUnit 12 | Upload, Tool API, webhook HMAC & idempotency, user-error cases, security | **17 tests · 102 assertions** ✅ |
| AI Engine (`apps/ai-engine/tests`) | Pytest | Audit pipeline, schemas, HMAC, health, evals | **9 tests** ✅ |
| Golden dataset (`apps/ai-engine/evals`) | Eval runner | 18 synthetic PDFs, CI quality gate | **100%** ✅ |

### API test & security suite

[`ChaosUserAndSecurityTest`](apps/erp-api/laravel/tests/Feature/ChaosUserAndSecurityTest.php) checks the API against realistic usage and attacks. Each step writes structured logs. Full report with captured logs: **[`docs/API_TESTING.md`](docs/API_TESTING.md)**.

| Scenario | Expected | Result |
| :--- | :--- | :-: |
| Full happy path (upload → queue → Tool API → signed webhook) | `auto_approved` | ✅ |
| Intentional break (asserting a synchronous `200`) | Documented failure, CI stays green | ✅ |
| String instead of file / renamed binary / MIME bypass | `422` + `invalid file signature` | ✅ |
| 15 MB scanned PDF (10 MB limit) | `422`, nothing stored or queued | ✅ |
| Malformed signed webhook + AI Engine `503` outage | `422` on 7 fields / queue retry with backoff | ✅ |
| MITM payload tampering | `401 Invalid webhook signature` | ✅ |
| Internal API auth bypass & header confusion | `401` | ✅ |
| SQL injection probes on Tool API | Neutralized (`404` / `duplicate: false`) | ✅ |
| Late webhook vs. human decision | `approved_by_human` preserved | ✅ |

### Automated evals (golden dataset benchmark)

LedgerGuard AI includes an automated **18-PDF golden dataset** (`apps/ai-engine/evals/`). It covers clean invoices, unit price inflation, phantom items, quantity overruns, tax/arithmetic mismatches, missing POs and duplicate invoices.

| Metric | Latest Score | CI Gate |
| :--- | :---: | :---: |
| **Schema Adherence Rate** | **100.00%** | `>= 99.0%` |
| **Discrepancy Recall** | **100.00%** | `>= 95.0%` |
| **False Positive Rate** | **0.00%** | `<= 5.0%` |
| **Decision Accuracy** | **100.00%** | `>= 95.0%` |
| **Evidence Grounding (Non-Hallucination)** | **100.00%** | `100.0%` |

Full breakdown: [`apps/ai-engine/evals/eval_report.md`](apps/ai-engine/evals/eval_report.md).

### CI

[`.github/workflows/ci.yml`](.github/workflows/ci.yml) runs PHPUnit, Pytest and the evals gate on every push to `main` / `feat/**` and on every pull request.

---

## Repository Structure (Monorepo)

```text
ledgerguard-ai/
├── apps/
│   ├── erp-api/laravel/     # Core ERP, queues, Tool API & idempotent webhooks (PHP 8.3 / Laravel 13)
│   └── ai-engine/           # FastAPI audit service, ERP tools, LLM fallback & evals (Python 3.12)
├── docs/
│   └── API_TESTING.md       # API test & security report with captured logs
├── storage/invoices/        # Shared invoice PDF storage volume
├── docker-compose.yml       # MySQL 8, Redis 7 and AI Engine (full stack in Phase 6)
└── .github/workflows/ci.yml # PHPUnit + Pytest + evals gate
```

---

## Running Locally

### Prerequisites
PHP 8.3 + Composer, Python 3.12, and MySQL 8 (local, or via `docker compose up -d mysql redis`).

> [!NOTE]
> No LLM API keys are needed for local testing. Without `OPENAI_API_KEY` / `ANTHROPIC_API_KEY`, the AI Engine uses the deterministic `heuristic` extractor and still runs the full audit pipeline.

### 1. Core ERP (Laravel 13)
```bash
cd apps/erp-api/laravel
cp .env.example .env && php artisan key:generate
# Set DB_* (MySQL), INTERNAL_API_TOKEN, WEBHOOK_HMAC_SECRET and AI_ENGINE_URL=http://127.0.0.1:8001
composer install
php artisan migrate --seed       # 10 vendors + 25 purchase orders
php artisan test                 # 17 tests
```

### 2. AI Audit Engine (FastAPI)
```bash
cd apps/ai-engine
python3 -m venv .venv && source .venv/bin/activate
pip install -r requirements.txt
pytest                           # 9 tests
python evals/generate_dataset.py # generates the 18 golden PDFs
python evals/run_evals.py        # runs the benchmark
```

### 3. End-to-end flow (3 terminals)
```bash
# Terminal 1 — ERP API
cd apps/erp-api/laravel && php artisan serve --port=8000
# Terminal 2 — Queue worker
cd apps/erp-api/laravel && php artisan queue:work
# Terminal 3 — AI Engine
cd apps/ai-engine && .venv/bin/uvicorn app.main:app --port 8001 --reload
```

Upload a sample invoice (price-inflation case from the golden dataset):
```bash
curl -X POST http://127.0.0.1:8000/api/invoices \
  -H "Accept: application/json" \
  -F "file=@apps/ai-engine/evals/dataset/pdfs/PRC-01.pdf"
```

Inspect the result:
```bash
cd apps/erp-api/laravel
php artisan tinker --execute="dump(App\Models\Invoice::with('auditRuns.discrepancies')->latest()->first()->toArray());"
```

> [!IMPORTANT]
> `WEBHOOK_HMAC_SECRET` and `INTERNAL_API_TOKEN` must be the same in Laravel and in the AI Engine. Otherwise the signed calls are rejected with `401`.
