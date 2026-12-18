#!/usr/bin/env python3
"""
Automated Evals Suite Runner — AuditGate
Executa os 18 casos do Golden Dataset (PDFs reais) contra o AuditOrchestrator e mede:
- Schema Adherence Rate (%)
- Decision Accuracy (%)
- Discrepancy Recall (%)
- False Positive Rate (%)
- Evidence Grounding / Non-Hallucination Rate (%)
- Latency P95 (ms) & Mean Cost (USD)
"""

import json
import math
import sys
from pathlib import Path
from typing import Any
import httpx

ROOT_DIR = Path(__file__).resolve().parent.parent
if str(ROOT_DIR) not in sys.path:
    sys.path.insert(0, str(ROOT_DIR))

from app.config import get_settings
from app.services.llm_auditor import AuditOrchestrator
from app.services.pdf_extractor import extract_text_from_pdf
from app.tools.erp_client import ErpToolClient
from evals.generate_dataset import DATASET_DIR, GROUND_TRUTH_PATH, generate_golden_dataset

REPORT_MD_PATH = Path(__file__).resolve().parent / "eval_report.md"
RESULTS_JSON_PATH = Path(__file__).resolve().parent / "eval_results.json"


def _build_eval_erp_transport(ground_truth: dict[str, Any]) -> httpx.MockTransport:
    pos = ground_truth["mock_purchase_orders"]
    dups = {(d["vendor_tax_id"], d["invoice_number"]) for d in ground_truth["existing_duplicates"]}

    def handler(request: httpx.Request) -> httpx.Response:
        url_str = str(request.url)
        if "/invoices/check-duplicate" in url_str:
            tax_id = request.url.params.get("vendor_tax_id", "")
            inv_no = request.url.params.get("invoice_number", "")
            is_dup = (tax_id, inv_no) in dups
            return httpx.Response(200, json={"duplicate": is_dup, "existing_invoice_id": 501 if is_dup else None})

        if "/purchase-orders/" in url_str:
            po_num = url_str.rsplit("/purchase-orders/", 1)[-1].split("?")[0]
            if po_num in pos:
                return httpx.Response(200, json=pos[po_num])
            return httpx.Response(404, json={"message": "PO not found"})

        return httpx.Response(200, json={"history": []})

    return httpx.MockTransport(handler)


def _is_quote_grounded(disc_type: str, quote: str, raw_pdf_text: str) -> bool:
    """Verifica programaticamente se a evidência não foi alucinada."""
    if disc_type in ("duplicate_invoice", "po_not_found"):
        return len(quote.strip()) > 5
    normalized_text = " ".join(raw_pdf_text.split())
    normalized_quote = " ".join(quote.split())
    return bool(normalized_quote) and (normalized_quote in normalized_text)


def run_evaluation_suite() -> dict[str, Any]:
    if not GROUND_TRUTH_PATH.exists():
        generate_golden_dataset()

    ground_truth = json.loads(GROUND_TRUTH_PATH.read_text(encoding="utf-8"))
    # Garante que todos os PDFs existem localmente (útil em ambiente CI limpo)
    if not all((DATASET_DIR / c["pdf_file"]).exists() for c in ground_truth["cases"]):
        generate_golden_dataset()

    settings = get_settings()
    erp_client = ErpToolClient(settings=settings, transport=_build_eval_erp_transport(ground_truth))
    orchestrator = AuditOrchestrator(erp_client=erp_client, settings=settings)

    total_cases = len(ground_truth["cases"])
    schema_valid_count = 0
    decision_exact_count = 0
    anomaly_total = 0
    anomaly_recalled = 0
    clean_total = 0
    false_positives = 0
    total_quotes = 0
    grounded_quotes = 0
    latencies: list[int] = []
    costs: list[float] = []
    case_rows: list[dict[str, Any]] = []

    for case in ground_truth["cases"]:
        pdf_path = DATASET_DIR / case["pdf_file"]
        raw_text = extract_text_from_pdf(pdf_path)
        expected_disc = set(case["expected_discrepancies"])
        expected_decision = case["expected_decision"]

        try:
            result, _ = orchestrator.run_audit(raw_text)
            schema_valid_count += 1
        except Exception as exc:
            case_rows.append({
                "case_id": case["case_id"],
                "category": case["category"],
                "expected": expected_decision,
                "actual": "SCHEMA_ERROR",
                "passed": False,
                "error": str(exc),
            })
            continue

        latencies.append(result.latency_ms)
        costs.append(result.estimated_cost_usd)
        found_types = {d.type for d in result.discrepancies}

        if result.decision == expected_decision:
            decision_exact_count += 1

        if not expected_disc:
            clean_total += 1
            if found_types:
                false_positives += 1
            recalled = not found_types
        else:
            anomaly_total += 1
            recalled = expected_disc.issubset(found_types)
            if recalled:
                anomaly_recalled += 1

        for d in result.discrepancies:
            total_quotes += 1
            if _is_quote_grounded(d.type, d.evidence_quote, raw_text):
                grounded_quotes += 1

        case_rows.append({
            "case_id": case["case_id"],
            "category": case["category"],
            "expected_decision": expected_decision,
            "actual_decision": result.decision,
            "expected_discrepancies": sorted(expected_disc),
            "found_discrepancies": sorted(found_types),
            "passed": (result.decision == expected_decision) and recalled,
            "model_used": result.model_used,
            "latency_ms": result.latency_ms,
        })

    lat_sorted = sorted(latencies) if latencies else [0]
    p95_idx = min(len(lat_sorted) - 1, max(0, math.ceil(0.95 * len(lat_sorted)) - 1))

    metrics = {
        "total_cases": total_cases,
        "model_evaluated": case_rows[0].get("model_used", "unknown") if case_rows else "unknown",
        "schema_adherence_rate_pct": round((schema_valid_count / total_cases) * 100, 2),
        "decision_accuracy_pct": round((decision_exact_count / total_cases) * 100, 2),
        "discrepancy_recall_pct": round((anomaly_recalled / anomaly_total) * 100, 2) if anomaly_total else 100.0,
        "false_positive_rate_pct": round((false_positives / clean_total) * 100, 2) if clean_total else 0.0,
        "evidence_grounding_rate_pct": round((grounded_quotes / total_quotes) * 100, 2) if total_quotes else 100.0,
        "p95_latency_ms": lat_sorted[p95_idx],
        "avg_cost_usd": round(sum(costs) / len(costs), 6) if costs else 0.0,
    }

    summary_payload = {"metrics": metrics, "cases": case_rows}
    RESULTS_JSON_PATH.write_text(json.dumps(summary_payload, indent=2), encoding="utf-8")

    md_lines = [
        "# AuditGate — Automated Evals Benchmark Report",
        "",
        f"- **Dataset Size:** {metrics['total_cases']} synthetic invoice PDFs (6 risk categories)",
        f"- **Engine / Model Evaluated:** `{metrics['model_evaluated']}`",
        "",
        "## Core Engineering Metrics",
        "",
        "| Metric | Value | Target Gate |",
        "| :--- | :---: | :---: |",
        f"| **Schema Adherence Rate** | **{metrics['schema_adherence_rate_pct']:.2f}%** | `>= 99.0%` |",
        f"| **Discrepancy Recall** | **{metrics['discrepancy_recall_pct']:.2f}%** | `>= 95.0%` |",
        f"| **False Positive Rate** | **{metrics['false_positive_rate_pct']:.2f}%** | `<= 5.0%` |",
        f"| **Decision Accuracy** | **{metrics['decision_accuracy_pct']:.2f}%** | `>= 95.0%` |",
        f"| **Evidence Grounding (Anti-Hallucination)** | **{metrics['evidence_grounding_rate_pct']:.2f}%** | `100.0%` |",
        f"| **Latency (P95)** | `{metrics['p95_latency_ms']} ms` | `< 5000 ms` |",
        f"| **Avg Cost / Invoice** | `${metrics['avg_cost_usd']:.6f}` | `< $0.01` |",
        "",
        "## Case-by-Case Breakdown",
        "",
        "| Case ID | Category | Expected Decision | Actual Decision | Discrepancies Found | Status |",
        "| :--- | :--- | :---: | :---: | :--- | :---: |",
    ]
    for r in case_rows:
        disc_str = ", ".join(r.get("found_discrepancies", [])) or "none"
        badge = "PASS" if r["passed"] else "FAIL"
        md_lines.append(
            f"| `{r['case_id']}` | {r['category']} | `{r['expected_decision']}` | `{r['actual_decision']}` | `{disc_str}` | **{badge}** |"
        )

    REPORT_MD_PATH.write_text("\n".join(md_lines) + "\n", encoding="utf-8")
    return summary_payload


def main() -> None:
    summary = run_evaluation_suite()
    m = summary["metrics"]
    print("\n" + "=" * 68)
    print("AUDITGATE — GOLDEN DATASET EVALS SUITE")
    print("=" * 68)
    print(f"  Cases Evaluated            : {m['total_cases']} PDFs ({m['model_evaluated']})")
    print(f"  Schema Adherence Rate      : {m['schema_adherence_rate_pct']:.2f}%")
    print(f"  Discrepancy Recall         : {m['discrepancy_recall_pct']:.2f}%")
    print(f"  False Positive Rate        : {m['false_positive_rate_pct']:.2f}%")
    print(f"  Decision Accuracy          : {m['decision_accuracy_pct']:.2f}%")
    print(f"  Evidence Grounding Rate    : {m['evidence_grounding_rate_pct']:.2f}%")
    print(f"  Latency P95                : {m['p95_latency_ms']} ms")
    print("=" * 68)
    print(f"Report written to: {REPORT_MD_PATH}\n")

    if m["discrepancy_recall_pct"] < 95.0 or m["false_positive_rate_pct"] > 5.0:
        sys.exit(1)


if __name__ == "__main__":
    main()
