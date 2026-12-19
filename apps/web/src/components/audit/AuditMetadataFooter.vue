<script setup lang="ts">
import type { InvoiceRecord } from '@/types/audit'

defineProps<{
  invoice: InvoiceRecord
}>()
</script>

<template>
  <footer class="ag-card px-5 py-3.5 text-[11px] text-[var(--text-muted)]">
    <div class="flex flex-wrap items-center justify-between gap-2 font-mono">
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <span>
          Audit Run ID:
          <strong class="text-[var(--text-primary)]">
            {{ invoice.latest_audit_run ? `#${String(invoice.latest_audit_run.id).padStart(4, '0')}` : 'PENDING' }}
          </strong>
        </span>
        <span>•</span>
        <span>Engine: FastAPI (Python 3.12 / PyMuPDF)</span>
        <template v-if="invoice.latest_audit_run">
          <span>•</span>
          <span>
            Model:
            <strong class="text-[var(--text-primary)]">{{ invoice.latest_audit_run.model_used }}</strong>
            ({{ invoice.latest_audit_run.prompt_version }})
          </span>
          <span>•</span>
          <span class="ag-num">
            Tokens: {{ invoice.latest_audit_run.input_tokens }} in /
            {{ invoice.latest_audit_run.output_tokens }} out
          </span>
        </template>
      </div>

      <div class="truncate max-w-md">
        Idempotency Key: <span class="text-[var(--text-primary)]">{{ invoice.idempotency_key }}</span>
      </div>
    </div>

    <div class="mt-2.5 flex flex-wrap items-center gap-2 font-mono text-[10px]">
      <span
        class="rounded-full border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-2.5 py-0.5 text-[var(--text-primary)]"
      >
        HMAC-SHA256 Signed
      </span>
      <span
        class="rounded-full border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-2.5 py-0.5 text-[var(--text-primary)]"
      >
        Idempotent Webhook (SELECT FOR UPDATE)
      </span>
      <span
        class="rounded-full border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-2.5 py-0.5 text-[var(--text-primary)]"
      >
        Deterministic Decimal Math
      </span>
      <span
        v-if="invoice.latest_audit_run?.fallback_triggered"
        class="rounded-full border border-[var(--accent-warn)]/40 bg-[var(--accent-warn-bg)] px-2.5 py-0.5 text-[var(--accent-warn)]"
      >
        Resilience Fallback Triggered
      </span>
    </div>
  </footer>
</template>
