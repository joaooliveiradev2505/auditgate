<script setup lang="ts">
import { onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import AuditHeaderActions from '@/components/audit/AuditHeaderActions.vue'
import InvoiceDiffSplitView from '@/components/audit/InvoiceDiffSplitView.vue'
import AuditMetadataFooter from '@/components/audit/AuditMetadataFooter.vue'
import { useInvoiceStore } from '@/stores/useInvoiceStore'
import { useDashboardStore } from '@/stores/useDashboardStore'

const route = useRoute()
const invoiceStore = useInvoiceStore()
const dashboardStore = useDashboardStore()
const actionError = ref<string | null>(null)
let pollTimer: number | undefined

async function loadDetail(silent = false): Promise<void> {
  const id = String(route.params.id)
  await invoiceStore.fetchInvoiceById(id, silent)
}

async function handleReview(payload: {
  decision: 'approve' | 'reject'
  reviewerName: string
  notes: string
}): Promise<void> {
  if (!invoiceStore.currentInvoice) return
  actionError.value = null
  try {
    await invoiceStore.submitHumanReview(
      invoiceStore.currentInvoice.id,
      payload.decision,
      payload.reviewerName,
      payload.notes,
    )
    await dashboardStore.fetchMetrics()
  } catch (e) {
    actionError.value = e instanceof Error ? e.message : 'Unable to submit review decision.'
  }
}

onMounted(async () => {
  await loadDetail()
  pollTimer = window.setInterval(() => {
    if (invoiceStore.currentInvoice?.status === 'processing') {
      loadDetail(true)
    }
  }, 2500)
})

watch(
  () => route.params.id,
  () => {
    loadDetail()
  },
)

onUnmounted(() => {
  if (pollTimer) window.clearInterval(pollTimer)
})
</script>

<template>
  <div class="space-y-4">
    <div v-if="invoiceStore.loadingDetail && !invoiceStore.currentInvoice" class="ag-card p-12 text-center text-xs text-[var(--text-muted)]">
      Loading forensic HITL audit comparison...
    </div>

    <div
      v-else-if="invoiceStore.error && !invoiceStore.currentInvoice"
      class="ag-card p-8 text-center text-xs text-[var(--accent-err)]"
    >
      {{ invoiceStore.error }}
    </div>

    <template v-else-if="invoiceStore.currentInvoice">
      <div
        v-if="actionError"
        class="rounded-lg border border-[var(--accent-err)]/40 bg-[var(--accent-err-bg)] px-4 py-2.5 text-xs text-[var(--accent-err)]"
      >
        {{ actionError }}
      </div>

      <AuditHeaderActions
        :invoice="invoiceStore.currentInvoice"
        :reviewing="invoiceStore.reviewing"
        @submit-review="handleReview"
      />

      <InvoiceDiffSplitView :invoice="invoiceStore.currentInvoice" />

      <AuditMetadataFooter :invoice="invoiceStore.currentInvoice" />
    </template>
  </div>
</template>
