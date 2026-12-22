import { createRouter, createWebHistory } from 'vue-router'
import { loadMe, useSession } from '@rafgo/web-core'

export const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    { path: '/login', name: 'login', component: () => import('./views/LoginView.vue'), meta: { public: true } },
    { path: '/', name: 'contexts', component: () => import('./views/ContextPicker.vue') },
    { path: '/organizations/new', name: 'org-create', component: () => import('./views/CreateOrganization.vue') },
    {
      path: '/o/:org',
      component: () => import('./views/OrgShell.vue'),
      props: true,
      children: [
        { path: '', name: 'overview', component: () => import('./views/HomeView.vue'), props: true },
        { path: 'company', name: 'company', component: () => import('./views/CompanyView.vue'), props: true },
        { path: 'branches', name: 'branches', component: () => import('./views/BranchesView.vue'), props: true },
        { path: 'members', name: 'members', component: () => import('./views/MembersView.vue'), props: true },
        { path: 'retail', name: 'retail', component: () => import('./views/RetailView.vue'), props: true },
        { path: 'tasks', name: 'tasks', component: () => import('./views/tasks/TasksView.vue'), props: true },
        { path: 'tasks/new', name: 'task-new', component: () => import('./views/tasks/TaskCreate.vue'), props: true },
        { path: 'tasks/:task', name: 'task', component: () => import('./views/tasks/TaskDetail.vue'), props: true },
        { path: 'tasks/:task/work/:assignment', name: 'work', component: () => import('./views/tasks/WorkReview.vue'), props: true },
        { path: 'sop-templates', name: 'sops', component: () => import('./views/tasks/SopTemplatesView.vue'), props: true },
        { path: 'sop-templates/:template', name: 'sop', component: () => import('./views/tasks/SopEditor.vue'), props: true },
        { path: 'recurring', name: 'recurring', component: () => import('./views/tasks/RecurringView.vue'), props: true },
        { path: 'favorites', name: 'favorites', component: () => import('./views/tasks/FavoritesView.vue'), props: true },
        { path: 'receivables', name: 'receivables', component: () => import('./views/finance/ReceivablesView.vue'), props: true },
        { path: 'receivables/:receivable', name: 'receivable', component: () => import('./views/finance/ReceivableDetail.vue'), props: true },
        { path: 'billing', name: 'billing', component: () => import('./views/finance/BillingView.vue'), props: true },
        { path: 'billing/:invoice', name: 'invoice', component: () => import('./views/finance/InvoiceDetail.vue'), props: true },
        { path: 'approvals', name: 'approvals', component: () => import('./views/enterprise/ApprovalsView.vue'), props: true },
        { path: 'approvals/workflows', name: 'workflows', component: () => import('./views/enterprise/WorkflowsView.vue'), props: true },
        { path: 'approvals/:approval', name: 'approval', component: () => import('./views/enterprise/ApprovalDetail.vue'), props: true },
        { path: 'budgets', name: 'budgets', component: () => import('./views/enterprise/BudgetsView.vue'), props: true },
        { path: 'budgets/:budget', name: 'budget', component: () => import('./views/enterprise/BudgetDetail.vue'), props: true },
        { path: 'catalog', name: 'catalog', component: () => import('./views/enterprise/CatalogView.vue'), props: true },
        { path: 'import', name: 'import', component: () => import('./views/enterprise/TaskImportView.vue'), props: true },
        { path: 'campaigns', name: 'campaigns', component: () => import('./views/enterprise/CampaignsView.vue'), props: true },
        { path: 'campaigns/:campaign', name: 'campaign', component: () => import('./views/enterprise/CampaignDetail.vue'), props: true },
        { path: 'reports', name: 'reports', component: () => import('./views/enterprise/ReportsView.vue'), props: true },
        { path: 'reports/shelf', name: 'shelf', component: () => import('./views/enterprise/ShelfReportView.vue'), props: true },
        { path: 'reports/shelf/:store', name: 'shelf-store', component: () => import('./views/enterprise/ShelfStoreView.vue'), props: true },
        { path: 'disputes', name: 'disputes', component: () => import('./views/trust/DisputesView.vue'), props: true },
        { path: 'disputes/:dispute', name: 'dispute', component: () => import('./views/trust/DisputeDetail.vue'), props: true },
        { path: 'messages', name: 'messages', component: () => import('./views/trust/MessagesView.vue'), props: true },
        { path: 'courses', name: 'courses', component: () => import('./views/trust/CoursesView.vue'), props: true },
        { path: 'courses/:course', name: 'course', component: () => import('./views/trust/CourseView.vue'), props: true },
        { path: 'workers/:worker/passport', name: 'passport', component: () => import('./views/trust/WorkerPassport.vue'), props: true },
        { path: 'referral', name: 'referral', component: () => import('./views/trust/ReferralView.vue'), props: true },
        { path: 'notifications', name: 'notifications', component: () => import('./views/NotificationsView.vue'), props: true },
      ],
    },
  ],
})

router.beforeEach(async (to) => {
  const { state, switchContext } = useSession()
  if (to.meta.public) return true
  if (!state.token) return { name: 'login' }
  if (!state.me) {
    try {
      await loadMe()
    } catch {
      return { name: 'login' }
    }
  }
  // The org in the URL must be one of the user's own contexts; the server enforces this too.
  if (typeof to.params.org === 'string') {
    const key = `org:${to.params.org}`
    if (!state.me?.contexts.some((c) => c.key === key)) return { name: 'contexts' }
    if (state.context !== key) switchContext(key)
  }
  return true
})
