<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { AppShell, NavIcon, NotificationBell, ShellControls, useI18n, useSession, type AppNotification, type NavGroup } from '@rafgo/web-core'

const { t } = useI18n()
const { state, logout } = useSession()
const router = useRouter()
async function signOut() {
  await logout()
  router.push({ name: 'login' })
}
/** Staff are told about new messages in disputes assigned to them; the bell opens the case. */
const linkFor = (n: AppNotification) => (typeof n.data?.dispute_id === 'string' ? { name: 'dispute', params: { id: n.data.dispute_id } } : null)
const userName = computed(() => state.me?.full_name_ar ?? state.me?.full_name_en ?? '')
const groups = computed<NavGroup[]>(() => [
  { label: t('nav.g_directory'), items: [
    { to: { name: 'companies' }, label: t('nav.companies'), icon: 'briefcase' },
    { to: { name: 'promoters' }, label: t('nav.promoters'), icon: 'users' },
  ] },
  { label: t('nav.g_platform'), items: [
    { to: { name: 'verification' }, label: t('nav.verification'), icon: 'shield' },
    { to: { name: 'retail' }, label: t('nav.retail'), icon: 'store' },
    { to: { name: 'finance' }, label: t('nav.finance'), icon: 'wallet' },
  ] },
  { label: t('nav.g_trust'), items: [
    { to: { name: 'disputes' }, label: t('nav.dispute_center'), icon: 'scale' },
    { to: { name: 'risk' }, label: t('nav.risk_center'), icon: 'alert' },
    { to: { name: 'academy' }, label: t('nav.academy'), icon: 'cap' },
    { to: { name: 'portfolio' }, label: t('nav.portfolio'), icon: 'image' },
  ] },
  { label: t('nav.g_growth'), items: [
    { to: { name: 'support' }, label: t('nav.support'), icon: 'headset' },
    { to: { name: 'growth' }, label: t('nav.growth'), icon: 'gift' },
    { to: { name: 'crm' }, label: t('nav.crm'), icon: 'briefcase' },
  ] },
  { label: t('nav.g_insights'), items: [{ to: { name: 'reports' }, label: t('rpt.title'), icon: 'chart' }] },
  { label: t('nav.g_governance'), items: [
    { to: { name: 'settings' }, label: t('nav.settings'), icon: 'cog' },
    { to: { name: 'audit' }, label: t('nav.audit'), icon: 'list' },
  ] },
])
</script>

<template>
  <AppShell :app-name="t('app.admin')" :groups="groups">
    <template #user>
      <NotificationBell :resolve="linkFor" />
      <ShellControls compact />
      <span v-if="userName" class="rg-user"><span class="rg-avatar" aria-hidden="true">{{ userName.trim().charAt(0) }}</span><span class="rg-user-name">{{ userName }}</span></span>
      <button class="rg-btn rg-btn-ghost" @click="signOut"><NavIcon name="logout" />{{ t('auth.logout') }}</button>
    </template>
    <RouterView />
  </AppShell>
</template>
