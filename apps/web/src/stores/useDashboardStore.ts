import { ref } from 'vue'
import { defineStore } from 'pinia'
import { apiFetch } from '@/services/api'
import type { DashboardMetricsResponse, PurchaseOrder, Vendor } from '@/types/audit'

export const useDashboardStore = defineStore('dashboard', () => {
  const metrics = ref<DashboardMetricsResponse | null>(null)
  const purchaseOrders = ref<PurchaseOrder[]>([])
  const selectedPurchaseOrder = ref<PurchaseOrder | null>(null)
  const loadingPoDetail = ref(false)
  const vendors = ref<Vendor[]>([])
  const globalSearch = ref('')
  const quickResults = ref<{
    invoices: Array<{ id: number; label: string; sub: string; status: string }>
    purchaseOrders: Array<{ id: number; po_number: string; vendor: string; total: string }>
    vendors: Array<{ id: number; name: string; tax_id: string; risk_tier: string }>
  }>({ invoices: [], purchaseOrders: [], vendors: [] })
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function fetchMetrics(): Promise<void> {
    loading.value = true
    error.value = null
    try {
      metrics.value = await apiFetch<DashboardMetricsResponse>('/dashboard/metrics')
    } catch (e) {
      error.value = e instanceof Error ? e.message : 'Failed to load FinOps metrics'
    } finally {
      loading.value = false
    }
  }

  async function fetchPurchaseOrders(search = ''): Promise<void> {
    const q = search ? `?search=${encodeURIComponent(search)}` : ''
    const resp = await apiFetch<{ data: PurchaseOrder[] }>(`/purchase-orders${q}`)
    purchaseOrders.value = resp.data
  }

  async function fetchPurchaseOrderById(id: number): Promise<PurchaseOrder> {
    loadingPoDetail.value = true
    try {
      const po = await apiFetch<PurchaseOrder>(`/purchase-orders/${id}`)
      selectedPurchaseOrder.value = po
      return po
    } finally {
      loadingPoDetail.value = false
    }
  }

  async function fetchVendors(search = ''): Promise<void> {
    const q = search ? `?search=${encodeURIComponent(search)}` : ''
    const resp = await apiFetch<{ data: Vendor[] }>(`/vendors${q}`)
    vendors.value = resp.data
  }

  async function runQuickLookup(term: string): Promise<void> {
    const q = term.trim()
    if (q.length < 2) {
      quickResults.value = { invoices: [], purchaseOrders: [], vendors: [] }
      return
    }
    const enc = encodeURIComponent(q)
    const [invResp, poResp, vResp] = await Promise.all([
      apiFetch<{ data: Array<{ id: number; invoice_number: string | null; status: string; vendor?: { name: string } | null }> }>(
        `/invoices?search=${enc}&per_page=5`,
      ),
      apiFetch<{ data: PurchaseOrder[] }>(`/purchase-orders?search=${enc}`),
      apiFetch<{ data: Vendor[] }>(`/vendors?search=${enc}`),
    ])

    quickResults.value = {
      invoices: invResp.data.slice(0, 5).map((i) => ({
        id: i.id,
        label: i.invoice_number || `UPLOAD-#${i.id}`,
        sub: i.vendor?.name || 'Pending Extraction',
        status: i.status,
      })),
      purchaseOrders: poResp.data.slice(0, 5).map((p) => ({
        id: p.id,
        po_number: p.po_number,
        vendor: p.vendor?.name || '',
        total: `${p.currency} ${p.total_amount}`,
      })),
      vendors: vResp.data.slice(0, 5).map((v) => ({
        id: v.id,
        name: v.name,
        tax_id: v.tax_id,
        risk_tier: v.risk_tier,
      })),
    }
  }

  return {
    metrics,
    purchaseOrders,
    selectedPurchaseOrder,
    loadingPoDetail,
    vendors,
    globalSearch,
    quickResults,
    loading,
    error,
    fetchMetrics,
    fetchPurchaseOrders,
    fetchPurchaseOrderById,
    fetchVendors,
    runQuickLookup,
  }
})
