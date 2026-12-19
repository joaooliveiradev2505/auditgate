<script setup lang="ts">
import { onMounted, onUnmounted } from 'vue'
import FinOpsKpiCards from '@/components/dashboard/FinOpsKpiCards.vue'
import CostLatencyChart from '@/components/dashboard/CostLatencyChart.vue'
import PipelineDonutChart from '@/components/dashboard/PipelineDonutChart.vue'
import InvoiceQueueTable from '@/components/dashboard/InvoiceQueueTable.vue'
import { useDashboardStore } from '@/stores/useDashboardStore'
import { useInvoiceStore } from '@/stores/useInvoiceStore'

const emit = defineEmits<{
  (e: 'open-upload'): void
}>()

const dashboardStore = useDashboardStore()
const invoiceStore = useInvoiceStore()

let pollTimer: number | undefined

async function loadAll(silent = false): Promise<void> {
  await Promise.all([
    dashboardStore.fetchMetrics(),
    invoiceStore.fetchInvoices({ silent }),
  ])
}

onMounted(async () => {
  await loadAll()
  pollTimer = window.setInterval(() => {
    if (invoiceStore.hasProcessingInvoices) {
      loadAll(true)
    }
  }, 3500)
})

onUnmounted(() => {
  if (pollTimer) window.clearInterval(pollTimer)
})
</script>

<template>
  <div class="space-y-5">
    <!-- FinOps KPI Strip -->
    <FinOpsKpiCards :kpis="dashboardStore.metrics?.kpis ?? null" :loading="dashboardStore.loading" />

    <!-- Charts Grid (65% / 35%) -->
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-12">
      <div class="lg:col-span-8">
        <CostLatencyChart :series="dashboardStore.metrics?.timeseries ?? []" />
      </div>
      <div class="lg:col-span-4">
        <PipelineDonutChart :pipeline="dashboardStore.metrics?.pipeline ?? null" />
      </div>
    </div>

    <!-- Live Invoice Audit Queue -->
    <InvoiceQueueTable
      :invoices="invoiceStore.invoices"
      :status-counts="invoiceStore.statusCounts"
      :active-status="invoiceStore.activeStatus"
      :loading="invoiceStore.loadingList"
      @change-status="(st) => invoiceStore.fetchInvoices({ status: st })"
      @open-upload="emit('open-upload')"
    />
  </div>
</template>
