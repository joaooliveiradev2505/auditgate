<script setup lang="ts">
import { onMounted } from 'vue'
import { useDashboardStore } from '@/stores/useDashboardStore'
import { formatTaxId } from '@/utils/formatters'

const dashboardStore = useDashboardStore()

onMounted(() => {
  dashboardStore.fetchVendors(dashboardStore.globalSearch)
})

function riskClass(tier: string): string {
  if (tier === 'low') return 'bg-[var(--accent-ok-bg)] text-[var(--accent-ok)]'
  if (tier === 'high') return 'bg-[var(--accent-err-bg)] text-[var(--accent-err)]'
  return 'bg-[var(--accent-warn-bg)] text-[var(--accent-warn)]'
}
</script>

<template>
  <section class="ag-card overflow-hidden">
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--border-subtle)] px-5 py-4">
      <div>
        <p class="text-[10px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
          Supplier Risk Governance
        </p>
        <h2 class="text-sm font-semibold text-[var(--text-primary)]">
          Registered ERP Vendors ({{ dashboardStore.vendors.length }})
        </h2>
      </div>
    </div>

    <div class="overflow-x-auto">
      <table class="w-full text-left border-collapse text-xs">
        <thead>
          <tr class="border-b border-[var(--border-subtle)] bg-[var(--bg-canvas)]/60 text-[10px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
            <th class="px-5 py-3">Vendor Name</th>
            <th class="px-4 py-3">Tax ID (CNPJ)</th>
            <th class="px-4 py-3">HITL Risk Tier</th>
            <th class="px-4 py-3 text-right">Purchase Orders</th>
            <th class="px-5 py-3 text-right">Audited Invoices</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-[var(--border-subtle)]">
          <tr v-for="v in dashboardStore.vendors" :key="v.id" class="hover:bg-[var(--bg-surface-hover)]">
            <td class="px-5 py-3 font-medium text-[var(--text-primary)]">{{ v.name }}</td>
            <td class="px-4 py-3 font-mono text-[var(--text-muted)]">{{ formatTaxId(v.tax_id) }}</td>
            <td class="px-4 py-3">
              <span class="rounded-full px-2.5 py-0.5 font-mono text-[10px] font-semibold uppercase" :class="riskClass(v.risk_tier)">
                {{ v.risk_tier }}
              </span>
            </td>
            <td class="px-4 py-3 text-right font-mono ag-num">{{ v.purchase_orders_count ?? 0 }}</td>
            <td class="px-5 py-3 text-right font-mono ag-num">{{ v.invoices_count ?? 0 }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
