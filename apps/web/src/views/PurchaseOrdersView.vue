<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useDashboardStore } from '@/stores/useDashboardStore'
import type { PurchaseOrder } from '@/types/audit'
import { formatDateTime, formatMoney, formatTaxId, statusMeta, toNum } from '@/utils/formatters'

const route = useRoute()
const router = useRouter()
const dashboardStore = useDashboardStore()
const modalOpen = ref(false)

async function openFromQuery(): Promise<void> {
  const raw = route.query.openPo
  if (raw) {
    const id = Number(raw)
    if (Number.isFinite(id) && id > 0) {
      modalOpen.value = true
      await dashboardStore.fetchPurchaseOrderById(id)
    }
  }
}

onMounted(async () => {
  await dashboardStore.fetchPurchaseOrders(dashboardStore.globalSearch)
  await openFromQuery()
})

watch(
  () => route.query.openPo,
  () => {
    openFromQuery()
  },
)

async function openPoDetail(po: PurchaseOrder): Promise<void> {
  dashboardStore.selectedPurchaseOrder = po
  modalOpen.value = true
  await dashboardStore.fetchPurchaseOrderById(po.id)
}

function closeModal(): void {
  modalOpen.value = false
}

const activePo = computed(() => dashboardStore.selectedPurchaseOrder)

function badgeClass(tone: 'ok' | 'warn' | 'err' | 'info'): string {
  switch (tone) {
    case 'ok':
      return 'bg-[var(--accent-ok-bg)] text-[var(--accent-ok)] border-[var(--accent-ok)]/30'
    case 'warn':
      return 'bg-[var(--accent-warn-bg)] text-[var(--accent-warn)] border-[var(--accent-warn)]/30'
    case 'err':
      return 'bg-[var(--accent-err-bg)] text-[var(--accent-err)] border-[var(--accent-err)]/30'
    default:
      return 'bg-[var(--accent-info-bg)] text-[var(--accent-info)] border-[var(--accent-info)]/30'
  }
}
</script>

<template>
  <section class="ag-card overflow-hidden">
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--border-subtle)] px-5 py-4">
      <div>
        <p class="text-[10px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
          Core ERP Master Data
        </p>
        <h2 class="text-sm font-semibold text-[var(--text-primary)]">
          Approved Purchase Orders ({{ dashboardStore.purchaseOrders.length }})
        </h2>
        <p class="mt-0.5 text-[11px] text-[var(--text-muted)]">
          Click any Purchase Order row to inspect contracted line items, tax rates, and linked invoices.
        </p>
      </div>
    </div>

    <div class="overflow-x-auto">
      <table class="w-full text-left border-collapse text-xs">
        <thead>
          <tr
            class="border-b border-[var(--border-subtle)] bg-[var(--bg-canvas)]/60 text-[10px] font-semibold uppercase tracking-wider text-[var(--text-muted)]"
          >
            <th class="px-5 py-3">PO Number</th>
            <th class="px-4 py-3">Vendor</th>
            <th class="px-4 py-3">Status</th>
            <th class="px-4 py-3">Line Items</th>
            <th class="px-4 py-3">Linked Invoices</th>
            <th class="px-5 py-3 text-right">Contracted Total</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-[var(--border-subtle)]">
          <tr
            v-for="po in dashboardStore.purchaseOrders"
            :key="po.id"
            class="transition-colors hover:bg-[var(--bg-surface-hover)] cursor-pointer"
            @click="openPoDetail(po)"
          >
            <td class="px-5 py-3 font-mono font-semibold text-[var(--text-primary)]">
              {{ po.po_number }}
            </td>
            <td class="px-4 py-3 text-[var(--text-primary)]">
              <div>{{ po.vendor?.name }}</div>
              <div v-if="po.vendor?.risk_tier" class="text-[10px] text-[var(--text-muted)]">
                Risk: <span class="font-mono uppercase">{{ po.vendor.risk_tier }}</span>
              </div>
            </td>
            <td class="px-4 py-3 font-mono text-[11px] uppercase text-[var(--accent-ok)]">
              {{ po.status }}
            </td>
            <td class="px-4 py-3 font-mono text-[11px] text-[var(--text-muted)]">
              {{ (po.items ?? []).map((i) => `${i.quantity}x ${i.sku}`).join(', ') }}
            </td>
            <td class="px-4 py-3 font-mono ag-num">
              <span
                class="rounded-full px-2 py-0.5 text-[11px]"
                :class="
                  (po.invoices_count ?? 0) > 0
                    ? 'bg-[var(--accent-ok-bg)] font-semibold text-[var(--accent-ok)]'
                    : 'text-[var(--text-muted)]'
                "
              >
                {{ po.invoices_count ?? 0 }}
              </span>
            </td>
            <td class="px-5 py-3 text-right font-mono font-semibold ag-num">
              {{ formatMoney(po.total_amount, po.currency) }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Purchase Order Detail Modal / Drawer -->
    <Teleport to="body">
      <div
        v-if="modalOpen && activePo"
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-4 backdrop-blur-xs"
        @click.self="closeModal"
      >
        <div class="ag-card w-full max-w-3xl max-h-[88vh] overflow-y-auto p-6">
          <!-- Header -->
          <div class="flex flex-wrap items-start justify-between gap-3 border-b border-[var(--border-subtle)] pb-4">
            <div>
              <div class="flex items-center gap-2">
                <span class="text-[10px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
                  Purchase Order Contract
                </span>
                <span
                  class="rounded-full bg-[var(--accent-ok-bg)] px-2 py-0.5 font-mono text-[10px] font-semibold uppercase text-[var(--accent-ok)]"
                >
                  {{ activePo.status }}
                </span>
              </div>
              <h3 class="mt-1 font-mono text-lg font-semibold text-[var(--text-primary)]">
                {{ activePo.po_number }}
              </h3>
            </div>

            <div class="flex items-center gap-3">
              <div class="text-right">
                <p class="text-[10px] uppercase text-[var(--text-muted)]">Contracted Ceiling</p>
                <p class="font-mono text-base font-semibold text-[var(--text-primary)] ag-num">
                  {{ formatMoney(activePo.total_amount, activePo.currency) }}
                </p>
              </div>
              <button
                type="button"
                class="rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-2.5 py-1 text-xs text-[var(--text-muted)] hover:text-[var(--text-primary)] cursor-pointer"
                @click="closeModal"
              >
                ✕
              </button>
            </div>
          </div>

          <!-- Metadata Grid -->
          <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-3 rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] p-3.5 text-xs">
            <div>
              <p class="text-[10px] uppercase text-[var(--text-muted)]">Supplier / Vendor</p>
              <p class="mt-0.5 font-semibold text-[var(--text-primary)]">{{ activePo.vendor?.name || '—' }}</p>
              <p class="font-mono text-[10px] text-[var(--text-muted)]">{{ formatTaxId(activePo.vendor?.tax_id) }}</p>
            </div>
            <div>
              <p class="text-[10px] uppercase text-[var(--text-muted)]">Vendor Risk Tier</p>
              <p class="mt-0.5 font-mono font-semibold uppercase text-[var(--text-primary)]">
                {{ activePo.vendor?.risk_tier || '—' }}
              </p>
              <p class="text-[10px] text-[var(--text-muted)]">
                {{ activePo.vendor?.risk_tier === 'low' ? 'Eligible for auto-approve' : 'Forces HITL review' }}
              </p>
            </div>
            <div>
              <p class="text-[10px] uppercase text-[var(--text-muted)]">Expected Delivery &amp; Currency</p>
              <p class="mt-0.5 font-mono text-[var(--text-primary)] ag-num">
                {{ activePo.expected_delivery_date ? activePo.expected_delivery_date.slice(0, 10) : '—' }}
                • {{ activePo.currency }}
              </p>
            </div>
          </div>

          <!-- Contracted Line Items -->
          <div class="mt-5">
            <h4 class="text-[11px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
              Contracted Line Items ({{ (activePo.items ?? []).length }})
            </h4>
            <div class="mt-2 overflow-x-auto rounded-lg border border-[var(--border-subtle)]">
              <table class="w-full text-left border-collapse text-xs">
                <thead>
                  <tr class="border-b border-[var(--border-subtle)] bg-[var(--bg-canvas)]/70 text-[10px] font-semibold uppercase text-[var(--text-muted)]">
                    <th class="px-3.5 py-2">SKU</th>
                    <th class="px-3.5 py-2">Description</th>
                    <th class="px-3.5 py-2 text-right">Qty</th>
                    <th class="px-3.5 py-2 text-right">Unit Price</th>
                    <th class="px-3.5 py-2 text-right">Tax %</th>
                    <th class="px-3.5 py-2 text-right">Line Subtotal</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-[var(--border-subtle)]">
                  <tr v-for="item in activePo.items ?? []" :key="item.id">
                    <td class="px-3.5 py-2.5 font-mono font-semibold text-[var(--text-primary)]">{{ item.sku }}</td>
                    <td class="px-3.5 py-2.5 text-[var(--text-primary)]">{{ item.description }}</td>
                    <td class="px-3.5 py-2.5 text-right font-mono ag-num">{{ item.quantity }}</td>
                    <td class="px-3.5 py-2.5 text-right font-mono ag-num">
                      {{ formatMoney(item.unit_price, activePo.currency) }}
                    </td>
                    <td class="px-3.5 py-2.5 text-right font-mono ag-num">{{ toNum(item.tax_rate).toFixed(2) }}%</td>
                    <td class="px-3.5 py-2.5 text-right font-mono font-semibold ag-num">
                      {{ formatMoney(item.quantity * toNum(item.unit_price), activePo.currency) }}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <!-- Linked Invoices Section -->
          <div class="mt-5">
            <h4 class="text-[11px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
              Linked Audited Invoices ({{ (activePo.invoices ?? []).length }})
            </h4>

            <div
              v-if="dashboardStore.loadingPoDetail && !activePo.invoices"
              class="mt-2 rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] p-4 text-center text-xs text-[var(--text-muted)]"
            >
              Loading linked invoices...
            </div>

            <div
              v-else-if="!activePo.invoices || activePo.invoices.length === 0"
              class="mt-2 rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] p-4 text-center text-xs text-[var(--text-muted)]"
            >
              No supplier invoices have been matched against {{ activePo.po_number }} yet.
            </div>

            <div v-else class="mt-2 space-y-2">
              <div
                v-for="inv in activePo.invoices"
                :key="inv.id"
                class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-3.5 py-2.5 text-xs hover:bg-[var(--bg-surface-hover)] cursor-pointer"
                @click="closeModal(); router.push(`/invoices/${inv.id}`)"
              >
                <div class="flex items-center gap-2.5">
                  <span class="font-mono font-semibold text-[var(--text-primary)]">
                    {{ inv.invoice_number || `UPLOAD-#${inv.id}` }}
                  </span>
                  <span
                    class="rounded-full border px-2 py-0.5 font-mono text-[10px] font-semibold"
                    :class="badgeClass(statusMeta(inv.status).tone)"
                  >
                    {{ statusMeta(inv.status).label }}
                  </span>
                </div>

                <div class="flex items-center gap-3 font-mono text-[11px] text-[var(--text-muted)] ag-num">
                  <span>{{ formatDateTime(inv.created_at) }}</span>
                  <span class="font-semibold text-[var(--accent-ok)] underline">Open HITL Diff →</span>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </Teleport>
  </section>
</template>
