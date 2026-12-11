<script setup lang="ts">
import { useRouter } from 'vue-router'
import { ShellControls, localized, useI18n, useSession } from '@rafgo/web-core'

defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { activeContext, can, logout } = useSession()
const router = useRouter()
async function signOut() {
  await logout()
  router.push({ name: 'login' })
}
</script>

<template>
  <div class="rg-shell">
    <nav class="rg-sidebar" :aria-label="t('app.business')">
      <div class="rg-brand"><span dir="ltr">Raf<b>Go</b></span></div>
      <RouterLink :to="{ name: 'overview', params: { org } }" exact-active-class="router-link-active">{{ t('nav.overview') }}</RouterLink>
      <RouterLink v-if="can('tasks.view')" :to="{ name: 'tasks', params: { org } }">{{ t('nav.tasks') }}</RouterLink>
      <RouterLink v-if="can('tasks.view')" :to="{ name: 'recurring', params: { org } }">{{ t('nav.recurring') }}</RouterLink>
      <RouterLink v-if="can('tasks.view')" :to="{ name: 'sops', params: { org } }">{{ t('nav.sops') }}</RouterLink>
      <RouterLink v-if="can('campaigns.manage') || can('tasks.view')" :to="{ name: 'campaigns', params: { org } }">{{ t('nav.campaigns') }}</RouterLink>
      <RouterLink v-if="can('tasks.import_excel')" :to="{ name: 'import', params: { org } }">{{ t('nav.import') }}</RouterLink>
      <RouterLink :to="{ name: 'approvals', params: { org } }">{{ t('nav.approvals') }}</RouterLink>
      <RouterLink v-if="can('favorites.manage')" :to="{ name: 'favorites', params: { org } }">{{ t('nav.favorites') }}</RouterLink>
      <RouterLink v-if="can('receivables.view')" :to="{ name: 'receivables', params: { org } }">{{ t('nav.receivables') }}</RouterLink>
      <RouterLink v-if="can('invoices.view')" :to="{ name: 'billing', params: { org } }">{{ t('nav.billing') }}</RouterLink>
      <RouterLink v-if="can('budgets.view')" :to="{ name: 'budgets', params: { org } }">{{ t('nav.budgets') }}</RouterLink>
      <RouterLink v-if="can('tasks.view')" :to="{ name: 'catalog', params: { org } }">{{ t('nav.catalog') }}</RouterLink>
      <RouterLink v-if="can('reports.view')" :to="{ name: 'reports', params: { org } }">{{ t('nav.reports') }}</RouterLink>
      <RouterLink :to="{ name: 'notifications', params: { org } }">{{ t('nav.notifications') }}</RouterLink>
      <RouterLink v-if="can('branches.view')" :to="{ name: 'branches', params: { org } }">{{ t('nav.branches') }}</RouterLink>
      <RouterLink v-if="can('members.view')" :to="{ name: 'members', params: { org } }">{{ t('nav.members') }}</RouterLink>
      <RouterLink :to="{ name: 'retail', params: { org } }">{{ t('nav.retail') }}</RouterLink>
    </nav>
    <div>
      <header class="rg-topbar">
        <RouterLink :to="{ name: 'contexts' }" :title="t('shell.switch_account')">
          {{ activeContext ? (typeof activeContext.name === 'string' ? activeContext.name : localized(activeContext.name, locale)) : '' }} ⇄
        </RouterLink>
        <div class="rg-row"><ShellControls /><button class="rg-btn rg-btn-secondary" @click="signOut">{{ t('auth.logout') }}</button></div>
      </header>
      <main id="rg-main" class="rg-main"><RouterView /></main>
    </div>
  </div>
</template>
