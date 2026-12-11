import { createRouter, createWebHistory } from 'vue-router'
import { loadMe, useSession } from '@rafgo/web-core'

export const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/login', name: 'login', component: () => import('./views/LoginView.vue'), meta: { public: true } },
    { path: '/', name: 'contexts', component: () => import('./views/ContextPicker.vue') },
    { path: '/organizations/new', name: 'org-create', component: () => import('./views/CreateOrganization.vue') },
    {
      path: '/o/:org',
      component: () => import('./views/OrgShell.vue'),
      props: true,
      children: [
        { path: '', name: 'overview', component: () => import('./views/OverviewView.vue'), props: true },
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
