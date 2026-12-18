from decimal import Decimal
from typing import Any, Literal
from pydantic import BaseModel, Field, model_validator

DiscrepancyType = Literal[
    "price_mismatch",
    "quantity_mismatch",
    "phantom_item",
    "tax_error",
    "po_not_found",
    "duplicate_invoice",
]
SeverityLevel = Literal["low", "medium", "critical"]
DecisionType = Literal["auto_approve", "human_review", "auto_reject"]


class AuditRequest(BaseModel):
    invoice_id: int
    file_url: str | None = None
    file_path: str | None = None
    callback_url: str

    @model_validator(mode="after")
    def require_document_source(self) -> "AuditRequest":
        if not self.file_url and not self.file_path:
            raise ValueError("Either 'file_url' (presigned URL) or 'file_path' must be provided.")
        return self


class ExtractedLineItem(BaseModel):
    sku: str | None = None
    description: str
    quantity: int = Field(..., ge=1)
    unit_price: Decimal = Field(..., ge=Decimal("0"))
    tax_rate: Decimal = Field(default=Decimal("0"), ge=Decimal("0"))
    line_total: Decimal | None = None
    raw_line_quote: str = Field(..., description="Exact line text copied from the invoice")


class ExtractedInvoice(BaseModel):
    invoice_number: str | None = None
    vendor_name: str | None = None
    vendor_tax_id: str | None = None
    po_number: str | None = None
    currency: str = "BRL"
    subtotal: Decimal | None = None
    total_amount: Decimal | None = None
    items: list[ExtractedLineItem] = Field(default_factory=list)


class AuditDiscrepancySchema(BaseModel):
    type: DiscrepancyType
    severity: SeverityLevel
    expected_value: str | None = None
    found_value: str | None = None
    financial_impact: float = Field(..., ge=0.0)
    evidence_quote: str = Field(..., min_length=1, description="Literal quote from the invoice text")


class AuditResultSchema(BaseModel):
    model_used: str
    fallback_triggered: bool = False
    prompt_version: str = "v1.0.0"
    input_tokens: int = Field(default=0, ge=0)
    output_tokens: int = Field(default=0, ge=0)
    estimated_cost_usd: float = Field(default=0.0, ge=0.0)
    latency_ms: int = Field(default=0, ge=0)
    confidence_score: float = Field(..., ge=0.0, le=1.0)
    decision: DecisionType
    reasoning_summary: str
    discrepancies: list[AuditDiscrepancySchema] = Field(default_factory=list)


class AuditWebhookPayload(AuditResultSchema):
    """Payload completo enviado de volta para POST /api/webhooks/audit-completed no Laravel."""

    invoice_id: int
    invoice_number: str | None = None
    vendor_tax_id: str | None = None
    po_number: str | None = None
    extracted_payload: dict[str, Any] | None = None
