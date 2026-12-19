export type InvoiceStatus =
  | 'processing'
  | 'auto_approved'
  | 'needs_review'
  | 'rejected'
  | 'approved_by_human'

export type DiscrepancyType =
  | 'price_mismatch'
  | 'quantity_mismatch'
  | 'phantom_item'
  | 'tax_error'
  | 'po_not_found'
  | 'duplicate_invoice'

export type SeverityLevel = 'low' | 'medium' | 'critical'

export interface Vendor {
  id: number
  name: string
  tax_id: string
  risk_tier: 'low' | 'medium' | 'high'
  purchase_orders_count?: number
  invoices_count?: number
}

export interface PurchaseOrderItem {
  id: number
  purchase_order_id: number
  sku: string
  description: string
  quantity: number
  unit_price: string | number
  tax_rate: string | number
}

export interface PurchaseOrder {
  id: number
  po_number: string
  vendor_id: number
  currency: string
  total_amount: string | number
  status: string
  expected_delivery_date?: string
  vendor?: Vendor
  items?: PurchaseOrderItem[]
  invoices?: InvoiceRecord[]
  invoices_count?: number
}

export interface ExtractedLineItem {
  sku?: string | null
  description: string
  quantity: number
  unit_price: string | number
  tax_rate?: string | number
  line_total?: string | number | null
  raw_line_quote: string
}

export interface ExtractedInvoicePayload {
  invoice_number?: string | null
  vendor_name?: string | null
  vendor_tax_id?: string | null
  po_number?: string | null
  currency?: string
  subtotal?: string | number | null
  total_amount?: string | number | null
  items?: ExtractedLineItem[]
}

export interface AuditDiscrepancy {
  id: number
  audit_run_id: number
  type: DiscrepancyType
  severity: SeverityLevel
  expected_value?: string | null
  found_value?: string | null
  financial_impact: string | number
  evidence_quote: string
}

export interface AuditRun {
  id: number
  invoice_id: number
  idempotency_key: string
  model_used: string
  fallback_triggered: boolean
  prompt_version: string
  input_tokens: number
  output_tokens: number
  estimated_cost_usd: string | number
  latency_ms: number
  confidence_score: string | number
  decision: 'auto_approve' | 'human_review' | 'auto_reject'
  reasoning_summary: string
  created_at: string
  discrepancies: AuditDiscrepancy[]
}

export interface InvoiceRecord {
  id: number
  invoice_number: string | null
  vendor_id: number | null
  purchase_order_id: number | null
  file_path: string
  status: InvoiceStatus
  extracted_payload: ExtractedInvoicePayload | null
  idempotency_key: string
  reviewed_by: string | null
  review_notes: string | null
  reviewed_at: string | null
  created_at: string
  updated_at: string
  pdf_url?: string
  vendor?: Vendor | null
  purchase_order?: PurchaseOrder | null
  latest_audit_run?: AuditRun | null
  audit_runs?: AuditRun[]
}

export interface StatusCounts {
  all: number
  needs_review: number
  auto_approved: number
  approved_by_human: number
  rejected: number
  processing: number
}

export interface DashboardMetricsResponse {
  kpis: {
    protected_savings: number
    blocked_discrepancies_count: number
    prevented_duplicates_count: number
    total_llm_cost_usd: number
    avg_cost_per_invoice_usd: number
    total_input_tokens: number
    total_output_tokens: number
    total_tokens: number
    provider_breakdown: Record<'openai' | 'anthropic' | 'heuristic', { count: number; pct: number }>
    avg_latency_ms: number
    p95_latency_ms: number
    fallback_rate_pct: number
    fallback_runs_count: number
    fail_closed_runs_count: number
    total_audit_runs: number
  }
  pipeline: {
    total_invoices: number
    breakdown: Record<InvoiceStatus, { count: number; pct: number }>
    evidence_grounding_rate_pct: number
  }
  timeseries: Array<{
    label: string
    date: string
    avg_latency_ms: number
    cost_usd: number
    cumulative_cost_usd: number
    tokens: number
    runs_count: number
  }>
}
