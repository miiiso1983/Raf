<script setup lang="ts">
import { useRouter } from 'vue-router'
import { AuthLayout, OtpLogin, loadMe, useI18n } from '@rafgo/web-core'

const { t } = useI18n()
const router = useRouter()
async function done() {
  await loadMe()
  router.push({ name: 'contexts' })
}
</script>

<template>
  <AuthLayout :eyebrow="t('app.business')" :title="t('auth.welcome')" :subtitle="t('auth.welcome_hint')" :tagline="t('auth.brand_tagline')" :points="[t('auth.brand_p1'), t('auth.brand_p2'), t('auth.brand_p3')]">
    <OtpLogin @authenticated="done" />
  </AuthLayout>
</template>
