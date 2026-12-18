import json
import logging
import re
import time
from decimal import Decimal
from typing import Any
from app.config import Settings, get_settings
from app.schemas import AuditDiscrepancySchema, AuditResultSchema, DecisionType, ExtractedInvoice, ExtractedLineItem
from app.services.deterministic_matcher import evaluate_discrepancies_and_decision
from app.tools.erp_client import ErpToolClient, ErpToolError, get_shared_erp_client

logger = logging.getLogger("ledgerguard.orchestrator")

# Confidence cap applied when ERP tools could not be consulted (fail closed -> never auto_approve).
DEGRADED_CONFIDENCE_CAP = 0.5

# Tabela aproximada de preço por 1M tokens (USD) para observabilidade FinOps
MODEL_PRICING_PER_1M: dict[str, tuple[float, float]] = {
    "gpt-4o-mini": (0.15, 0.60),
    "claude-3-5-haiku-latest": (0.80, 4.00),
}

EXTRACTION_SYSTEM_PROMPT = (
    "You are an enterprise Accounts Payable extraction engine. Extract the invoice fields "
    "strictly matching the requested JSON schema. Copy `raw_line_quote` verbatim from the text. "
    "Never invent PO numbers, SKUs, or prices that are not present in the document."
)


def _estimate_cost(model: str, input_tokens: int, output_tokens: int) -> float:
    in_rate, out_rate = MODEL_PRICING_PER_1M.get(model, (0.25, 1.00))
    return round((input_tokens * in_rate + output_tokens * out_rate) / 1_000_000, 6)


def heuristic_extract_invoice(raw_text: str) -> tuple[ExtractedInvoice, float]:
    """
    Parser determinístico de alta precisão para desenvolvimento local, CI e Evals offline
    quando chaves de LLM não estão configuradas.
    Suporta formato estruturado de notas fiscais (INVOICE #, TAX ID, PO #, linhas SKU | Desc | Qty | Price | Tax%).
    """
    inv_match = re.search(r"(?:INVOICE|NF|NOTA\s*FISCAL)\s*(?:NO\.?|#|NUMBER)?\s*[:\-]?\s*([A-Z0-9\-]+)", raw_text, re.I)
    tax_match = re.search(r"(?:CNPJ|TAX\s*ID|EIN)\s*[:\-]?\s*([\d\.\-\/]+)", raw_text, re.I)
    po_match = re.search(r"\b(PO-\d{4}-\d{4})\b", raw_text, re.I)
    total_match = re.search(r"(?:TOTAL\s*AMOUNT|VALOR\s*TOTAL|TOTAL)\s*[:\-]?\s*(?:R\$|USD|\$)?\s*([\d\.,]+)", raw_text, re.I)

    def _dec(val: str) -> Decimal:
        clean = val.strip()
        if "," in clean and "." in clean:
            clean = clean.replace(".", "").replace(",", ".") if clean.rfind(",") > clean.rfind(".") else clean.replace(",", "")
        elif "," in clean:
            clean = clean.replace(",", ".")
        return Decimal(clean)

    items: list[ExtractedLineItem] = []
    # Padrão de linha: SKU | Description | Qty: N | Unit: X | Tax: Y% | LineTotal: Z
    line_pattern = re.compile(
        r"^(?P<sku>[A-Z0-9\-]{4,16})\s*\|\s*(?P<desc>[^|]+?)\s*\|\s*Qty:\s*(?P<qty>\d+)\s*\|\s*"
        r"Unit:\s*(?P<unit>[\d\.,]+)(?:\s*\|\s*Tax:\s*(?P<tax>[\d\.,]+)%)?(?:\s*\|\s*Total:\s*(?P<tot>[\d\.,]+))?$",
        re.I,
    )
    for raw_line in raw_text.splitlines():
        line = raw_line.strip()
        m = line_pattern.match(line)
        if m:
            items.append(
                ExtractedLineItem(
                    sku=m.group("sku").upper(),
                    description=m.group("desc").strip(),
                    quantity=int(m.group("qty")),
                    unit_price=_dec(m.group("unit")),
                    tax_rate=_dec(m.group("tax")) if m.group("tax") else Decimal("0"),
                    line_total=_dec(m.group("tot")) if m.group("tot") else None,
                    raw_line_quote=line,
                )
            )

    tax_clean = re.sub(r"\D", "", tax_match.group(1)) if tax_match else None
    confidence = 0.97 if (inv_match and po_match and items) else 0.72

    extracted = ExtractedInvoice(
        invoice_number=inv_match.group(1) if inv_match else None,
        vendor_tax_id=tax_clean,
        po_number=po_match.group(1).upper() if po_match else None,
        total_amount=_dec(total_match.group(1)) if total_match else None,
        items=items,
    )
    return extracted, confidence


class AuditOrchestrator:
    """Orquestra Extração (LLM Primary -> Fallback -> Heuristic) + ERP Tools + Motor Determinístico."""

    def __init__(self, erp_client: ErpToolClient | None = None, settings: Settings | None = None):
        self.settings = settings or get_settings()
        self.erp_client = erp_client or get_shared_erp_client(self.settings)

    def _extract_with_openai(self, raw_text: str) -> tuple[ExtractedInvoice, float, int, int]:
        from openai import OpenAI

        client = OpenAI(api_key=self.settings.openai_api_key, timeout=15.0, max_retries=1)
        completion = client.beta.chat.completions.parse(
            model=self.settings.primary_llm_model,
            messages=[
                {"role": "system", "content": EXTRACTION_SYSTEM_PROMPT},
                {"role": "user", "content": raw_text[:15000]},
            ],
            response_format=ExtractedInvoice,
        )
        parsed = completion.choices[0].message.parsed
        if parsed is None:
            raise ValueError("OpenAI returned empty structured output")
        usage = completion.usage
        in_tok = usage.prompt_tokens if usage else 0
        out_tok = usage.completion_tokens if usage else 0
        conf = 0.96 if (parsed.po_number and parsed.items) else 0.80
        return parsed, conf, in_tok, out_tok

    def _extract_with_anthropic(self, raw_text: str) -> tuple[ExtractedInvoice, float, int, int]:
        from anthropic import Anthropic

        client = Anthropic(api_key=self.settings.anthropic_api_key, timeout=15.0, max_retries=1)
        schema_json = json.dumps(ExtractedInvoice.model_json_schema())
        msg = client.messages.create(
            model=self.settings.fallback_llm_model,
            max_tokens=1500,
            system=f"{EXTRACTION_SYSTEM_PROMPT}\nRespond ONLY with valid JSON matching schema: {schema_json}",
            messages=[{"role": "user", "content": raw_text[:15000]}],
        )
        text_out = msg.content[0].text.strip()
        extracted = ExtractedInvoice.model_validate_json(text_out)
        in_tok = msg.usage.input_tokens
        out_tok = msg.usage.output_tokens
        conf = 0.95 if (extracted.po_number and extracted.items) else 0.78
        return extracted, conf, in_tok, out_tok

    def run_audit(self, raw_text: str) -> tuple[AuditResultSchema, ExtractedInvoice]:
        started = time.perf_counter()
        fallback_triggered = False
        in_tok, out_tok = 0, 0

        if self.settings.openai_api_key:
            try:
                extracted, confidence, in_tok, out_tok = self._extract_with_openai(raw_text)
                model_used = self.settings.primary_llm_model
            except Exception:
                fallback_triggered = True
                if self.settings.anthropic_api_key:
                    extracted, confidence, in_tok, out_tok = self._extract_with_anthropic(raw_text)
                    model_used = self.settings.fallback_llm_model
                else:
                    extracted, confidence = heuristic_extract_invoice(raw_text)
                    model_used = "heuristic-fallback-v1"
        elif self.settings.anthropic_api_key:
            extracted, confidence, in_tok, out_tok = self._extract_with_anthropic(raw_text)
            model_used = self.settings.fallback_llm_model
        else:
            extracted, confidence = heuristic_extract_invoice(raw_text)
            model_used = "heuristic-local-v1"

        # Tool Calling contra o Core ERP (Laravel). Fail closed: se o ERP não responder dentro do
        # orçamento de tempo/retries, a nota vai para revisão humana (nunca auto_approve sem checagens).
        dup_info: dict[str, Any] | None = None
        po_data: dict[str, Any] | None = None
        tools_error: ErpToolError | None = None
        try:
            if extracted.vendor_tax_id and extracted.invoice_number:
                dup_info = self.erp_client.check_duplicate_invoice(extracted.vendor_tax_id, extracted.invoice_number)
            if extracted.po_number:
                po_data = self.erp_client.get_purchase_order(extracted.po_number)
        except ErpToolError as exc:
            tools_error = exc
            logger.warning("ERP tools unavailable, failing closed to human_review: %s", exc)

        discrepancies: list[AuditDiscrepancySchema]
        decision: DecisionType
        if tools_error is not None:
            discrepancies, decision = [], "human_review"
            confidence = min(confidence, DEGRADED_CONFIDENCE_CAP)
        else:
            discrepancies, decision = evaluate_discrepancies_and_decision(
                extracted=extracted,
                po_data=po_data,
                duplicate_check=dup_info,
                base_confidence=confidence,
            )

        latency_ms = int((time.perf_counter() - started) * 1000)
        cost_usd = _estimate_cost(model_used, in_tok, out_tok)

        if tools_error is not None:
            summary = (
                f"ERP tools unavailable ({type(tools_error).__name__}: {tools_error}). "
                "Duplicate check and PO matching were not performed; manual review required."
            )
        elif not discrepancies:
            summary = f"Matched cleanly against {extracted.po_number} with zero discrepancies."
        else:
            summary = f"Detected {len(discrepancies)} discrepancy(ies) across invoice {extracted.invoice_number or 'N/A'}."

        result = AuditResultSchema(
            model_used=model_used,
            fallback_triggered=fallback_triggered,
            prompt_version=self.settings.prompt_version,
            input_tokens=in_tok,
            output_tokens=out_tok,
            estimated_cost_usd=cost_usd,
            latency_ms=latency_ms,
            confidence_score=confidence,
            decision=decision,
            reasoning_summary=summary,
            discrepancies=discrepancies,
        )
        return result, extracted
