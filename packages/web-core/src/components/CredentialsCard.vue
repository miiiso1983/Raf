<script setup lang="ts">
// Lets an account that signed in by phone set a username, e-mail and password (ADR-060).
import { ref } from 'vue'
import { post, ApiError } from '../api'
import { t } from '../i18n'
import { loadMe, useSession } from '../session'

const { state } = useSession()
const step = ref<'form' | 'code' | 'done'>('form')
const busy = ref(false)
const error = ref('')
const f = ref({ username: state.me?.username ?? '', email: state.me?.email ?? '', password: '', password_confirmation: '', code: '' })

async function run(fn: () => Promise<void>) {
  error.value = ''
  busy.value = true
  try {
    await fn()
  } catch (e) {
    const err = e as ApiError
    error.value = Object.values(err.errors ?? {})[0]?.[0] ?? err.message
  } finally {
    busy.value = false
  }
}
const save = () => run(async () => {
  const { username, email, password, password_confirmation } = f.value
  const r = await post<{ status: string }>('/me/credentials', { username, email, password, password_confirmation })
  if (r.status === 'code_sent') step.value = 'code'
  else { await loadMe(); step.value = 'done' }
})
const confirm = () => run(async () => {
  await post('/me/credentials/verify', { code: f.value.code })
  await loadMe()
  step.value = 'done'
})
</script>

<template>
  <section class="rg-card rg-stack" data-testid="credentials-card">
    <h2>{{ t('auth.cred_title') }}</h2>
    <p v-if="step === 'done'" class="rg-banner" role="status">{{ t('auth.cred_done', { username: state.me?.username ?? f.username }) }}</p>
    <template v-else>
      <p class="rg-muted">{{ t('auth.cred_hint') }}</p>
      <form v-if="step === 'form'" class="rg-stack" @submit.prevent="save">
        <div class="rg-field">
          <label for="cr-user">{{ t('auth.pw_username') }}</label>
          <input id="cr-user" v-model.trim="f.username" class="rg-input" dir="ltr" autocomplete="username" autocapitalize="none" pattern="[A-Za-z0-9_.]{3,30}" required />
        </div>
        <div class="rg-field">
          <label for="cr-email">{{ t('auth.pw_email') }}</label>
          <input id="cr-email" v-model.trim="f.email" class="rg-input" dir="ltr" type="email" autocomplete="email" required />
        </div>
        <div class="rg-field">
          <label for="cr-pass">{{ t('auth.pw_password') }}</label>
          <input id="cr-pass" v-model="f.password" class="rg-input" dir="ltr" type="password" autocomplete="new-password" minlength="8" required />
          <small class="rg-muted">{{ t('auth.pw_password_hint') }}</small>
        </div>
        <div class="rg-field">
          <label for="cr-pass2">{{ t('auth.pw_password_confirm') }}</label>
          <input id="cr-pass2" v-model="f.password_confirmation" class="rg-input" dir="ltr" type="password" autocomplete="new-password" minlength="8" required />
        </div>
        <p v-if="error" class="rg-error" role="alert">{{ error }}</p>
        <button class="rg-btn rg-btn-primary" style="align-self: start" :disabled="busy">{{ t('common.save') }}</button>
      </form>
      <form v-else class="rg-stack" @submit.prevent="confirm">
        <p>{{ t('auth.pw_code_sent', { email: f.email }) }}</p>
        <div class="rg-field">
          <label for="cr-code">{{ t('auth.pw_email_code') }}</label>
          <input id="cr-code" v-model.trim="f.code" class="rg-input rg-num" dir="ltr" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required />
        </div>
        <p v-if="error" class="rg-error" role="alert">{{ error }}</p>
        <button class="rg-btn rg-btn-primary" style="align-self: start" :disabled="busy || f.code.length !== 6">{{ t('common.confirm') }}</button>
      </form>
    </template>
  </section>
</template>
