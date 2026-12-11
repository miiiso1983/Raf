<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { AuthLayout, OtpLogin, PasswordAuth, loadMe, useI18n } from '@rafgo/web-core'

const { t } = useI18n()
const router = useRouter()
const usePhone = ref(false)
async function done() {
  const me = await loadMe()
  // ADR-065: one sign-in page for both portals. Platform staff continue to the admin panel (two-step code there).
  if (me.is_platform_staff && import.meta.env.BASE_URL === '/app/') {
    window.location.assign('/admin/login')
    return
  }
  router.push({ name: 'contexts' })
}
</script>

<template>
  <AuthLayout :eyebrow="t('app.business')" :title="t('auth.welcome')" :subtitle="t('auth.welcome_hint')" :tagline="t('auth.brand_tagline')" :points="[t('auth.brand_p1'), t('auth.brand_p2'), t('auth.brand_p3')]">
    <div v-if="usePhone" class="rg-stack">
      <OtpLogin @authenticated="done" />
      <button type="button" class="rg-btn rg-btn-secondary" @click="usePhone = false">{{ t('auth.pw_use_password') }}</button>
    </div>
    <PasswordAuth v-else account-type="company" @authenticated="done" @phone="usePhone = true" />
  </AuthLayout>
</template>
