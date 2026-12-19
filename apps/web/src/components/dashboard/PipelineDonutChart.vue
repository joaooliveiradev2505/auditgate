<script setup lang="ts">
import { computed } from 'vue'
import type { DashboardMetricsResponse } from '@/types/audit'

const props = defineProps<{
  pipeline: DashboardMetricsResponse['pipeline'] | null
}>()

const RADIUS = 54
const CIRC = 2 * Math.PI * RADIUS

const segments = computed(() => {
  const b = props.pipeline?.breakdown
  const total = props.pipeline?.total_invoices || 0
  const approvedCount = (b?.auto_approved?.count ?? 0) + (b?.approved_by_human?.count ?? 0)
  const reviewCount = b?.needs_review?.count ?? 0
  const rejectedCount = b?.rejected?.count ?? 0
  const processingCount = b?.processing?.count ?? 0

  const rows = [
    {
      key: 'approved',
      label: 'Approved (Auto + Human)',
      count: approvedCount,
      pct: total > 0 ? Math.round((approvedCount / total) * 1000) / 10 : 0,
      color: 'var(--accent-ok)',
    },
    {
      key: 'needs_review',
      label: 'Needs Human Review',
      count: reviewCount,
      pct: b?.needs_review?.pct ?? 0,
      color: 'var(--accent-warn)',
    },
    {
      key: 'rejected',
      label: 'Rejected',
      count: rejectedCount,
      pct: b?.rejected?.pct ?? 0,
      color: 'var(--accent-err)',
    },
  ]

  if (processingCount > 0) {
    rows.push({
      key: 'processing',
      label: 'Processing Queue',
      count: processingCount,
      pct: b?.processing?.pct ?? 0,
      color: 'var(--accent-info)',
    })
  }

  let offset = 0
  return rows.map((r) => {
    const length = total > 0 ? (r.count / total) * CIRC : 0
    const seg = {
      ...r,
      dasharray: `${length} ${CIRC - length}`,
      dashoffset: -offset,
    }
    offset += length
    return seg
  })
})
</script>

<template>
  <article class="ag-card p-5 flex flex-col justify-between">
    <div>
      <h2 class="text-xs font-semibold uppercase tracking-wider text-[var(--text-muted)]">
        Audit Pipeline Breakdown
      </h2>
      <p class="text-xs text-[var(--text-muted)] mt-0.5">
        Risk-aware HITL governance distribution
      </p>
    </div>

    <div class="my-4 flex flex-col sm:flex-row items-center gap-6">
      <!-- SVG Donut -->
      <div class="relative flex h-36 w-36 shrink-0 items-center justify-center">
        <svg viewBox="0 0 140 140" class="h-full w-full -rotate-90">
          <circle
            cx="70"
            cy="70"
            :r="RADIUS"
            fill="none"
            stroke="var(--bg-canvas)"
            stroke-width="16"
          />
          <circle
            v-for="seg in segments"
            :key="seg.key"
            cx="70"
            cy="70"
            :r="RADIUS"
            fill="none"
            :stroke="seg.color"
            stroke-width="16"
            :stroke-dasharray="seg.dasharray"
            :stroke-dashoffset="seg.dashoffset"
          />
        </svg>
        <div class="absolute inset-0 flex flex-col items-center justify-center text-center">
          <span class="font-mono text-2xl font-bold text-[var(--text-primary)] ag-num">
            {{ pipeline?.total_invoices ?? 0 }}
          </span>
          <span class="text-[10px] text-[var(--text-muted)]">Total Invoices</span>
        </div>
      </div>

      <!-- Legend Rows -->
      <div class="flex-1 w-full space-y-3">
        <div v-for="seg in segments" :key="seg.key">
          <div class="flex items-center justify-between text-xs ag-num">
            <span class="font-medium text-[var(--text-primary)]">
              <span class="font-mono font-semibold">{{ seg.count }}</span> {{ seg.label }}
            </span>
            <span class="font-mono text-[11px] text-[var(--text-muted)]">({{ seg.pct }}%)</span>
          </div>
          <div class="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-[var(--bg-canvas)]">
            <div
              class="h-full rounded-full transition-all"
              :style="{ width: `${seg.pct}%`, backgroundColor: seg.color }"
            ></div>
          </div>
        </div>
      </div>
    </div>

    <div
      class="flex items-center gap-2 rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-3 py-2 text-xs"
    >
      <svg
        class="h-4 w-4 shrink-0 text-[var(--accent-ok)]"
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
      >
        <path d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" stroke-linecap="round" stroke-linejoin="round" />
      </svg>
      <span class="text-[11px] text-[var(--text-primary)] ag-num">
        <strong class="font-mono">{{ pipeline?.evidence_grounding_rate_pct ?? 100 }}%</strong>
        Evidence Grounding (Verbatim PDF Quotes)
      </span>
    </div>
  </article>
</template>
