# API Testing Report — LedgerGuard AI (ERP API)

> Suite: [`tests/Feature/ChaosUserAndSecurityTest.php`](../apps/erp-api/laravel/tests/Feature/ChaosUserAndSecurityTest.php)
> Runtime: PHPUnit 12.5 · PHP 8.3 · SQLite in-memory · Last run: 2026-12-18
> Result: **6 tests · 43 assertions · all passing** (full Laravel suite: **18 tests · 104 assertions**)

This suite checks the ERP API against realistic usage: one happy path, one intentional failure, three cases of user error or integration failure, and a set of security checks. Each step writes a structured log line to `STDERR` and to `storage/logs/laravel.log`.

## How to run

```bash
cd apps/erp-api/laravel
./vendor/bin/phpunit tests/Feature/ChaosUserAndSecurityTest.php --testdox
# Structured trace lines:
cat storage/logs/laravel.log
```

## Test matrix

| # | Scenario | Category | Expected behavior | Result |
| :-: | :--- | :--- | :--- | :-: |
| 1 | Full happy path: upload → queue → Tool API → signed webhook | Happy path | `202 processing` → `auto_approved` | ✅ |
| 2 | Asserting a synchronous `200 auto_approved` on upload | Intentional break | Assertion fails (captured with `expectException`) | ✅ |
| 3A | User sends a string instead of a file | User error | `422` on `file` | ✅ |
| 3B | User renames a Windows binary to `.pdf` (MIME spoof, real temp file) | User error | `422` (`mimes` + `mimetypes` + `PdfMagicBytes`) | ✅ |
| 3C | MIME check bypassed (file reports `application/pdf`, content is binary) | User error / defense in depth | `422 invalid file signature` (from `PdfMagicBytes` only) | ✅ |
| 4 | User uploads a 15 MB scanned PDF (limit 10 MB) | User error | `422`, no DB row, no job queued | ✅ |
| 5A | Signed webhook with invalid data (bad id, score > 1, negative impact, empty quote) | Integration failure | `422` on 7 fields | ✅ |
| 5B | AI Engine returns `503` during job dispatch | Integration failure | `RequestException` → queue retry (3 tries, backoff 10/30/60s) | ✅ |
| S1 | MITM payload tampering (`auto_reject` → `auto_approve`, original signature reused) | Security | `401 Invalid webhook signature` | ✅ |
| S2 | Internal API with no token / `Authorization: Bearer` instead of `X-Internal-Token` | Security | `401` | ✅ |
| S3 | SQL injection probes on `/internal/purchase-orders` and `check-duplicate` | Security | `404` / `duplicate: false` (Eloquent bindings) | ✅ |
| S4 | Late signed webhook trying to overwrite an `approved_by_human` invoice | Security / state integrity | Status stays `approved_by_human` | ✅ |

## Captured logs

```log
[CASE_1_UPLOAD] {"http_status":202,"body":{"status":"processing","idempotency_key":"84d7d58f-...","id":1}}
[CASE_1_INTERNAL_TOOL_PO] {"http_status":200,"po_number":"PO-2026-0001","total":"9700.00"}
[CASE_1_WEBHOOK_RESULT] {"http_status":200,"body":{"status":"processed","audit_run_id":1,"invoice_status":"auto_approved"}}
[CASE_2_INTENTIONAL_BREAK] {"actual_http_status":202,"actual_invoice_state":"processing","forced_expectation":"auto_approved (synchronous — impossible on async queue!)"}
[CASE_3A_STRING_INSTEAD_OF_FILE] {"http_status":422,"errors":{"file":["The file field must be a file.","The file field must be a file of type: pdf."]}}
[CASE_3B_RENAMED_NON_PDF_MIME_SPOOF] {"http_status":422,"errors":{"file":["The file field must be a file of type: pdf.","The file field must be a file of type: application/pdf.","The file is not a valid PDF document (invalid file signature)."]}}
[CASE_3C_FINFO_BYPASS_MAGIC_BYTES] {"reported_mime":"application/pdf","http_status":422,"errors":{"file":["The file is not a valid PDF document (invalid file signature)."]}}
[CASE_4_OVERSIZED_PDF] {"uploaded_kb":15360,"limit_kb":10240,"http_status":422,"errors":{"file":["The file field must not be greater than 10240 kilobytes."]}}
[CASE_5A_INVALID_WEBHOOK_SCHEMA] {"http_status":422,"validation_errors":["invoice_id","confidence_score","decision","discrepancies.0.type","discrepancies.0.severity","discrepancies.0.financial_impact","discrepancies.0.evidence_quote"]}
[CASE_5B_AI_ENGINE_503_RETRY_TRIGGERED] {"exception":"RequestException","status_code":503,"job_max_tries":3,"job_backoff":[10,30,60]}
[SEC_1_MITM_PAYLOAD_TAMPERING] {"http_status":401,"response":{"message":"Invalid webhook signature"}}
[SEC_2_INTERNAL_API_AUTH_BYPASS] {"no_token_status":401,"header_confusion_status":401}
[SEC_3_SQL_INJECTION_PROBES] {"po_sqli_status":404,"duplicate_sqli_status":200,"duplicate_sqli_body":{"duplicate":false,"existing_invoice_id":null,"status":null}}
[SEC_4_HUMAN_DECISION_IMMUTABILITY] {"webhook_http_status":200,"webhook_decision":"auto_reject","final_invoice_status":"approved_by_human"}
```

## Upload hardening (Case 3B fix)

`POST /api/invoices` now runs three checks in sequence ([`InvoiceController`](../apps/erp-api/laravel/app/Http/Controllers/Api/InvoiceController.php)):

1. `mimes:pdf`: the extension guessed from the content must be `pdf`.
2. `mimetypes:application/pdf`: the MIME type detected by `finfo` must be `application/pdf`.
3. [`PdfMagicBytes`](../apps/erp-api/laravel/app/Rules/PdfMagicBytes.php): the first 5 bytes must be `%PDF-` (ISO 32000 signature). This works even if MIME detection is fooled or misconfigured.

Invalid files are rejected **before** they are written to storage or queued. The AI Engine never receives files it cannot parse.

## Lessons learned

- **`UploadedFile::fake()` can hide MIME spoofing.** Laravel's fake file reports its MIME type from the file *name* (`MimeType::from($name)`), so a renamed binary looks like a valid PDF in tests. The first version of Case 3B was accepted (`202`) because of this. That result is now covered by Case 3C and blocked by `PdfMagicBytes`. MIME validation tests should also use a real temporary file (`new UploadedFile($path, 'x.pdf', null, null, true)`) so that `finfo` reads the actual bytes.
- **Intentional failures should not break CI.** Case 2 keeps the deliberate wrong assertion but wraps it in `expectException(AssertionFailedError::class)`. This documents the async contract (`202 processing`) without failing the pipeline.

## Known gaps / next steps

- `POST /api/invoices` has no authentication or rate limiting yet. It will be added with the Phase 5 operator UI (Sanctum + `throttle`).
- Encrypted or structurally corrupted PDFs (valid `%PDF-` header but broken body) still reach the AI Engine. They are handled there by PyMuPDF and the heuristic fallback.
- The Tool API (`X-Internal-Token`) uses a single static shared secret. Token rotation and network isolation will come with Phase 6 (Docker internal network).
