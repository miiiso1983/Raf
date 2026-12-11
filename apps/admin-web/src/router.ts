import { createRouter, createWebHistory } from 'vue-router'
import { useSession } from '@rafgo/web-core'

export const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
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
        { path: 'companies', name: 'companies', component: () => import('./views/directory/CompaniesView.vue') },
        { path: 'companies/:id', name: 'company', component: () => import('./views/directory/CompanyDetail.vue'), props: true },
        { path: 'promoters', name: 'promoters', component: () => import('./views/directory/PromotersView.vue') },
        { path: 'promoters/:id', name: 'promoter', component: () => import('./views/directory/PromoterDetail.vue'), props: true },
        { path: 'finance', name: 'finance', component: () => import('./views/finance/FinanceOverview.vue') },
        { path: 'finance/invoices', name: 'fin-invoices', component: () => import('./views/finance/FinanceInvoices.vue') },
        { path: 'finance/rules', name: 'fin-rules', component: () => import('./views/finance/CommissionRules.vue') },
        { path: 'finance/credit', name: 'fin-credit', component: () => import('./views/finance/CreditLimits.vue') },
        { path: 'finance/disputes', name: 'fin-disputes', component: () => import('./views/finance/PaymentDisputes.vue') },
        { path: 'disputes', name: 'disputes', component: () => import('./views/trust/DisputeCenter.vue') },
        { path: 'disputes/:id', name: 'dispute', component: () => import('./views/trust/DisputeCase.vue'), props: true },
        { path: 'risk', name: 'risk', component: () => import('./views/trust/RiskCenter.vue') },
        { path: 'risk/cases/:id', name: 'risk-case', component: () => import('./views/trust/RiskCase.vue'), props: true },
        { path: 'portfolio', name: 'portfolio', component: () => import('./views/trust/PortfolioReview.vue') },
        { path: 'academy', name: 'academy', component: () => import('./views/trust/AcademyView.vue') },
        { path: 'academy/:id', name: 'academy-course', component: () => import('./views/trust/AcademyCourse.vue'), props: true },
        { path: 'support', name: 'support', component: () => import('./views/trust/SupportDesk.vue') },
        { path: 'growth', name: 'growth', component: () => import('./views/trust/GrowthView.vue') },
        { path: 'crm', name: 'crm', component: () => import('./views/trust/CrmView.vue') },
        { path: 'crm/:id', name: 'crm-lead', component: () => import('./views/trust/CrmLead.vue'), props: true },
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
