<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import type { InvoiceRecord, StatusCounts } from '@/types/audit'
import { formatMoney, formatUsdCost, statusMeta, toNum } from '@/utils/formatters'

const props = defineProps<{
  invoices: InvoiceRecord[]
  statusCounts: StatusCounts
  activeStatus: string
  loading?: boolean
}>()

const emit = defineEmits<{
  (e: 'change-status', status: string): void
  (e: 'open-upload'): void
}>()

const router = useRouter()

const tabs = computed(() => [
  { key: 'all', label: 'All', count: props.statusCounts.all, dot: null },
  { key: 'needs_review', label: 'Needs Review', count: props.statusCounts.needs_review, dot: 'var(--accent-warn)' },
  { key: 'auto_approved', label: 'Auto-Approved', count: props.statusCounts.auto_approved, dot: 'var(--accent-ok)' },
  { key: 'approved_by_human', label: 'Human Approved', count: props.statusCounts.approved_by_human, dot: 'var(--accent-ok)' },
  { key: 'rejected', label: 'Rejected', count: props.statusCounts.rejected, dot: 'var(--accent-err)' },
])

function badgeClass(tone: 'ok' | 'warn' | 'err' | 'info'): string {
  switch (tone) {
    case 'ok':
      return 'bg-[var(--accent-ok-bg)] text-[var(--accent-ok)] border-[var(--accent-ok)]/25'
    case 'warn':
      return 'bg-[var(--accent-warn-bg)] text-[var(--accent-warn)] border-[var(--accent-warn)]/30'
    case 'err':
      return 'bg-[var(--accent-err-bg)] text-[var(--accent-err)] border-[var(--accent-err)]/30'
    default:
      return 'bg-[var(--accent-info-bg)] text-[var(--accent-info)] border-[var(--accent-info)]/30'
  }
}

function summarizeDiscrepancy(inv: InvoiceRecord): string {
  if (inv.status === 'processing') return 'Queued for AI extraction & Decimal matching...'
  const run = inv.latest_audit_run
  if (!run) return 'Awaiting audit run'
  const first = run.discrepancies?.[0]
  if (!first) {
    return inv.status === 'approved_by_human'
      ? `Approved by ${inv.reviewed_by || 'human operator'}`
      : 'Clean 2-way match: 0 discrepancies'
  }
  const labelMap: Record<string, string> = {
    price_mismatch: 'Unit price mismatch',
    quantity_mismatch: 'Quantity overrun',
    phantom_item: 'Uncontracted phantom item',
    tax_error: 'Tax rate / math variance',
    po_not_found: 'Missing PO match in ERP',
    duplicate_invoice: 'Confirmed duplicate invoice',
  }
  const extra = run.discrepancies.length > 1 ? ` (+${run.discrepancies.length - 1} more)` : ''
  return `${labelMap[first.type] || first.type}: impact ${formatMoney(first.financial_impact, inv.extracted_payload?.currency || inv.purchase_order?.currency || 'BRL')}${extra}`
}

function exportCsv(): void {
  const header = ['ID', 'Invoice Number', 'Vendor', 'PO Number', 'Status', 'Extracted Total', 'PO Total', 'Confidence', 'Latency ms', 'Cost USD']
  const rows = props.invoices.map((inv) => [
    inv.id,
    inv.invoice_number || `UPLOAD-${inv.id}`,
    inv.vendor?.name || inv.extracted_payload?.vendor_name || '',
    inv.purchase_order?.po_number || inv.extracted_payload?.po_number || '',
    inv.status,
    toNum(inv.extracted_payload?.total_amount),
    toNum(inv.purchase_order?.total_amount),
    inv.latest_audit_run ? toNum(inv.latest_audit_run.confidence_score) : '',
    inv.latest_audit_run?.latency_ms ?? '',
    inv.latest_audit_run ? toNum(inv.latest_audit_run.estimated_cost_usd) : '',
  ])
  const csv = [header, ...rows].map((r) => r.map((v) => `"${String(v).replace(/"/g, '""')}"`).join(',')).join('\n')
  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = `auditgate-queue-${new Date().toISOString().slice(0, 10)}.csv`
  link.click()
  URL.revokeObjectURL(url)
}
</script>

<template>
  <section class="ag-card overflow-hidden">
    <!-- Queue Header & Filter Bar -->
    <div
      class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--border-subtle)] px-5 py-4"
    >
      <div>
        <p class="text-[10px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
          Live Invoice Audit Queue
        </p>
        <h2 class="text-sm font-semibold text-[var(--text-primary)]">
          Accounts Payable Two-Way / Three-Way Matching
        </h2>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <!-- Status Filter Pills -->
        <div
          class="flex flex-wrap items-center gap-1 rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] p-1"
        >
          <button
            v-for="tab in tabs"
            :key="tab.key"
            type="button"
            class="inline-flex items-center gap-1.5 rounded-md px-2.5 py-1 text-xs font-medium transition-colors cursor-pointer ag-num"
            :class="
              activeStatus === tab.key
                ? 'bg-[var(--bg-surface)] text-[var(--text-primary)] shadow-2xs border border-[var(--border-subtle)]'
                : 'text-[var(--text-muted)] hover:text-[var(--text-primary)]'
            "
            @click="emit('change-status', tab.key)"
          >
            <span
              v-if="tab.dot"
              class="h-1.5 w-1.5 rounded-full"
              :style="{ backgroundColor: tab.dot }"
            ></span>
            {{ tab.label }} ({{ tab.count }})
          </button>
        </div>

        <!-- Export CSV -->
        <button
          type="button"
          class="inline-flex items-center gap-1.5 rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-3 py-1.5 text-xs font-medium text-[var(--text-primary)] hover:bg-[var(--bg-surface-hover)] cursor-pointer"
          @click="exportCsv"
        >
          Export CSV
        </button>
      </div>
    </div>

    <!-- Queue Table -->
    <div class="overflow-x-auto">
      <table class="w-full text-left border-collapse">
        <thead>
          <tr
            class="border-b border-[var(--border-subtle)] bg-[var(--bg-canvas)]/60 text-[10px] font-semibold uppercase tracking-wider text-[var(--text-muted)]"
          >
            <th class="px-5 py-3">Invoice ID</th>
            <th class="px-4 py-3">Vendor</th>
            <th class="px-4 py-3">PO Number</th>
            <th class="px-4 py-3">Status</th>
            <th class="px-4 py-3">Amount / PO Match</th>
            <th class="px-4 py-3">Audit Evidence / Discrepancy</th>
            <th class="px-5 py-3 text-right">Latency / Cost</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-[var(--border-subtle)] text-xs">
          <tr v-if="loading && invoices.length === 0">
            <td colspan="7" class="px-5 py-12 text-center text-[var(--text-muted)]">
              Loading invoice audit queue...
            </td>
          </tr>
          <tr v-else-if="invoices.length === 0">
            <td colspan="7" class="px-5 py-12 text-center text-[var(--text-muted)]">
              No invoices match the current filter.
              <button
                type="button"
                class="ml-2 font-semibold text-[var(--accent-ok)] underline cursor-pointer"
                @click="emit('open-upload')"
              >
                Upload a PDF invoice
              </button>
            </td>
          </tr>
          <tr
            v-for="inv in invoices"
            :key="inv.id"
            class="transition-colors hover:bg-[var(--bg-surface-hover)] cursor-pointer"
            @click="router.push(`/invoices/${inv.id}`)"
          >
            <td class="px-5 py-3.5 font-mono font-medium text-[var(--text-primary)] whitespace-nowrap">
              {{ inv.invoice_number || `UPLOAD-#${inv.id}` }}
            </td>

            <td class="px-4 py-3.5 text-[var(--text-primary)]">
              <div class="font-medium">
                {{ inv.vendor?.name || inv.extracted_payload?.vendor_name || 'Pending Extraction' }}
              </div>
              <div v-if="inv.vendor?.risk_tier" class="text-[10px] text-[var(--text-muted)]">
                Risk tier: <span class="font-mono uppercase">{{ inv.vendor.risk_tier }}</span>
              </div>
            </td>

            <td class="px-4 py-3.5 font-mono whitespace-nowrap">
              <span v-if="inv.purchase_order?.po_number" class="text-[var(--text-primary)]">
                {{ inv.purchase_order.po_number }}
              </span>
              <span v-else-if="inv.extracted_payload?.po_number" class="text-[var(--accent-warn)]">
                {{ inv.extracted_payload.po_number }} [Unmatched]
              </span>
              <span v-else class="text-[var(--text-muted)]">— [Missing PO]</span>
            </td>

            <td class="px-4 py-3.5 whitespace-nowrap">
              <div class="flex items-center gap-2">
                <span
                  class="inline-flex items-center rounded-full border px-2 py-0.5 font-mono text-[10px] font-semibold"
                  :class="badgeClass(statusMeta(inv.status).tone)"
                >
                  {{ statusMeta(inv.status).label }}
                </span>
                <span
                  v-if="inv.latest_audit_run"
                  class="font-mono text-[11px] text-[var(--text-muted)] ag-num"
                >
                  {{ Math.round(toNum(inv.latest_audit_run.confidence_score) * 100) }}% conf
                </span>
              </div>
            </td>

            <td class="px-4 py-3.5 font-mono whitespace-nowrap ag-num">
              <span class="font-semibold text-[var(--text-primary)]">
                {{
                  inv.extracted_payload?.total_amount !== undefined &&
                  inv.extracted_payload?.total_amount !== null
                    ? formatMoney(
                        inv.extracted_payload.total_amount,
                        inv.extracted_payload.currency || inv.purchase_order?.currency || 'BRL',
                      )
                    : '—'
                }}
              </span>
              <span class="text-[var(--text-muted)]">
                /
                {{
                  inv.purchase_order
                    ? formatMoney(inv.purchase_order.total_amount, inv.purchase_order.currency)
                    : '—'
                }}
              </span>
            </td>

            <td class="px-4 py-3.5 max-w-xs truncate text-[var(--text-primary)]">
              {{ summarizeDiscrepancy(inv) }}
            </td>

            <td class="px-5 py-3.5 text-right font-mono text-[11px] text-[var(--text-muted)] whitespace-nowrap ag-num">
              <template v-if="inv.latest_audit_run">
                {{ inv.latest_audit_run.latency_ms.toLocaleString() }}ms •
                {{ formatUsdCost(inv.latest_audit_run.estimated_cost_usd) }}
              </template>
              <template v-else>—</template>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
