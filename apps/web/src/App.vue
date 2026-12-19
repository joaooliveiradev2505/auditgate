<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import TopNavbar from '@/components/layout/TopNavbar.vue'
import UploadInvoiceModal from '@/components/modals/UploadInvoiceModal.vue'
import { useTheme } from '@/composables/useTheme'
import { useDashboardStore } from '@/stores/useDashboardStore'

useTheme()

const router = useRouter()
const uploadModalOpen = ref(false)
const transitionName = ref<'ag-slide-next' | 'ag-slide-prev' | 'ag-detail-fade'>('ag-detail-fade')
const dashboardStore = useDashboardStore()

router.beforeEach((to, from) => {
  const toIdx = typeof to.meta.tabIndex === 'number' ? to.meta.tabIndex : null
  const fromIdx = typeof from.meta.tabIndex === 'number' ? from.meta.tabIndex : null

  if (toIdx !== null && fromIdx !== null && toIdx !== fromIdx) {
    transitionName.value = toIdx > fromIdx ? 'ag-slide-next' : 'ag-slide-prev'
  } else {
    transitionName.value = 'ag-detail-fade'
  }
})
</script>

<template>
  <div class="min-h-screen flex flex-col overflow-x-clip">
    <TopNavbar @open-upload="uploadModalOpen = true" />

    <main class="mx-auto w-full max-w-[1440px] flex-1 px-4 py-5 sm:px-6">
      <RouterView v-slot="{ Component, route }">
        <Transition :name="transitionName" mode="out-in">
          <component :is="Component" :key="route.path" @open-upload="uploadModalOpen = true" />
        </Transition>
      </RouterView>
    </main>

    <UploadInvoiceModal
      :open="uploadModalOpen"
      @close="uploadModalOpen = false"
      @uploaded="dashboardStore.fetchMetrics()"
    />
  </div>
</template>
