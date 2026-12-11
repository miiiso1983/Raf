<script setup lang="ts">
import { useRouter } from 'vue-router'
import { ShellControls, useI18n, useSession } from '@rafgo/web-core'

const { t } = useI18n()
const { state, logout } = useSession()
const router = useRouter()
async function signOut() {
  await logout()
  router.push({ name: 'login' })
}
</script>

<template>
  <div class="rg-shell">
    <nav class="rg-sidebar" :aria-label="t('app.admin')">
      <div class="rg-brand"><span dir="ltr">Raf<b>Go</b></span></div>
      <RouterLink :to="{ name: 'verification' }">{{ t('nav.verification') }}</RouterLink>
      <RouterLink :to="{ name: 'retail' }">{{ t('nav.retail') }}</RouterLink>
      <RouterLink :to="{ name: 'finance' }">{{ t('nav.finance') }}</RouterLink>
      <RouterLink :to="{ name: 'reports' }">{{ t('rpt.title') }}</RouterLink>
      <RouterLink :to="{ name: 'settings' }">{{ t('nav.settings') }}</RouterLink>
      <RouterLink :to="{ name: 'audit' }">{{ t('nav.audit') }}</RouterLink>
    </nav>
    <div>
      <header class="rg-topbar">
        <span>{{ state.me?.full_name_ar ?? state.me?.full_name_en ?? '' }}</span>
        <div class="rg-row"><ShellControls /><button class="rg-btn rg-btn-secondary" @click="signOut">{{ t('auth.logout') }}</button></div>
      </header>
      <main id="rg-main" class="rg-main"><RouterView /></main>
    </div>
  </div>
</template>
