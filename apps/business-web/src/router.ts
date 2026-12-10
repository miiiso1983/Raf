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
