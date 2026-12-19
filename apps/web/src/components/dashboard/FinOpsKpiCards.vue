<script setup lang="ts">
import { computed } from 'vue'
import type { DashboardMetricsResponse } from '@/types/audit'
import { formatCompactTokens, formatMoney, formatUsdCost } from '@/utils/formatters'

const props = defineProps<{
  kpis: DashboardMetricsResponse['kpis'] | null
  loading?: boolean
}>()

const openaiPct = computed(() => props.kpis?.provider_breakdown.openai?.pct ?? 0)
const anthropicPct = computed(() => props.kpis?.provider_breakdown.anthropic?.pct ?? 0)
const heuristicPct = computed(() => props.kpis?.provider_breakdown.heuristic?.pct ?? 0)
</script>

<template>
  <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
    <!-- Card 1: Protected Savings -->
    <article class="ag-card p-4 flex flex-col justify-between">
      <div class="flex items-start justify-between gap-2">
        <div>
          <p class="text-[11px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
            Protected Savings
          </p>
          <p class="mt-1.5 font-mono text-2xl font-semibold text-[var(--text-primary)] ag-num">
            {{ kpis ? formatMoney(kpis.protected_savings, 'BRL') : '—' }}
          </p>
        </div>
        <svg class="h-8 w-14 text-[var(--accent-ok)]" viewBox="0 0 64 28" fill="none">
          <path
            d="M2 22 L14 17 L24 19 L36 11 L48 13 L62 4"
            stroke="currentColor"
            stroke-width="2.2"
            stroke-linecap="round"
            stroke-linejoin="round"
          />
        </svg>
      </div>
      <div class="mt-3 flex flex-wrap items-center gap-2 text-[11px]">
        <span
          class="rounded-full bg-[var(--accent-ok-bg)] px-2 py-0.5 font-mono font-medium text-[var(--accent-ok)] ag-num"
        >
          {{ kpis?.blocked_discrepancies_count ?? 0 }} discrepancies caught
        </span>
        <span v-if="kpis?.prevented_duplicates_count" class="text-[var(--text-muted)] ag-num">
          • {{ kpis.prevented_duplicates_count }} duplicates
        </span>
      </div>
      <p class="mt-2 text-[11px] text-[var(--text-muted)]">
        Prevented overbilling, phantom items &amp; duplicate payouts
      </p>
    </article>

    <!-- Card 2: Total LLM Cost -->
    <article class="ag-card p-4 flex flex-col justify-between">
      <div>
        <p class="text-[11px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
          Total LLM Cost
        </p>
        <p class="mt-1.5 font-mono text-2xl font-semibold text-[var(--text-primary)] ag-num">
          {{ kpis ? formatUsdCost(kpis.total_llm_cost_usd) : '—' }}
        </p>
        <p class="mt-1 font-mono text-[11px] text-[var(--text-muted)] ag-num">
          Avg {{ kpis ? formatUsdCost(kpis.avg_cost_per_invoice_usd) : '$0.0000' }} / audit •
          {{ formatCompactTokens(kpis?.total_tokens ?? 0) }} tokens
        </p>
      </div>

      <!-- Provider Distribution Bar -->
      <div class="mt-3">
        <div class="flex h-2 w-full overflow-hidden rounded-full bg-[var(--bg-canvas)] border border-[var(--border-subtle)]">
          <div :style="{ width: `${openaiPct}%` }" class="bg-[var(--accent-ok)] transition-all"></div>
          <div :style="{ width: `${anthropicPct}%` }" class="bg-[var(--accent-warn)] transition-all"></div>
          <div :style="{ width: `${heuristicPct}%` }" class="bg-[var(--accent-info)] transition-all"></div>
        </div>
        <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-[10px] text-[var(--text-muted)] ag-num">
          <span class="inline-flex items-center gap-1">
            <span class="h-2 w-2 rounded-full bg-[var(--accent-ok)]"></span>
            OpenAI {{ openaiPct }}%
          </span>
          <span class="inline-flex items-center gap-1">
            <span class="h-2 w-2 rounded-full bg-[var(--accent-warn)]"></span>
            Anthropic {{ anthropicPct }}%
          </span>
          <span class="inline-flex items-center gap-1">
            <span class="h-2 w-2 rounded-full bg-[var(--accent-info)]"></span>
            Heuristic {{ heuristicPct }}%
          </span>
        </div>
      </div>
    </article>

    <!-- Card 3: Avg Latency -->
    <article class="ag-card p-4 flex flex-col justify-between">
      <div class="flex items-start justify-between gap-2">
        <div>
          <p class="text-[11px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
            Avg Latency
          </p>
          <p class="mt-1.5 font-mono text-2xl font-semibold text-[var(--text-primary)] ag-num">
            {{ kpis ? `${kpis.avg_latency_ms.toLocaleString()} ms` : '—' }}
          </p>
        </div>
        <div class="flex items-end gap-0.5 h-7 pt-1">
          <span class="w-1 h-3 rounded-xs bg-[var(--border-strong)]"></span>
          <span class="w-1 h-5 rounded-xs bg-[var(--accent-ok)]/70"></span>
          <span class="w-1 h-4 rounded-xs bg-[var(--border-strong)]"></span>
          <span class="w-1 h-6 rounded-xs bg-[var(--accent-ok)]"></span>
          <span class="w-1 h-3.5 rounded-xs bg-[var(--border-strong)]"></span>
          <span class="w-1 h-5 rounded-xs bg-[var(--accent-ok)]/80"></span>
        </div>
      </div>

      <div class="mt-3 flex items-center gap-2 text-[11px]">
        <span
          class="rounded-full bg-[var(--accent-ok-bg)] px-2 py-0.5 font-mono font-medium text-[var(--accent-ok)] ag-num"
        >
          P95: {{ kpis?.p95_latency_ms.toLocaleString() ?? 0 }} ms
        </span>
      </div>
      <p class="mt-2 font-mono text-[11px] text-[var(--text-muted)]">
        Tool budget: 8.0s • Connect: 2.0s
      </p>
    </article>

    <!-- Card 4: Fallback & Resilience Rate -->
    <article class="ag-card p-4 flex flex-col justify-between">
      <div class="flex items-start justify-between gap-2">
        <div>
          <p class="text-[11px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
            Fallback Rate
          </p>
          <p class="mt-1.5 font-mono text-2xl font-semibold text-[var(--text-primary)] ag-num">
            {{ kpis ? `${kpis.fallback_rate_pct.toFixed(2)}%` : '—' }}
          </p>
        </div>
        <div
          class="flex h-9 w-9 items-center justify-center rounded-full border-2 border-[var(--border-strong)] font-mono text-[10px] text-[var(--text-muted)] ag-num"
        >
          {{ kpis?.fallback_runs_count ?? 0 }}/{{ kpis?.total_audit_runs ?? 0 }}
        </div>
      </div>

      <p class="mt-3 font-mono text-[11px] text-[var(--text-muted)] ag-num">
        {{ kpis?.fallback_runs_count ?? 0 }} LLM fallback • {{ kpis?.fail_closed_runs_count ?? 0 }} fail-closed
      </p>
      <div class="mt-2">
        <span
          class="inline-block rounded border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-2 py-0.5 font-mono text-[10px] text-[var(--text-muted)]"
        >
          OpenAI → Anthropic → Heuristic
        </span>
      </div>
    </article>
  </section>
</template>
