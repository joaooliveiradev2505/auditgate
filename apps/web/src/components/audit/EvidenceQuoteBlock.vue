<script setup lang="ts">
import type { SeverityLevel } from '@/types/audit'

defineProps<{
  quote: string
  type?: string
  severity?: SeverityLevel
  confidence?: number | string
}>()
</script>

<template>
  <div
    class="mt-2 rounded-r-lg border border-[var(--border-subtle)] border-l-[3px] border-l-[var(--accent-warn)] bg-[var(--accent-warn-bg)] px-3.5 py-2.5"
  >
    <div class="flex flex-wrap items-center justify-between gap-2">
      <span class="text-[10px] font-semibold uppercase tracking-wider text-[var(--accent-warn)]">
        Verbatim Evidence Quote (Document Grounding)
      </span>
      <span v-if="type" class="font-mono text-[10px] uppercase text-[var(--text-muted)]">
        {{ type }} <template v-if="severity">• {{ severity }}</template>
      </span>
    </div>
    <p class="mt-1 font-mono text-xs text-[var(--text-primary)] break-words">
      evidence_quote: "{{ quote }}"
    </p>
    <p v-if="confidence !== undefined" class="mt-1 font-mono text-[10px] text-[var(--text-muted)] ag-num">
      PyMuPDF Literal Extraction • Confidence: {{ confidence }}
    </p>
  </div>
</template>
