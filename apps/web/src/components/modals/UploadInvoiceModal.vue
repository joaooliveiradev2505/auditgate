<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { useInvoiceStore } from '@/stores/useInvoiceStore'

defineProps<{
  open: boolean
}>()

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'uploaded'): void
}>()

const router = useRouter()
const invoiceStore = useInvoiceStore()
const selectedFile = ref<File | null>(null)
const dragActive = ref(false)
const uploadError = ref<string | null>(null)

function handleFiles(files: FileList | null): void {
  uploadError.value = null
  const file = files?.[0]
  if (!file) return
  if (file.size > 10 * 1024 * 1024) {
    uploadError.value = 'File exceeds 10 MB maximum intake limit.'
    return
  }
  selectedFile.value = file
}

function onDrop(e: DragEvent): void {
  dragActive.value = false
  handleFiles(e.dataTransfer?.files ?? null)
}

async function submitUpload(): Promise<void> {
  if (!selectedFile.value) return
  uploadError.value = null
  try {
    const created = await invoiceStore.uploadInvoicePdf(selectedFile.value)
    selectedFile.value = null
    emit('uploaded')
    emit('close')
    router.push(`/invoices/${created.id}`)
  } catch (e) {
    uploadError.value = e instanceof Error ? e.message : 'Upload rejected by server.'
  }
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="open"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4 backdrop-blur-xs"
      @click.self="emit('close')"
    >
      <div class="ag-card w-full max-w-lg p-6">
        <div class="flex items-start justify-between gap-3">
          <div>
            <h3 class="text-base font-semibold text-[var(--text-primary)]">
              Upload Supplier Invoice (PDF)
            </h3>
            <p class="mt-0.5 text-xs text-[var(--text-muted)]">
              Enforces MIME + <code class="font-mono">%PDF-</code> magic bytes (max 10 MB) and dispatches async HMAC-signed audit.
            </p>
          </div>
          <button
            type="button"
            class="rounded-md p-1 text-[var(--text-muted)] hover:bg-[var(--bg-surface-hover)] cursor-pointer"
            @click="emit('close')"
          >
            ✕
          </button>
        </div>

        <label
          class="mt-4 flex flex-col items-center justify-center rounded-xl border-2 border-dashed p-8 text-center transition-colors cursor-pointer"
          :class="
            dragActive
              ? 'border-[var(--accent-ok)] bg-[var(--accent-ok-bg)]'
              : 'border-[var(--border-strong)] bg-[var(--bg-canvas)] hover:bg-[var(--bg-surface-hover)]'
          "
          @dragover.prevent="dragActive = true"
          @dragleave.prevent="dragActive = false"
          @drop.prevent="onDrop"
        >
          <input
            type="file"
            accept="application/pdf,.pdf"
            class="hidden"
            @change="handleFiles(($event.target as HTMLInputElement).files)"
          />
          <svg
            class="h-9 w-9 text-[var(--accent-ok)]"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="1.8"
          >
            <path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z" />
            <path d="M14 2v6h6M12 18v-6m0 0l-2.5 2.5M12 12l2.5 2.5" stroke-linecap="round" stroke-linejoin="round" />
          </svg>

          <p v-if="!selectedFile" class="mt-2.5 text-xs font-medium text-[var(--text-primary)]">
            Drag &amp; drop an invoice PDF here, or <span class="text-[var(--accent-ok)] underline">browse</span>
          </p>
          <div v-else class="mt-2.5">
            <p class="font-mono text-xs font-semibold text-[var(--text-primary)]">
              {{ selectedFile.name }}
            </p>
            <p class="font-mono text-[11px] text-[var(--text-muted)] ag-num">
              {{ (selectedFile.size / 1024).toFixed(1) }} KB
            </p>
          </div>
        </label>

        <div
          v-if="uploadError"
          class="mt-3 rounded-lg border border-[var(--accent-err)]/40 bg-[var(--accent-err-bg)] px-3 py-2 text-xs text-[var(--accent-err)]"
        >
          {{ uploadError }}
        </div>

        <div class="mt-5 flex items-center justify-end gap-2">
          <button
            type="button"
            class="rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-canvas)] px-3.5 py-1.5 text-xs font-medium text-[var(--text-primary)] hover:bg-[var(--bg-surface-hover)] cursor-pointer"
            @click="emit('close')"
          >
            Cancel
          </button>
          <button
            type="button"
            :disabled="!selectedFile || invoiceStore.uploading"
            class="rounded-lg bg-[var(--accent-ok)] px-4 py-1.5 text-xs font-semibold text-white disabled:opacity-50 cursor-pointer"
            @click="submitUpload"
          >
            {{ invoiceStore.uploading ? 'Dispatching Audit...' : 'Queue AI Audit' }}
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
