import { createRouter, createWebHistory } from 'vue-router'
import DashboardView from '@/views/DashboardView.vue'
import InvoiceDetailView from '@/views/InvoiceDetailView.vue'
import PurchaseOrdersView from '@/views/PurchaseOrdersView.vue'
import VendorsView from '@/views/VendorsView.vue'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  scrollBehavior(_to, _from, savedPosition) {
    if (savedPosition) return savedPosition
    return { top: 0, behavior: 'smooth' }
  },
  routes: [
    {
      path: '/',
      name: 'dashboard',
      component: DashboardView,
      meta: { tabIndex: 0 },
    },
    {
      path: '/purchase-orders',
      name: 'purchase-orders',
      component: PurchaseOrdersView,
      meta: { tabIndex: 1 },
    },
    {
      path: '/vendors',
      name: 'vendors',
      component: VendorsView,
      meta: { tabIndex: 2 },
    },
    {
      path: '/invoices/:id',
      name: 'invoice-detail',
      component: InvoiceDetailView,
      meta: { isDetail: true },
    },
  ],
})

export default router
