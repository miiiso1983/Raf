<script setup lang="ts">
import { useRouter } from 'vue-router'
import { OtpLogin, ShellControls, loadMe, t } from '@rafgo/web-core'

const router = useRouter()
async function done() {
  await loadMe()
  router.push({ name: 'contexts' })
}
</script>

<template>
  <main id="rg-main" class="rg-auth">
    <div class="rg-card">
      <div class="rg-brand"><span dir="ltr">Raf<b>Go</b></span></div>
      <h1>{{ t('app.business') }}</h1>
      <OtpLogin @authenticated="done" />
      <hr />
      <ShellControls />
    </div>
  </main>
</template>
