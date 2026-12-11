import { createRouter, createWebHistory } from 'vue-router'
import { useSession } from '@rafgo/web-core'

export const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/login', name: 'login', component: () => import('./views/LoginView.vue'), meta: { public: true } },
    {
      path: '/',
      component: () => import('./views/AdminShell.vue'),
      children: [
        { path: '', redirect: { name: 'verification' } },
        { path: 'verification', name: 'verification', component: () => import('./views/VerificationQueue.vue') },
        { path: 'verification/:id', name: 'case', component: () => import('./views/VerificationCase.vue'), props: true },
        { path: 'retail', name: 'retail', component: () => import('./views/RetailReview.vue') },
        { path: 'finance', name: 'finance', component: () => import('./views/finance/FinanceOverview.vue') },
        { path: 'finance/invoices', name: 'fin-invoices', component: () => import('./views/finance/FinanceInvoices.vue') },
        { path: 'finance/rules', name: 'fin-rules', component: () => import('./views/finance/CommissionRules.vue') },
        { path: 'finance/credit', name: 'fin-credit', component: () => import('./views/finance/CreditLimits.vue') },
        { path: 'finance/disputes', name: 'fin-disputes', component: () => import('./views/finance/PaymentDisputes.vue') },
        { path: 'reports', name: 'reports', component: () => import('./views/ReportsView.vue') },
        { path: 'settings', name: 'settings', component: () => import('./views/SettingsView.vue') },
        { path: 'audit', name: 'audit', component: () => import('./views/AuditView.vue') },
      ],
    },
  ],
})

// The admin token (MFA-verified, 12h) is only issued after the TOTP step, so a token alone is not enough here.
router.beforeEach((to) => {
  const { state } = useSession()
  if (to.meta.public) return true
  if (!state.token || sessionStorage.getItem('rg.admin') !== '1') return { name: 'login' }
  return true
})
