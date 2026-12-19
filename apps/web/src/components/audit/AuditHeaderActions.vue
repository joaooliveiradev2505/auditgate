<script setup lang="ts">
import { computed, ref } from 'vue'
import type { InvoiceRecord } from '@/types/audit'
import { resolveApiUrl } from '@/services/api'
import { formatDateTime, formatUsdCost, statusMeta, toNum } from '@/utils/formatters'

const props = defineProps<{
  invoice: InvoiceRecord
  reviewing?: boolean
}>()

const emit = defineEmits<{
  (e: 'submit-review', payload: { decision: 'approve' | 'reject'; reviewerName: string; notes: string }): void
}>()

const reviewModalDecision = ref<'approve' | 'reject' | null>(null)
const reviewerName = ref('AP Senior Analyst')
const reviewNotes = ref('')

const run = computed(() => props.invoice.latest_audit_run)
const isImmutable = computed(() => props.invoice.status === 'approved_by_human')
const isProcessing = computed(() => props.invoice.status === 'processing')
const pdfHref = computed(() => resolveApiUrl(`/invoices/${props.invoice.id}/file`))

const bannerTone = computed(() => {
  const tone = statusMeta(props.invoice.status).tone
  if (tone === 'ok') return 'border-[var(--accent-ok)]/35 bg-[var(--accent-ok-bg)] text-[var(--accent-ok)]'
  if (tone === 'err') return 'border-[var(--accent-err)]/35 bg-[var(--accent-err-bg)] text-[var(--accent-err)]'
  if (tone === 'info') return 'border-[var(--accent-info)]/35 bg-[var(--accent-info-bg)] text-[var(--accent-info)]'
  return 'border-[var(--accent-warn)]/35 bg-[var(--accent-warn-bg)] text-[var(--accent-warn)]'
})

const bannerHeadline = computed(() => {
  switch (props.invoice.status) {
    case 'needs_review':
      return 'Needs Human Review • Discrepancy / Threshold Flagged'
    case 'auto_approved':
      return 'Auto-Approved • Clean Deterministic Match'
    case 'approved_by_human':
      return `Approved by Human (${props.invoice.reviewed_by || 'Operator'}) • Immutable`
    case 'rejected':
      return props.invoice.reviewed_by
        ? `Rejected by Human (${props.invoice.reviewed_by})`
        : 'Auto-Rejected • Critical Rule Triggered'
    default:
      return 'Processing • Async AI Audit Running'
  }
})

function openConfirm(decision: 'approve' | 'reject'): void {
  reviewModalDecision.value = decision
  reviewNotes.value = ''
}

function confirmReview(): void {
  if (!reviewModalDecision.value) return
  emit('submit-review', {
    decision: reviewModalDecision.value,
    reviewerName: reviewerName.value,
    notes: reviewNotes.value,
  })
  reviewModalDecision.value = null
}
</script>

<template>
  <section class="ag-card p-4 sm:p-5">
    <div class="flex flex-wrap items-center justify-between gap-4">
      <!-- Breadcrumb -->
      <div>
        <div class="flex items-center gap-1.5 text-xs text-[var(--text-muted)]">
          <RouterLink to="/" class="hover:text-[var(--text-primary)] underline">Invoices</RouterLink>
          <span>/</span>
          <span class="font-mono font-semibold text-[var(--text-primary)]">
            {{ invoice.invoice_number || `UPLOAD-#${invoice.id}` }}
          </span>
          <template v-if="run">
            <span>/</span>
            <span class="font-mono">Audit #{{ String(run.id).padStart(4, '0') }}</span>
          </template>
        </div>
        <p v-if="invoice.reviewed_at" class="mt-1 text-[11px] text-[var(--text-muted)]">
          Human decision recorded {{ formatDateTime(invoice.reviewed_at) }}
          <template v-if="invoice.review_notes"> — "{{ invoice.review_notes }}"</template>
        </p>
      </div>

      <!-- Central Status & Telemetry Banner -->
      <div class="rounded-lg border px-3.5 py-2 text-xs" :class="bannerTone">
        <div class="font-semibold">{{ bannerHeadline }}</div>
        <div v-if="run" class="mt-0.5 font-mono text-[11px] opacity-90 ag-num">
          Confidence: {{ Math.round(toNum(run.confidence_score) * 100) }}% • Latency:
          {{ run.latency_ms.toLocaleString() }} ms • Cost: {{ formatUsdCost(run.estimated_cost_usd) }}
        </div>
      </div>

      <!-- Actions: View PDF, Reject, Approve -->
      <div class="flex flex-wrap items-center gap-2">
        <a
          :href="pdfHref"
          target="_blank"
          rel="noopener noreferrer"
          class="inline-flex items-center gap-1.5 rounded-lg border border-[var(--border-strong)] bg-[var(--bg-canvas)] px-3 py-1.5 text-xs font-medium text-[var(--text-primary)] hover:bg-[var(--bg-surface-hover)]"
        >
          View PDF
        </a>

        <template v-if="isImmutable">
          <span
            class="inline-flex items-center gap-1.5 rounded-lg border border-[var(--accent-ok)]/40 bg-[var(--accent-ok-bg)] px-3 py-1.5 font-mono text-xs font-semibold text-[var(--accent-ok)]"
            title="Human approvals are immutable even against late webhooks"
          >
            🔒 Immutable Human Approval
          </span>
        </template>
        <template v-else>
          <button
            type="button"
            :disabled="reviewing || isProcessing || invoice.status === 'rejected'"
            class="inline-flex items-center gap-1.5 rounded-lg border border-[var(--accent-err)]/50 bg-[var(--accent-err-bg)] px-3.5 py-1.5 text-xs font-semibold text-[var(--accent-err)] hover:opacity-90 disabled:opacity-40 cursor-pointer"
            @click="openConfirm('reject')"
          >
            ✕ Reject Invoice
          </button>

          <button
            type="button"
            :disabled="reviewing || isProcessing"
            class="inline-flex items-center gap-1.5 rounded-lg bg-[var(--accent-ok)] px-3.5 py-1.5 text-xs font-semibold text-white hover:opacity-95 disabled:opacity-40 cursor-pointer"
            @click="openConfirm('approve')"
          >
            ✓ Approve Invoice
          </button>
        </template>
      </div>
    </div>

    <!-- Confirmation Dialog for HITL Decision -->
    <Teleport to="body">
      <div
        v-if="reviewModalDecision"
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4 backdrop-blur-xs"
        @click.self="reviewModalDecision = null"
      >
        <div class="ag-card w-full max-w-md p-5">
          <h3 class="text-sm font-semibold text-[var(--text-primary)]">
            {{ reviewModalDecision === 'approve' ? 'Confirm Human Approval (Immutable)' : 'Confirm Invoice Rejection' }}
          </h3>
          <p class="mt-1 text-xs text-[var(--text-muted)]">
            <template v-if="reviewModalDecision === 'approve'">
              Once marked <code class="font-mono">approved_by_human</code>, this state is locked and cannot be downgraded by late webhooks.
            </template>
            <template v-else>
              This invoice will be transitioned to <code class="font-mono">rejected</code> and blocked from AP payout.
            </template>
          </p>

          <div class="mt-3 space-y-2.5">
            <div>
              <label class="block text-[11px] font-medium text-[var(--text-muted)]">Reviewer Name</label>
              <input
                v-model="reviewerName"
                type="text"
                class="mt-1 w-full rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-3 py-1.5 text-xs text-[var(--text-primary)]"
              />
            </div>
            <div>
              <label class="block text-[11px] font-medium text-[var(--text-muted)]">Audit Justification / Notes</label>
              <textarea
                v-model="reviewNotes"
                rows="3"
                placeholder="Optional reason for audit trail..."
                class="mt-1 w-full rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-3 py-1.5 text-xs text-[var(--text-primary)]"
              ></textarea>
            </div>
          </div>

          <div class="mt-4 flex justify-end gap-2">
            <button
              type="button"
              class="rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-3 py-1.5 text-xs text-[var(--text-primary)] cursor-pointer"
              @click="reviewModalDecision = null"
            >
              Cancel
            </button>
            <button
              type="button"
              class="rounded-lg px-3.5 py-1.5 text-xs font-semibold text-white cursor-pointer"
              :class="reviewModalDecision === 'approve' ? 'bg-[var(--accent-ok)]' : 'bg-[var(--accent-err)]'"
              @click="confirmReview"
            >
              {{ reviewModalDecision === 'approve' ? 'Approve & Lock' : 'Confirm Reject' }}
            </button>
          </div>
        </div>
      </div>
    </Teleport>
  </section>
</template>
