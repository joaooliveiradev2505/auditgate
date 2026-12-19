<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useTheme } from '@/composables/useTheme'
import { useInvoiceStore } from '@/stores/useInvoiceStore'
import { useDashboardStore } from '@/stores/useDashboardStore'

const emit = defineEmits<{
  (e: 'open-upload'): void
}>()

const route = useRoute()
const router = useRouter()
const { isDark, toggleTheme } = useTheme()
const invoiceStore = useInvoiceStore()
const dashboardStore = useDashboardStore()

const searchBoxRef = ref<HTMLElement | null>(null)
const dropdownOpen = ref(false)
let debounceTimer: number | undefined

const pendingReviewCount = computed(() => invoiceStore.statusCounts.needs_review)

const hasAnyQuickResult = computed(() => {
  const r = dashboardStore.quickResults
  return r.invoices.length > 0 || r.purchaseOrders.length > 0 || r.vendors.length > 0
})

function applyContextualFilter(value: string): void {
  invoiceStore.searchQuery = value
  dashboardStore.globalSearch = value

  if (route.path === '/') {
    invoiceStore.fetchInvoices({ search: value })
  } else if (route.path === '/purchase-orders') {
    dashboardStore.fetchPurchaseOrders(value)
  } else if (route.path === '/vendors') {
    dashboardStore.fetchVendors(value)
  }
}

function onUnifiedSearch(event: Event): void {
  const value = (event.target as HTMLInputElement).value
  dashboardStore.globalSearch = value

  if (debounceTimer) window.clearTimeout(debounceTimer)
  debounceTimer = window.setTimeout(async () => {
    applyContextualFilter(value)
    if (value.trim().length >= 2) {
      await dashboardStore.runQuickLookup(value)
      dropdownOpen.value = true
    } else {
      dropdownOpen.value = false
    }
  }, 160)
}

function clearSearch(): void {
  dashboardStore.globalSearch = ''
  dropdownOpen.value = false
  applyContextualFilter('')
}

function jumpToInvoice(id: number): void {
  dropdownOpen.value = false
  router.push(`/invoices/${id}`)
}

async function jumpToPo(id: number): Promise<void> {
  dropdownOpen.value = false
  await router.push({ path: '/purchase-orders', query: { openPo: String(id) } })
}

async function jumpToVendor(name: string): Promise<void> {
  dropdownOpen.value = false
  dashboardStore.globalSearch = name
  await router.push('/vendors')
  await dashboardStore.fetchVendors(name)
}

function handleOutsideClick(e: MouseEvent): void {
  if (searchBoxRef.value && !searchBoxRef.value.contains(e.target as Node)) {
    dropdownOpen.value = false
  }
}

onMounted(() => {
  document.addEventListener('mousedown', handleOutsideClick)
})

onUnmounted(() => {
  document.removeEventListener('mousedown', handleOutsideClick)
  if (debounceTimer) window.clearTimeout(debounceTimer)
})
</script>

<template>
  <header
    class="sticky top-0 z-30 border-b border-[var(--border-subtle)] bg-[var(--bg-surface)]/95 backdrop-blur-sm"
  >
    <div class="mx-auto max-w-[1440px] px-4 sm:px-6">
      <!-- Top Row: Official Logo, Unified Global Search, Security Pill, Theme Toggle & Upload CTA -->
      <div class="flex flex-wrap items-center justify-between gap-3 py-3">
        <RouterLink to="/" class="flex items-center gap-3 group">
          <img
            :src="isDark ? '/logo-mark-dark.png' : '/logo-mark.png'"
            alt="AuditGate Logo"
            class="h-10 w-10 object-contain drop-shadow-2xs transition-transform duration-200 group-hover:scale-105"
          />
          <div>
            <div class="flex items-center gap-2">
              <span class="text-base font-bold tracking-tight text-[var(--text-primary)]">
                AuditGate
              </span>
              <span
                class="rounded border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-1.5 py-0.5 font-mono text-[10px] text-[var(--text-muted)]"
              >
                v1.0
              </span>
            </div>
            <p class="text-[11px] text-[var(--text-muted)]">
              Hybrid ERP &amp; Applied AI Invoice Auditing
            </p>
          </div>
        </RouterLink>

        <div class="flex flex-1 items-center justify-end gap-2.5 max-w-2xl">
          <!-- Single Unified Search (Invoices + Purchase Orders + Vendors) -->
          <div ref="searchBoxRef" class="relative flex-1 max-w-md">
            <svg
              class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-muted)]"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
            >
              <circle cx="11" cy="11" r="7" />
              <path d="M20 20l-3.5-3.5" stroke-linecap="round" />
            </svg>
            <input
              :value="dashboardStore.globalSearch"
              type="text"
              placeholder="Search POs, invoices, vendors, or CNPJ..."
              class="w-full rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] py-1.5 pl-9 pr-8 text-xs text-[var(--text-primary)] placeholder:text-[var(--text-muted)] focus:border-[var(--accent-ok)] focus:outline-none"
              @input="onUnifiedSearch"
              @focus="dashboardStore.globalSearch.trim().length >= 2 && (dropdownOpen = true)"
            />
            <button
              v-if="dashboardStore.globalSearch"
              type="button"
              title="Clear search"
              class="absolute right-2.5 top-1/2 -translate-y-1/2 text-xs text-[var(--text-muted)] hover:text-[var(--text-primary)] cursor-pointer"
              @click="clearSearch"
            >
              ✕
            </button>

            <!-- Unified Omnibox Dropdown -->
            <div
              v-if="dropdownOpen && dashboardStore.globalSearch.trim().length >= 2"
              class="ag-card absolute left-0 right-0 top-full mt-1.5 z-50 max-h-96 overflow-y-auto p-2 text-xs"
            >
              <div v-if="!hasAnyQuickResult" class="px-3 py-4 text-center text-[var(--text-muted)]">
                No matching invoices, purchase orders, or vendors for "{{ dashboardStore.globalSearch }}".
              </div>

              <template v-else>
                <!-- Invoices group -->
                <div v-if="dashboardStore.quickResults.invoices.length > 0" class="mb-1.5">
                  <p class="px-2.5 py-1 text-[10px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
                    Invoices
                  </p>
                  <button
                    v-for="inv in dashboardStore.quickResults.invoices"
                    :key="`q-inv-${inv.id}`"
                    type="button"
                    class="flex w-full items-center justify-between gap-2 rounded-md px-2.5 py-1.5 text-left hover:bg-[var(--bg-surface-hover)] cursor-pointer"
                    @click="jumpToInvoice(inv.id)"
                  >
                    <div>
                      <span class="font-mono font-semibold text-[var(--text-primary)]">{{ inv.label }}</span>
                      <span class="ml-2 text-[11px] text-[var(--text-muted)]">{{ inv.sub }}</span>
                    </div>
                    <span class="font-mono text-[10px] uppercase text-[var(--accent-ok)]">{{ inv.status }}</span>
                  </button>
                </div>

                <!-- Purchase Orders group -->
                <div v-if="dashboardStore.quickResults.purchaseOrders.length > 0" class="mb-1.5">
                  <p class="px-2.5 py-1 text-[10px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
                    Purchase Orders
                  </p>
                  <button
                    v-for="po in dashboardStore.quickResults.purchaseOrders"
                    :key="`q-po-${po.id}`"
                    type="button"
                    class="flex w-full items-center justify-between gap-2 rounded-md px-2.5 py-1.5 text-left hover:bg-[var(--bg-surface-hover)] cursor-pointer"
                    @click="jumpToPo(po.id)"
                  >
                    <div>
                      <span class="font-mono font-semibold text-[var(--text-primary)]">{{ po.po_number }}</span>
                      <span class="ml-2 text-[11px] text-[var(--text-muted)]">{{ po.vendor }}</span>
                    </div>
                    <span class="font-mono text-[11px] text-[var(--text-primary)] ag-num">{{ po.total }}</span>
                  </button>
                </div>

                <!-- Vendors group -->
                <div v-if="dashboardStore.quickResults.vendors.length > 0">
                  <p class="px-2.5 py-1 text-[10px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
                    Vendors
                  </p>
                  <button
                    v-for="v in dashboardStore.quickResults.vendors"
                    :key="`q-v-${v.id}`"
                    type="button"
                    class="flex w-full items-center justify-between gap-2 rounded-md px-2.5 py-1.5 text-left hover:bg-[var(--bg-surface-hover)] cursor-pointer"
                    @click="jumpToVendor(v.name)"
                  >
                    <span class="font-medium text-[var(--text-primary)]">{{ v.name }}</span>
                    <span class="font-mono text-[10px] uppercase text-[var(--text-muted)]">
                      {{ v.risk_tier }} risk
                    </span>
                  </button>
                </div>
              </template>
            </div>
          </div>

          <span
            class="hidden lg:inline-flex items-center gap-1.5 rounded-full border border-[var(--border-subtle)] bg-[var(--accent-ok-bg)] px-2.5 py-1 font-mono text-[11px] font-medium text-[var(--accent-ok)]"
          >
            <span class="h-1.5 w-1.5 rounded-full bg-[var(--accent-ok)]"></span>
            HMAC-SHA256 Verified
          </span>

          <!-- Theme Toggle -->
          <button
            type="button"
            :title="isDark ? 'Switch to Warm Sand Light (#DED4A2)' : 'Switch to Matte Graphite Dark'"
            class="inline-flex items-center gap-1.5 rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-2.5 py-1.5 text-xs font-medium text-[var(--text-primary)] hover:bg-[var(--bg-surface-hover)] cursor-pointer"
            @click="toggleTheme"
          >
            <svg
              v-if="isDark"
              class="h-4 w-4 text-[var(--accent-warn)]"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
            >
              <circle cx="12" cy="12" r="4" />
              <path
                d="M12 2v2m0 16v2M4.93 4.93l1.41 1.41m11.32 11.32l1.41 1.41M2 12h2m16 0h2M4.93 19.07l1.41-1.41m11.32-11.32l1.41-1.41"
                stroke-linecap="round"
              />
            </svg>
            <svg
              v-else
              class="h-4 w-4 text-[var(--text-muted)]"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
            >
              <path d="M21 12.79A9 9 0 1111.21 3 7 7 0 0021 12.79z" stroke-linejoin="round" />
            </svg>
            <span class="hidden sm:inline">{{ isDark ? 'Graphite' : 'Sand' }}</span>
          </button>

          <!-- Primary Upload Action -->
          <button
            type="button"
            class="inline-flex items-center gap-1.5 rounded-lg bg-[var(--accent-ok)] px-3.5 py-1.5 text-xs font-semibold text-white shadow-xs hover:opacity-95 cursor-pointer"
            @click="emit('open-upload')"
          >
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
              <path d="M12 16V4m0 0l-4 4m4-4l4 4M4 18v2h16v-2" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
            Upload PDF
          </button>
        </div>
      </div>

      <!-- Second Row: Status Strip & Primary Navigation Tabs -->
      <div
        class="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--border-subtle)]/70 py-2 text-xs"
      >
        <div class="hidden sm:flex items-center gap-2 text-[11px] text-[var(--text-muted)]">
          <span
            class="inline-flex items-center gap-1.5 rounded-md border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-2 py-0.5 font-mono"
          >
            <span class="h-1.5 w-1.5 rounded-full bg-[var(--accent-ok)]"></span>
            Decimal Math Enforced
          </span>
          <span
            class="inline-flex items-center gap-1 rounded-md border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-2 py-0.5 font-mono"
          >
            Idempotent Locks
          </span>
          <span
            v-if="invoiceStore.hasProcessingInvoices"
            class="inline-flex items-center gap-1.5 rounded-md border border-[var(--border-subtle)] bg-[var(--accent-info-bg)] px-2 py-0.5 font-mono text-[var(--accent-info)]"
          >
            <span class="h-1.5 w-1.5 animate-pulse rounded-full bg-[var(--accent-info)]"></span>
            Queue Processing ({{ invoiceStore.statusCounts.processing }})
          </span>
        </div>

        <nav class="flex items-center gap-1">
          <RouterLink
            to="/"
            class="relative rounded-md px-3 py-1 font-medium transition-all duration-200"
            :class="
              route.path === '/'
                ? 'bg-[var(--bg-surface-hover)] text-[var(--text-primary)] shadow-2xs'
                : 'text-[var(--text-muted)] hover:text-[var(--text-primary)] hover:bg-[var(--bg-surface-hover)]/50'
            "
          >
            Dashboard &amp; Queue
            <span
              v-if="pendingReviewCount > 0"
              class="ml-1.5 rounded-full bg-[var(--accent-warn-bg)] px-1.5 py-0.2 font-mono text-[10px] font-semibold text-[var(--accent-warn)] ag-num"
            >
              {{ pendingReviewCount }}
            </span>
            <span
              v-if="route.path === '/'"
              class="absolute inset-x-2 -bottom-[9px] h-[2px] rounded-full bg-[var(--accent-ok)]"
            ></span>
          </RouterLink>

          <RouterLink
            to="/purchase-orders"
            class="relative rounded-md px-3 py-1 font-medium transition-all duration-200"
            :class="
              route.path === '/purchase-orders'
                ? 'bg-[var(--bg-surface-hover)] text-[var(--text-primary)] shadow-2xs'
                : 'text-[var(--text-muted)] hover:text-[var(--text-primary)] hover:bg-[var(--bg-surface-hover)]/50'
            "
          >
            Purchase Orders
            <span
              v-if="route.path === '/purchase-orders'"
              class="absolute inset-x-2 -bottom-[9px] h-[2px] rounded-full bg-[var(--accent-ok)]"
            ></span>
          </RouterLink>

          <RouterLink
            to="/vendors"
            class="relative rounded-md px-3 py-1 font-medium transition-all duration-200"
            :class="
              route.path === '/vendors'
                ? 'bg-[var(--bg-surface-hover)] text-[var(--text-primary)] shadow-2xs'
                : 'text-[var(--text-muted)] hover:text-[var(--text-primary)] hover:bg-[var(--bg-surface-hover)]/50'
            "
          >
            Vendors
            <span
              v-if="route.path === '/vendors'"
              class="absolute inset-x-2 -bottom-[9px] h-[2px] rounded-full bg-[var(--accent-ok)]"
            ></span>
          </RouterLink>
        </nav>
      </div>
    </div>
  </header>
</template>
