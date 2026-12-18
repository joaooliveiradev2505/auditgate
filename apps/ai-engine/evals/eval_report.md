# AuditGate — Automated Evals Benchmark Report

- **Dataset Size:** 18 synthetic invoice PDFs (6 risk categories)
- **Engine / Model Evaluated:** `heuristic-local-v1`

## Core Engineering Metrics

| Metric | Value | Target Gate |
| :--- | :---: | :---: |
| **Schema Adherence Rate** | **100.00%** | `>= 99.0%` |
| **Discrepancy Recall** | **100.00%** | `>= 95.0%` |
| **False Positive Rate** | **0.00%** | `<= 5.0%` |
| **Decision Accuracy** | **100.00%** | `>= 95.0%` |
| **Evidence Grounding (Anti-Hallucination)** | **100.00%** | `100.0%` |
| **Latency (P95)** | `1 ms` | `< 5000 ms` |
| **Avg Cost / Invoice** | `$0.000000` | `< $0.01` |

## Case-by-Case Breakdown

| Case ID | Category | Expected Decision | Actual Decision | Discrepancies Found | Status |
| :--- | :--- | :---: | :---: | :--- | :---: |
| `CLN-01` | clean | `auto_approve` | `auto_approve` | `none` | **PASS** |
| `CLN-02` | clean | `auto_approve` | `auto_approve` | `none` | **PASS** |
| `CLN-03` | clean | `auto_approve` | `auto_approve` | `none` | **PASS** |
| `CLN-04` | clean | `auto_approve` | `auto_approve` | `none` | **PASS** |
| `PRC-01` | price_mismatch | `human_review` | `human_review` | `price_mismatch` | **PASS** |
| `PRC-02` | price_mismatch | `human_review` | `human_review` | `price_mismatch` | **PASS** |
| `PRC-03` | price_mismatch | `auto_reject` | `auto_reject` | `price_mismatch` | **PASS** |
| `PRC-04` | price_mismatch | `auto_reject` | `auto_reject` | `price_mismatch` | **PASS** |
| `QPH-01` | quantity_or_phantom | `auto_reject` | `auto_reject` | `quantity_mismatch` | **PASS** |
| `QPH-02` | quantity_or_phantom | `auto_reject` | `auto_reject` | `phantom_item` | **PASS** |
| `QPH-03` | quantity_or_phantom | `auto_reject` | `auto_reject` | `phantom_item` | **PASS** |
| `TAX-01` | tax_or_math | `human_review` | `human_review` | `tax_error` | **PASS** |
| `TAX-02` | tax_or_math | `human_review` | `human_review` | `tax_error` | **PASS** |
| `TAX-03` | tax_or_math | `human_review` | `human_review` | `tax_error` | **PASS** |
| `AMB-01` | ambiguous | `human_review` | `human_review` | `po_not_found` | **PASS** |
| `AMB-02` | ambiguous | `human_review` | `human_review` | `po_not_found` | **PASS** |
| `DUP-01` | duplicate | `auto_reject` | `auto_reject` | `duplicate_invoice` | **PASS** |
| `DUP-02` | duplicate | `auto_reject` | `auto_reject` | `duplicate_invoice` | **PASS** |
