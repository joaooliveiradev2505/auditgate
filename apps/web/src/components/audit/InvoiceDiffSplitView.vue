<script setup lang="ts">
import { computed } from 'vue'
import EvidenceQuoteBlock from './EvidenceQuoteBlock.vue'
import type {
  AuditDiscrepancy,
  ExtractedLineItem,
  InvoiceRecord,
  PurchaseOrderItem,
} from '@/types/audit'
import { formatDateTime, formatMoney, formatTaxId, toNum } from '@/utils/formatters'

const props = defineProps<{
  invoice: InvoiceRecord
}>()

const po = computed(() => props.invoice.purchase_order)
const extracted = computed(() => props.invoice.extracted_payload)
const run = computed(() => props.invoice.latest_audit_run)
const discrepancies = computed(() => run.value?.discrepancies ?? [])
const currency = computed(() => po.value?.currency || extracted.value?.currency || 'BRL')

const poTotal = computed(() => (po.value ? toNum(po.value.total_amount) : null))
const extractedTotal = computed(() =>
  extracted.value?.total_amount !== null && extracted.value?.total_amount !== undefined
    ? toNum(extracted.value.total_amount)
    : (extracted.value?.items ?? []).reduce(
        (acc, it) => acc + (it.line_total !== null && it.line_total !== undefined ? toNum(it.line_total) : it.quantity * toNum(it.unit_price)),
        0,
      ),
)

const variance = computed(() => {
  if (poTotal.value === null || poTotal.value === 0) return null
  const delta = extractedTotal.value - poTotal.value
  const pct = (delta / poTotal.value) * 100
  return { delta, pct }
})

function matchPoItem(invItem: ExtractedLineItem, poItems: PurchaseOrderItem[]): PurchaseOrderItem | undefined {
  if (invItem.sku) {
    const bySku = poItems.find((p) => p.sku.toUpperCase() === invItem.sku?.toUpperCase())
    if (bySku) return bySku
  }
  const norm = invItem.description.trim().toLowerCase()
  return poItems.find(
    (p) =>
      p.description.trim().toLowerCase().includes(norm) ||
      norm.includes(p.description.trim().toLowerCase()),
  )
}

function findDiscrepanciesForExtractedItem(invItem: ExtractedLineItem): AuditDiscrepancy[] {
  return discrepancies.value.filter((d) => {
    if (d.type === 'po_not_found' || d.type === 'duplicate_invoice') return false
    if (d.evidence_quote && invItem.raw_line_quote && d.evidence_quote === invItem.raw_line_quote) {
      return true
    }
    if (invItem.sku && d.evidence_quote?.toUpperCase().includes(invItem.sku.toUpperCase())) {
      return true
    }
    if (invItem.sku && d.found_value?.toUpperCase().includes(invItem.sku.toUpperCase())) {
      return true
    }
    return false
  })
}

const poRows = computed(() => {
  const items = po.value?.items ?? []
  const extItems = extracted.value?.items ?? []
  return items.map((pItem, idx) => {
    const matchedExt = extItems.find((e) => matchPoItem(e, [pItem]) !== undefined)
    const linkedDiscs = matchedExt ? findDiscrepanciesForExtractedItem(matchedExt) : []
    return {
      lineNo: String(idx + 1).padStart(2, '0'),
      item: pItem,
      lineTotal: pItem.quantity * toNum(pItem.unit_price),
      hasMismatch: linkedDiscs.length > 0,
    }
  })
})

const extractedRows = computed(() => {
  const poItems = po.value?.items ?? []
  const extItems = extracted.value?.items ?? []
  return extItems.map((eItem, idx) => {
    const matchedPo = matchPoItem(eItem, poItems)
    const lineTotal =
      eItem.line_total !== null && eItem.line_total !== undefined
        ? toNum(eItem.line_total)
        : eItem.quantity * toNum(eItem.unit_price)
    const itemDiscs = findDiscrepanciesForExtractedItem(eItem)
    const unitDelta = matchedPo ? toNum(eItem.unit_price) - toNum(matchedPo.unit_price) : null
    const qtyDelta = matchedPo ? eItem.quantity - matchedPo.quantity : null

    return {
      lineNo: String(idx + 1).padStart(2, '0'),
      item: eItem,
      matchedPo,
      lineTotal,
      discrepancies: itemDiscs,
      unitDelta,
      qtyDelta,
      isPhantom: !matchedPo && po.value !== null && po.value !== undefined,
    }
  })
})

const documentLevelDiscrepancies = computed(() =>
  discrepancies.value.filter((d) => d.type === 'po_not_found' || d.type === 'duplicate_invoice'),
)
</script>

<template>
  <div class="space-y-4">
    <!-- Metadata Summary & Rule Alert Strip -->
    <section class="ag-card p-4 sm:p-5">
      <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-5 text-xs">
        <div>
          <p class="text-[11px] text-[var(--text-muted)]">Vendor</p>
          <p class="mt-0.5 font-semibold text-[var(--text-primary)]">
            {{ invoice.vendor?.name || extracted?.vendor_name || 'Unknown Vendor' }}
          </p>
          <p class="font-mono text-[10px] text-[var(--text-muted)]">
            {{ formatTaxId(invoice.vendor?.tax_id || extracted?.vendor_tax_id) }}
            <template v-if="invoice.vendor?.risk_tier">
              • {{ invoice.vendor.risk_tier.toUpperCase() }} RISK
            </template>
          </p>
        </div>

        <div>
          <p class="text-[11px] text-[var(--text-muted)]">PO Number</p>
          <p class="mt-0.5 font-mono font-semibold text-[var(--text-primary)]">
            {{ po?.po_number || extracted?.po_number || '— [Missing]' }}
          </p>
          <p v-if="!po && extracted?.po_number" class="text-[10px] text-[var(--accent-warn)]">
            Not found in ERP
          </p>
        </div>

        <div>
          <p class="text-[11px] text-[var(--text-muted)]">Invoice ID</p>
          <p class="mt-0.5 font-mono font-semibold text-[var(--text-primary)]">
            {{ invoice.invoice_number || `UPLOAD-#${invoice.id}` }}
          </p>
        </div>

        <div>
          <p class="text-[11px] text-[var(--text-muted)]">Uploaded</p>
          <p class="mt-0.5 font-mono text-[var(--text-primary)] ag-num">
            {{ formatDateTime(invoice.created_at) }}
          </p>
        </div>

        <div>
          <p class="text-[11px] text-[var(--text-muted)]">Total Variance</p>
          <p
            v-if="variance"
            class="mt-0.5 font-mono font-semibold ag-num"
            :class="
              Math.abs(variance.delta) < 0.01
                ? 'text-[var(--accent-ok)]'
                : variance.delta > 0
                  ? 'text-[var(--accent-err)]'
                  : 'text-[var(--accent-warn)]'
            "
          >
            {{ variance.delta >= 0 ? '+' : '-' }}{{ formatMoney(Math.abs(variance.delta), currency) }}
            ({{ variance.delta >= 0 ? '+' : '' }}{{ variance.pct.toFixed(2) }}%)
          </p>
          <p v-else class="mt-0.5 font-mono text-[var(--text-muted)]">N/A (No PO baseline)</p>
        </div>
      </div>

      <!-- Deterministic Rule Alert Banner -->
      <div
        v-if="run"
        class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-lg border px-3.5 py-2 text-xs"
        :class="
          discrepancies.length > 0
            ? 'border-[var(--accent-warn)]/40 bg-[var(--accent-warn-bg)] text-[var(--accent-warn)]'
            : 'border-[var(--accent-ok)]/35 bg-[var(--accent-ok-bg)] text-[var(--accent-ok)]'
        "
      >
        <span>
          <strong>{{ discrepancies.length > 0 ? '⚠ Rule Alert:' : '✓ Audit Summary:' }}</strong>
          {{ run.reasoning_summary }}
        </span>
        <span class="font-mono text-[11px]">Deterministic Decimal Engine</span>
      </div>

      <!-- Document-level Discrepancies (Duplicate / Missing PO) -->
      <div v-if="documentLevelDiscrepancies.length > 0" class="mt-3 space-y-2">
        <EvidenceQuoteBlock
          v-for="disc in documentLevelDiscrepancies"
          :key="disc.id"
          :quote="disc.evidence_quote"
          :type="disc.type"
          :severity="disc.severity"
          :confidence="run?.confidence_score"
        />
      </div>
    </section>

    <!-- 50% / 50% Side-by-Side PR Diff Split View -->
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
      <!-- LEFT COLUMN: PURCHASE ORDER (ERP BASELINE) -->
      <section class="ag-card overflow-hidden flex flex-col justify-between">
        <div>
          <div
            class="flex items-center justify-between gap-2 border-b border-[var(--border-subtle)] px-5 py-3.5"
          >
            <div>
              <p class="text-[10px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
                Purchase Order (ERP Baseline)
              </p>
              <div class="mt-0.5 flex items-center gap-2">
                <h3 class="font-mono text-sm font-semibold text-[var(--text-primary)]">
                  {{ po ? po.po_number : 'No Matching PO in ERP' }}
                </h3>
                <span
                  v-if="po"
                  class="rounded-full bg-[var(--accent-ok-bg)] px-2 py-0.5 font-mono text-[10px] font-semibold uppercase text-[var(--accent-ok)]"
                >
                  {{ po.status }}
                </span>
              </div>
            </div>
            <p v-if="po" class="font-mono text-base font-semibold text-[var(--text-primary)] ag-num">
              {{ formatMoney(po.total_amount, po.currency) }}
            </p>
          </div>

          <div v-if="!po" class="p-8 text-center text-xs text-[var(--text-muted)]">
            Purchase Order <code class="font-mono">{{ extracted?.po_number || 'MISSING' }}</code> was not found in the ERP database. Three-way line matching requires human verification.
          </div>

          <table v-else class="w-full text-left border-collapse text-xs">
            <thead>
              <tr
                class="border-b border-[var(--border-subtle)] bg-[var(--bg-canvas)]/60 text-[10px] font-semibold uppercase tracking-wider text-[var(--text-muted)]"
              >
                <th class="px-4 py-2.5">Line</th>
                <th class="px-3 py-2.5">Item &amp; SKU</th>
                <th class="px-3 py-2.5 text-right">Qty</th>
                <th class="px-3 py-2.5 text-right">Unit Price</th>
                <th class="px-4 py-2.5 text-right">Total</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-[var(--border-subtle)]">
              <template v-for="row in poRows" :key="row.item.id">
                <tr>
                  <td class="px-4 py-3 font-mono text-[var(--text-muted)]">{{ row.lineNo }}</td>
                  <td class="px-3 py-3">
                    <div class="font-mono text-[10px] text-[var(--text-muted)]">{{ row.item.sku }}</div>
                    <div class="font-medium text-[var(--text-primary)]">{{ row.item.description }}</div>
                  </td>
                  <td class="px-3 py-3 text-right font-mono ag-num">{{ row.item.quantity }}</td>
                  <td class="px-3 py-3 text-right font-mono ag-num">
                    {{ formatMoney(row.item.unit_price, po.currency) }}
                  </td>
                  <td class="px-4 py-3 text-right font-mono font-medium ag-num">
                    {{ formatMoney(row.lineTotal, po.currency) }}
                  </td>
                </tr>
                <!-- PR Diff Expected Baseline Strip -->
                <tr v-if="row.hasMismatch" class="bg-[var(--accent-err-bg)]">
                  <td class="px-4 py-1.5 font-mono font-bold text-[var(--accent-err)]">−</td>
                  <td colspan="4" class="px-3 py-1.5 font-mono text-[11px] text-[var(--accent-err)] ag-num">
                    − Contracted baseline: {{ row.item.quantity }} units ×
                    {{ formatMoney(row.item.unit_price, po.currency) }} =
                    {{ formatMoney(row.lineTotal, po.currency) }} (Tax {{ row.item.tax_rate }}%)
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>

        <div
          v-if="po"
          class="border-t border-[var(--border-subtle)] bg-[var(--bg-canvas)]/50 px-5 py-3 flex items-center justify-between text-xs"
        >
          <span class="text-[var(--text-muted)]">Approved PO Total</span>
          <span class="font-mono text-sm font-semibold text-[var(--text-primary)] ag-num">
            {{ formatMoney(po.total_amount, po.currency) }}
          </span>
        </div>
      </section>

      <!-- RIGHT COLUMN: EXTRACTED PDF INVOICE -->
      <section class="ag-card overflow-hidden flex flex-col justify-between">
        <div>
          <div
            class="flex items-center justify-between gap-2 border-b border-[var(--border-subtle)] px-5 py-3.5"
          >
            <div>
              <p class="text-[10px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
                Extracted PDF Invoice
              </p>
              <div class="mt-0.5 flex items-center gap-2">
                <h3 class="font-mono text-sm font-semibold text-[var(--text-primary)]">
                  {{ invoice.invoice_number || `UPLOAD-#${invoice.id}` }}
                </h3>
                <span
                  v-if="discrepancies.length > 0"
                  class="rounded-full bg-[var(--accent-err-bg)] px-2 py-0.5 font-mono text-[10px] font-semibold uppercase text-[var(--accent-err)]"
                >
                  {{ discrepancies.length }} Discrepancy(ies)
                </span>
                <span
                  v-else-if="invoice.status !== 'processing'"
                  class="rounded-full bg-[var(--accent-ok-bg)] px-2 py-0.5 font-mono text-[10px] font-semibold uppercase text-[var(--accent-ok)]"
                >
                  Exact Match
                </span>
              </div>
            </div>
            <p class="font-mono text-base font-semibold text-[var(--text-primary)] ag-num">
              {{ formatMoney(extractedTotal, currency) }}
            </p>
          </div>

          <div
            v-if="!extracted || (extracted.items ?? []).length === 0"
            class="p-8 text-center text-xs text-[var(--text-muted)]"
          >
            {{
              invoice.status === 'processing'
                ? 'Extracting unstructured line items from PDF...'
                : 'No structured line items were extracted from this PDF.'
            }}
          </div>

          <table v-else class="w-full text-left border-collapse text-xs">
            <thead>
              <tr
                class="border-b border-[var(--border-subtle)] bg-[var(--bg-canvas)]/60 text-[10px] font-semibold uppercase tracking-wider text-[var(--text-muted)]"
              >
                <th class="px-4 py-2.5">Line</th>
                <th class="px-3 py-2.5">Extracted Item</th>
                <th class="px-3 py-2.5 text-right">Qty</th>
                <th class="px-3 py-2.5 text-right">Unit Price</th>
                <th class="px-4 py-2.5 text-right">Total</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-[var(--border-subtle)]">
              <template v-for="row in extractedRows" :key="row.lineNo">
                <tr :class="row.discrepancies.length > 0 || row.isPhantom ? 'bg-[var(--accent-err-bg)]/40' : ''">
                  <td class="px-4 py-3 font-mono text-[var(--text-muted)]">{{ row.lineNo }}</td>
                  <td class="px-3 py-3">
                    <div v-if="row.item.sku" class="font-mono text-[10px] text-[var(--text-muted)]">
                      {{ row.item.sku }}
                    </div>
                    <div class="font-medium text-[var(--text-primary)]">{{ row.item.description }}</div>
                  </td>
                  <td class="px-3 py-3 text-right font-mono ag-num">{{ row.item.quantity }}</td>
                  <td class="px-3 py-3 text-right font-mono ag-num">
                    {{ formatMoney(row.item.unit_price, currency) }}
                  </td>
                  <td class="px-4 py-3 text-right font-mono font-medium ag-num">
                    {{ formatMoney(row.lineTotal, currency) }}
                  </td>
                </tr>

                <!-- PR Diff Delta Strip + Verbatim Evidence Quote Grounding -->
                <tr v-if="row.discrepancies.length > 0">
                  <td colspan="5" class="px-4 pb-3 pt-0">
                    <div
                      class="mt-1 rounded-md border-l-[3px] border-l-[var(--accent-err)] bg-[var(--accent-err-bg)] px-3 py-2 font-mono text-[11px] text-[var(--accent-err)] ag-num"
                    >
                      <div>
                        + Billed on PDF: {{ row.item.quantity }} units ×
                        {{ formatMoney(row.item.unit_price, currency) }} =
                        {{ formatMoney(row.lineTotal, currency) }}
                      </div>
                      <div v-for="disc in row.discrepancies" :key="disc.id" class="mt-0.5 font-semibold">
                        {{ disc.type.toUpperCase() }}: expected {{ disc.expected_value || 'PO baseline' }} → found
                        {{ disc.found_value || 'invoice value' }} • Financial Impact:
                        {{ formatMoney(disc.financial_impact, currency) }}
                      </div>
                    </div>

                    <EvidenceQuoteBlock
                      v-for="disc in row.discrepancies"
                      :key="`quote-${disc.id}`"
                      :quote="disc.evidence_quote"
                      :type="disc.type"
                      :severity="disc.severity"
                      :confidence="run?.confidence_score"
                    />
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>

        <div
          class="border-t border-[var(--border-subtle)] bg-[var(--bg-canvas)]/50 px-5 py-3 flex flex-wrap items-center justify-between gap-2 text-xs font-mono ag-num"
        >
          <span class="text-[var(--text-muted)]">
            PO Baseline: {{ po ? formatMoney(po.total_amount, currency) : '—' }}
          </span>
          <span class="font-semibold text-[var(--text-primary)]">
            Extracted Total: {{ formatMoney(extractedTotal, currency) }}
          </span>
          <span
            v-if="variance"
            class="font-semibold"
            :class="Math.abs(variance.delta) < 0.01 ? 'text-[var(--accent-ok)]' : 'text-[var(--accent-err)]'"
          >
            Variance: {{ variance.delta >= 0 ? '+' : '-' }}{{ formatMoney(Math.abs(variance.delta), currency) }}
          </span>
        </div>
      </section>
    </div>
  </div>
</template>
