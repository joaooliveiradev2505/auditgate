import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import { apiFetch } from '@/services/api'
import type { InvoiceRecord, StatusCounts } from '@/types/audit'

interface InvoiceListResponse {
  data: InvoiceRecord[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
  }
  status_counts: StatusCounts
}

export const useInvoiceStore = defineStore('invoices', () => {
  const invoices = ref<InvoiceRecord[]>([])
  const currentInvoice = ref<InvoiceRecord | null>(null)
  const statusCounts = ref<StatusCounts>({
    all: 0,
    needs_review: 0,
    auto_approved: 0,
    approved_by_human: 0,
    rejected: 0,
    processing: 0,
  })
  const activeStatus = ref<string>('all')
  const searchQuery = ref<string>('')
  const loadingList = ref(false)
  const loadingDetail = ref(false)
  const uploading = ref(false)
  const reviewing = ref(false)
  const error = ref<string | null>(null)

  const hasProcessingInvoices = computed(
    () => statusCounts.value.processing > 0 || invoices.value.some((i) => i.status === 'processing'),
  )

  async function fetchInvoices(opts?: { status?: string; search?: string; silent?: boolean }): Promise<void> {
    if (opts?.status !== undefined) activeStatus.value = opts.status
    if (opts?.search !== undefined) searchQuery.value = opts.search

    if (!opts?.silent) loadingList.value = true
    error.value = null
    try {
      const params = new URLSearchParams()
      if (activeStatus.value && activeStatus.value !== 'all') {
        params.set('status', activeStatus.value)
      }
      if (searchQuery.value.trim()) {
        params.set('search', searchQuery.value.trim())
      }
      params.set('per_page', '50')

      const resp = await apiFetch<InvoiceListResponse>(`/invoices?${params.toString()}`)
      invoices.value = resp.data
      statusCounts.value = resp.status_counts
    } catch (e) {
      error.value = e instanceof Error ? e.message : 'Failed to load invoice queue'
    } finally {
      loadingList.value = false
    }
  }

  async function fetchInvoiceById(id: number | string, silent = false): Promise<InvoiceRecord | null> {
    if (!silent) loadingDetail.value = true
    error.value = null
    try {
      const data = await apiFetch<InvoiceRecord>(`/invoices/${id}`)
      currentInvoice.value = data
      return data
    } catch (e) {
      error.value = e instanceof Error ? e.message : 'Failed to load invoice details'
      return null
    } finally {
      loadingDetail.value = false
    }
  }

  async function uploadInvoicePdf(file: File): Promise<InvoiceRecord> {
    uploading.value = true
    try {
      const formData = new FormData()
      formData.append('file', file)
      const created = await apiFetch<InvoiceRecord>('/invoices', {
        method: 'POST',
        body: formData,
      })
      await fetchInvoices({ silent: true })
      return created
    } finally {
      uploading.value = false
    }
  }

  async function submitHumanReview(
    id: number,
    decision: 'approve' | 'reject',
    reviewerName: string,
    notes: string,
  ): Promise<InvoiceRecord> {
    reviewing.value = true
    try {
      const resp = await apiFetch<{ status: string; invoice: InvoiceRecord }>(`/invoices/${id}/review`, {
        method: 'POST',
        body: JSON.stringify({
          decision,
          reviewer_name: reviewerName || 'AP Senior Analyst',
          notes: notes || null,
        }),
      })
      await fetchInvoiceById(id, true)
      await fetchInvoices({ silent: true })
      return resp.invoice
    } finally {
      reviewing.value = false
    }
  }

  return {
    invoices,
    currentInvoice,
    statusCounts,
    activeStatus,
    searchQuery,
    loadingList,
    loadingDetail,
    uploading,
    reviewing,
    error,
    hasProcessingInvoices,
    fetchInvoices,
    fetchInvoiceById,
    uploadInvoicePdf,
    submitHumanReview,
  }
})
