<script setup lang="ts">
import { computed, ref } from 'vue'
import type { DashboardMetricsResponse } from '@/types/audit'
import { formatUsdCost } from '@/utils/formatters'

const props = defineProps<{
  series: DashboardMetricsResponse['timeseries']
}>()

const activeIndex = ref<number | null>(null)

const W = 640
const H = 210
const PAD = { top: 20, right: 56, bottom: 30, left: 48 }
const innerW = W - PAD.left - PAD.right
const innerH = H - PAD.top - PAD.bottom

const maxLatency = computed(() => {
  const m = Math.max(...props.series.map((p) => p.avg_latency_ms), 100)
  return Math.ceil(m * 1.15)
})

const maxCost = computed(() => {
  const m = Math.max(...props.series.map((p) => p.cumulative_cost_usd), 0.001)
  return m * 1.15
})

const points = computed(() => {
  const n = props.series.length
  if (n === 0) return []
  return props.series.map((item, idx) => {
    const x = PAD.left + (n === 1 ? innerW / 2 : (idx / (n - 1)) * innerW)
    const yLat = PAD.top + innerH - (item.avg_latency_ms / maxLatency.value) * innerH
    const yCost = PAD.top + innerH - (item.cumulative_cost_usd / maxCost.value) * innerH
    return { ...item, x, yLat, yCost, idx }
  })
})

function buildSmoothPath(coords: Array<{ x: number; y: number }>): string {
  if (coords.length === 0) return ''
  if (coords.length === 1) return `M ${coords[0].x} ${coords[0].y}`
  let d = `M ${coords[0].x.toFixed(1)} ${coords[0].y.toFixed(1)}`
  for (let i = 0; i < coords.length - 1; i++) {
    const curr = coords[i]
    const next = coords[i + 1]
    const cpx = ((curr.x + next.x) / 2).toFixed(1)
    d += ` C ${cpx} ${curr.y.toFixed(1)}, ${cpx} ${next.y.toFixed(1)}, ${next.x.toFixed(1)} ${next.y.toFixed(1)}`
  }
  return d
}

const latencyPath = computed(() =>
  buildSmoothPath(points.value.map((p) => ({ x: p.x, y: p.yLat }))),
)

const costPath = computed(() =>
  buildSmoothPath(points.value.map((p) => ({ x: p.x, y: p.yCost }))),
)

const hoveredPoint = computed(() => {
  if (points.value.length === 0) return null
  if (activeIndex.value !== null && points.value[activeIndex.value]) {
    return points.value[activeIndex.value]
  }
  return points.value[points.value.length - 1]
})
</script>

<template>
  <article class="ag-card p-5 flex flex-col justify-between">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div>
        <h2 class="text-xs font-semibold uppercase tracking-wider text-[var(--text-muted)]">
          FinOps &amp; Performance Metrics
        </h2>
        <p class="text-xs text-[var(--text-muted)] mt-0.5">
          Latency (ms) vs. Cumulative LLM Cost (USD)
        </p>
      </div>

      <div class="flex items-center gap-3 text-[11px] font-mono">
        <span class="inline-flex items-center gap-1.5 text-[var(--accent-ok)]">
          <span class="h-2 w-2 rounded-full bg-[var(--accent-ok)]"></span>
          Latency (ms)
        </span>
        <span class="inline-flex items-center gap-1.5 text-[var(--accent-warn)]">
          <span class="h-2 w-2 rounded-full bg-[var(--accent-warn)]"></span>
          Cumulative Cost
        </span>
      </div>
    </div>

    <div v-if="series.length === 0" class="py-14 text-center text-xs text-[var(--text-muted)]">
      No audit telemetry recorded yet. Upload an invoice PDF to populate FinOps metrics.
    </div>

    <div v-else class="mt-3 relative">
      <!-- Hover Readout Pill -->
      <div
        v-if="hoveredPoint"
        class="mb-2 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-3 py-1.5 font-mono text-[11px] ag-num"
      >
        <span class="font-semibold text-[var(--text-primary)]">{{ hoveredPoint.label }}</span>
        <div class="flex items-center gap-4">
          <span class="text-[var(--accent-ok)]">Latency: {{ hoveredPoint.avg_latency_ms }} ms</span>
          <span class="text-[var(--accent-warn)]">
            Cumulative: {{ formatUsdCost(hoveredPoint.cumulative_cost_usd) }}
          </span>
          <span class="text-[var(--text-muted)]">{{ hoveredPoint.runs_count }} run(s)</span>
        </div>
      </div>

      <svg :viewBox="`0 0 ${W} ${H}`" class="w-full h-52 overflow-visible select-none">
        <!-- Horizontal Grid Lines -->
        <g v-for="step in [0, 0.25, 0.5, 0.75, 1]" :key="step">
          <line
            :x1="PAD.left"
            :x2="W - PAD.right"
            :y1="PAD.top + innerH * (1 - step)"
            :y2="PAD.top + innerH * (1 - step)"
            stroke="var(--border-subtle)"
            stroke-dasharray="3 3"
            stroke-width="1"
          />
          <text
            :x="PAD.left - 8"
            :y="PAD.top + innerH * (1 - step) + 3"
            text-anchor="end"
            fill="var(--text-muted)"
            class="font-mono text-[9px]"
          >
            {{ Math.round(maxLatency * step) }}ms
          </text>
          <text
            :x="W - PAD.right + 8"
            :y="PAD.top + innerH * (1 - step) + 3"
            text-anchor="start"
            fill="var(--text-muted)"
            class="font-mono text-[9px]"
          >
            {{ formatUsdCost(maxCost * step) }}
          </text>
        </g>

        <!-- Dual Paths -->
        <path :d="latencyPath" fill="none" stroke="var(--accent-ok)" stroke-width="2.3" />
        <path :d="costPath" fill="none" stroke="var(--accent-warn)" stroke-width="2.1" />

        <!-- Interactive Data Points -->
        <g v-for="pt in points" :key="pt.idx" class="cursor-pointer" @mouseenter="activeIndex = pt.idx">
          <line
            v-if="hoveredPoint?.idx === pt.idx"
            :x1="pt.x"
            :x2="pt.x"
            :y1="PAD.top"
            :y2="PAD.top + innerH"
            stroke="var(--border-strong)"
            stroke-dasharray="2 2"
          />
          <circle :cx="pt.x" :cy="pt.yLat" r="4" fill="var(--bg-surface)" stroke="var(--accent-ok)" stroke-width="2" />
          <circle :cx="pt.x" :cy="pt.yCost" r="3.5" fill="var(--accent-warn)" />
          <text
            :x="pt.x"
            :y="H - 8"
            text-anchor="middle"
            fill="var(--text-muted)"
            class="font-mono text-[9px]"
          >
            {{ pt.label }}
          </text>
        </g>
      </svg>
    </div>
  </article>
</template>
