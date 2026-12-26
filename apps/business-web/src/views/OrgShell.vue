<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { AppShell, NavIcon, NotificationBell, ShellControls, localized, useI18n, useSession, type AppNotification, type NavGroup } from '@rafgo/web-core'
import { notificationLink } from '../notificationLinks'

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { state, activeContext, can, logout } = useSession()
const router = useRouter()
async function signOut() {
  await logout()
  router.push({ name: 'login' })
}
const ctxName = computed(() => (activeContext.value ? (typeof activeContext.value.name === 'string' ? activeContext.value.name : localized(activeContext.value.name, locale.value)) : ''))
const userName = computed(() => state.me?.full_name_ar ?? state.me?.full_name_en ?? '')
const linkFor = (n: AppNotification) => notificationLink(props.org, n)
const initial = computed(() => (ctxName.value || 'R').trim().charAt(0))

const groups = computed<NavGroup[]>(() => {
  const p = { org: props.org }
  const item = (name: string, label: string, icon: string, show = true, exact = false) => (show ? [{ to: { name, params: p }, label: t(label), icon, exact }] : [])
  return [
    { label: t('nav.g_main'), items: [...item('overview', 'nav.overview', 'home', true, true), ...item('notifications', 'nav.notifications', 'bell')] },
    { label: t('nav.g_operations'), items: [
      ...item('tasks', 'nav.tasks', 'tasks', can('tasks.view')),
      ...item('recurring', 'nav.recurring', 'repeat', can('tasks.view')),
      ...item('campaigns', 'nav.campaigns', 'flag', can('campaigns.manage') || can('tasks.view')),
      ...item('approvals', 'nav.approvals', 'check'),
      ...item('sops', 'nav.sops', 'book', can('tasks.view')),
      ...item('import', 'nav.import', 'upload', can('tasks.import_excel')),
    ] },
    { label: t('nav.g_finance'), items: [
      ...item('receivables', 'nav.receivables', 'wallet', can('receivables.view')),
      ...item('billing', 'nav.billing', 'receipt', can('invoices.view')),
      ...item('budgets', 'nav.budgets', 'pie', can('budgets.view')),
    ] },
    { label: t('nav.g_network'), items: [
      ...item('company', 'nav.company', 'briefcase'),
      ...item('branches', 'nav.branches', 'pin', can('branches.view')),
      ...item('retail', 'nav.retail', 'store'),
      ...item('catalog', 'nav.catalog', 'tag', can('tasks.view')),
      ...item('favorites', 'nav.favorites', 'star', can('favorites.manage')),
      ...item('members', 'nav.members', 'users', can('members.view')),
    ] },
    { label: t('nav.g_trust'), items: [
      ...item('messages', 'nav.messages', 'chat', can('messages.task')),
      ...item('disputes', 'nav.disputes', 'scale', can('disputes.manage')),
      ...item('courses', 'nav.courses', 'cap', can('tasks.view')),
      ...item('referral', 'nav.referral', 'gift', can('org.profile.update')),
    ] },
    { label: t('nav.g_insights'), items: [
      ...item('reports', 'nav.reports', 'chart', can('reports.view'), true),
      ...item('shelf', 'nav.shelf', 'image', can('reports.view')),
    ] },
  ]
})
</script>

<template>
  <AppShell :app-name="t('app.business')" :groups="groups">
    <template #context>
      <RouterLink class="rg-ctx" :to="{ name: 'contexts' }" :title="t('shell.switch_account')">
        <span class="rg-avatar rg-avatar-sq" aria-hidden="true">{{ initial }}</span>
        <span class="rg-ctx-name">{{ ctxName }}</span>
        <NavIcon name="swap" />
      </RouterLink>
    </template>
    <template #user>
      <NotificationBell :resolve="linkFor" :all-to="{ name: 'notifications', params: { org } }" />
      <ShellControls compact />
      <span v-if="userName" class="rg-user"><span class="rg-avatar" aria-hidden="true">{{ userName.trim().charAt(0) }}</span><span class="rg-user-name">{{ userName }}</span></span>
      <button class="rg-btn rg-btn-ghost" @click="signOut"><NavIcon name="logout" />{{ t('auth.logout') }}</button>
    </template>
    <RouterView />
  </AppShell>
</template>
