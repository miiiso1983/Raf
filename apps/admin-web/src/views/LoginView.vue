<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { AuthLayout, OtpLogin, PasswordAuth, clearSession, loadMe, post, setToken, useAction, useI18n } from '@rafgo/web-core'

const { t } = useI18n()
const router = useRouter()
const step = ref<'otp' | 'not_staff' | 'setup' | 'mfa'>('otp')
const usePhone = ref(false)
const setup = ref<{ secret: string; otpauth_uri: string } | null>(null)
const code = ref('')
const action = useAction()

async function afterOtp() {
  const me = await loadMe()
  if (!me.is_platform_staff) {
    clearSession()
    step.value = 'not_staff'
  } else if (!me.mfa_enabled) {
    setup.value = (await action.run(() => post<{ secret: string; otpauth_uri: string }>('/auth/mfa/setup'))) ?? null
    step.value = 'setup'
  } else step.value = 'mfa'
}
async function confirmSetup() {
  if (await action.run(() => post('/auth/mfa/confirm', { code: code.value }))) {
    code.value = ''
    step.value = 'mfa'
  }
}
async function verify() {
  const r = await action.run(() => post<{ token: string }>('/auth/mfa/verify', { code: code.value }))
  if (r) {
    setToken(r.token)
    sessionStorage.setItem('rg.admin', '1')
    await loadMe()
    router.push({ name: 'verification' })
  }
}
</script>

<template>
  <AuthLayout :eyebrow="t('app.admin')" :title="t('auth.welcome')" :subtitle="t('auth.admin_hint')" :tagline="t('auth.admin_tagline')" :points="[t('auth.admin_p1'), t('auth.admin_p2'), t('auth.admin_p3')]">
      <template v-if="step === 'otp'">
        <div v-if="usePhone" class="rg-stack">
          <OtpLogin @authenticated="afterOtp" />
          <button type="button" class="rg-btn rg-btn-secondary" @click="usePhone = false">{{ t('auth.pw_use_password') }}</button>
        </div>
        <PasswordAuth v-else :allow-register="false" @authenticated="afterOtp" @phone="usePhone = true" />
      </template>
      <div v-else-if="step === 'not_staff'" class="rg-stack">
        <p class="rg-banner rg-banner-danger" role="alert">{{ t('admin.not_staff') }}</p>
        <button class="rg-btn rg-btn-secondary" @click="step = 'otp'">{{ t('auth.pw_back') }}</button>
      </div>
      <form v-else-if="step === 'setup'" @submit.prevent="confirmSetup">
        <h2>{{ t('admin.mfa_enable') }}</h2>
        <p class="rg-muted">{{ t('admin.mfa_required') }} {{ t('auth.mfa_setup') }}</p>
        <p v-if="setup" dir="ltr" class="rg-card rg-num rg-secret">{{ setup.secret }}</p>
        <div class="rg-field">
          <label for="mfa-c">{{ t('auth.mfa_code') }}</label>
          <input id="mfa-c" v-model="code" class="rg-input rg-num" dir="ltr" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required />
        </div>
        <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
        <button class="rg-btn rg-btn-primary" :disabled="action.busy.value || code.length !== 6">{{ t('common.confirm') }}</button>
      </form>
      <form v-else @submit.prevent="verify">
        <h2>{{ t('auth.mfa_title') }}</h2>
        <div class="rg-field">
          <label for="mfa-v">{{ t('auth.mfa_code') }}</label>
          <input id="mfa-v" v-model="code" class="rg-input rg-num" dir="ltr" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required />
        </div>
        <p class="rg-muted">{{ t('admin.session_expires') }}</p>
        <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
        <button class="rg-btn rg-btn-primary" :disabled="action.busy.value || code.length !== 6">{{ t('auth.verify') }}</button>
      </form>
  </AuthLayout>
</template>
