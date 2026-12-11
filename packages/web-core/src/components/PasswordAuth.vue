<script setup lang="ts">
// One sign-in panel (ADR-060): username or e-mail + password. First-time sign-up confirms the e-mail with a code.
import { computed, ref } from 'vue'
import { post, ApiError } from '../api'
import { t } from '../i18n'
import { deviceUid, setToken } from '../session'

const props = withDefaults(defineProps<{ allowRegister?: boolean; allowPhone?: boolean; accountType?: 'company' | 'promoter' }>(), { allowRegister: true, allowPhone: true, accountType: undefined })
const emit = defineEmits<{ authenticated: []; phone: [] }>()

type Mode = 'login' | 'register' | 'verify' | 'forgot' | 'reset'
const mode = ref<Mode>('login')
const busy = ref(false)
const error = ref('')
const notice = ref('')
const f = ref({ login: '', password: '', password_confirmation: '', full_name: '', username: '', email: '', phone: '', code: '' })
const device = () => ({ device_uid: deviceUid(), platform: 'web' })
const titles: Record<Mode, string> = {
  login: 'auth.pw_login_title', register: 'auth.pw_register_title', verify: 'auth.pw_verify_title', forgot: 'auth.pw_forgot_title', reset: 'auth.pw_reset_title',
}
const title = computed(() => t(titles[mode.value]))

function go(m: Mode) {
  error.value = ''
  notice.value = ''
  f.value.code = ''
  if (m === 'login' || m === 'register') f.value.password_confirmation = ''
  mode.value = m
}

async function run(fn: () => Promise<void>) {
  error.value = ''
  busy.value = true
  try {
    await fn()
  } catch (e) {
    const err = e as ApiError
    if (err.code === 'auth.email_unverified') {
      f.value.email = String(err.extra?.email ?? f.value.email)
      go('verify')
      notice.value = t('auth.pw_unverified', { email: f.value.email })
      return
    }
    const first = Object.values(err.errors ?? {})[0]?.[0]
    error.value = first ?? err.message
  } finally {
    busy.value = false
  }
}

const login = () => run(async () => {
  const r = await post<{ token: string }>('/auth/login', { login: f.value.login, password: f.value.password, device: device() })
  setToken(r.token)
  emit('authenticated')
})
const register = () => run(async () => {
  const { full_name, username, email, phone, password, password_confirmation } = f.value
  const r = await post<{ email: string }>('/auth/register', { full_name, username, email, phone, password, password_confirmation, account_type: props.accountType })
  f.value.email = r.email
  go('verify')
  notice.value = t('auth.pw_code_sent', { email: r.email })
})
const verify = () => run(async () => {
  const r = await post<{ token: string }>('/auth/register/verify', { email: f.value.email, code: f.value.code, device: device() })
  setToken(r.token)
  emit('authenticated')
})
const resend = () => run(async () => {
  await post('/auth/register/resend', { email: f.value.email })
  notice.value = t('auth.pw_code_sent', { email: f.value.email })
})
const forgot = () => run(async () => {
  await post('/auth/password/forgot', { email: f.value.email })
  go('reset')
  notice.value = t('auth.pw_reset_sent', { email: f.value.email })
})
const reset = () => run(async () => {
  const { email, code, password, password_confirmation } = f.value
  await post('/auth/password/reset', { email, code, password, password_confirmation })
  f.value.login = email
  f.value.password = ''
  go('login')
  notice.value = t('auth.pw_changed')
})
</script>

<template>
  <div class="rg-stack rg-pw">
    <h2 class="rg-pw-title">{{ title }}</h2>
    <p v-if="notice" class="rg-banner" role="status">{{ notice }}</p>

    <form v-if="mode === 'login'" @submit.prevent="login">
      <div class="rg-field">
        <label for="pw-login">{{ t('auth.pw_login') }}</label>
        <input id="pw-login" v-model.trim="f.login" class="rg-input" dir="ltr" autocomplete="username" autocapitalize="none" required />
      </div>
      <div class="rg-field">
        <label for="pw-pass">{{ t('auth.pw_password') }}</label>
        <input id="pw-pass" v-model="f.password" class="rg-input" dir="ltr" type="password" autocomplete="current-password" required />
      </div>
      <p v-if="error" class="rg-error" role="alert">{{ error }}</p>
      <button class="rg-btn rg-btn-primary" :disabled="busy || !f.login || !f.password">{{ t('auth.pw_sign_in') }}</button>
      <div class="rg-row rg-pw-links">
        <button type="button" class="rg-link" @click="go('forgot')">{{ t('auth.pw_forgot') }}</button>
        <button v-if="props.allowRegister" type="button" class="rg-link" @click="go('register')">{{ t('auth.pw_new_account') }}</button>
      </div>
    </form>

    <form v-else-if="mode === 'register'" @submit.prevent="register">
      <div class="rg-field">
        <label for="pw-name">{{ t('auth.pw_full_name') }}</label>
        <input id="pw-name" v-model="f.full_name" class="rg-input" autocomplete="name" required minlength="2" />
      </div>
      <div class="rg-field">
        <label for="pw-user">{{ t('auth.pw_username') }}</label>
        <input id="pw-user" v-model.trim="f.username" class="rg-input" dir="ltr" autocomplete="username" autocapitalize="none" pattern="[A-Za-z0-9_.]{3,30}" required />
        <small class="rg-muted">{{ t('auth.pw_username_hint') }}</small>
      </div>
      <div class="rg-field">
        <label for="pw-email">{{ t('auth.pw_email') }}</label>
        <input id="pw-email" v-model.trim="f.email" class="rg-input" dir="ltr" type="email" autocomplete="email" required />
      </div>
      <div class="rg-field">
        <label for="pw-phone">{{ t('auth.phone') }}</label>
        <input id="pw-phone" v-model.trim="f.phone" class="rg-input" dir="ltr" inputmode="tel" autocomplete="tel" :placeholder="t('auth.phone_hint')" required />
      </div>
      <div class="rg-field">
        <label for="pw-new">{{ t('auth.pw_password') }}</label>
        <input id="pw-new" v-model="f.password" class="rg-input" dir="ltr" type="password" autocomplete="new-password" minlength="8" required />
        <small class="rg-muted">{{ t('auth.pw_password_hint') }}</small>
      </div>
      <div class="rg-field">
        <label for="pw-new2">{{ t('auth.pw_password_confirm') }}</label>
        <input id="pw-new2" v-model="f.password_confirmation" class="rg-input" dir="ltr" type="password" autocomplete="new-password" minlength="8" required />
      </div>
      <p v-if="error" class="rg-error" role="alert">{{ error }}</p>
      <button class="rg-btn rg-btn-primary" :disabled="busy">{{ t('auth.pw_create') }}</button>
      <button type="button" class="rg-link" @click="go('login')">{{ t('auth.pw_have_account') }}</button>
    </form>

    <form v-else-if="mode === 'verify'" @submit.prevent="verify">
      <div class="rg-field">
        <label for="pw-code">{{ t('auth.pw_email_code') }}</label>
        <input id="pw-code" v-model.trim="f.code" class="rg-input rg-num" dir="ltr" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required />
      </div>
      <p v-if="error" class="rg-error" role="alert">{{ error }}</p>
      <button class="rg-btn rg-btn-primary" :disabled="busy || f.code.length !== 6">{{ t('auth.verify') }}</button>
      <div class="rg-row rg-pw-links">
        <button type="button" class="rg-link" :disabled="busy" @click="resend">{{ t('auth.pw_resend') }}</button>
        <button type="button" class="rg-link" @click="go('login')">{{ t('auth.pw_back') }}</button>
      </div>
    </form>

    <form v-else-if="mode === 'forgot'" @submit.prevent="forgot">
      <div class="rg-field">
        <label for="pw-femail">{{ t('auth.pw_email') }}</label>
        <input id="pw-femail" v-model.trim="f.email" class="rg-input" dir="ltr" type="email" autocomplete="email" required />
      </div>
      <p v-if="error" class="rg-error" role="alert">{{ error }}</p>
      <button class="rg-btn rg-btn-primary" :disabled="busy">{{ t('auth.send_code') }}</button>
      <button type="button" class="rg-link" @click="go('login')">{{ t('auth.pw_back') }}</button>
    </form>

    <form v-else @submit.prevent="reset">
      <div class="rg-field">
        <label for="pw-rcode">{{ t('auth.pw_email_code') }}</label>
        <input id="pw-rcode" v-model.trim="f.code" class="rg-input rg-num" dir="ltr" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required />
      </div>
      <div class="rg-field">
        <label for="pw-rnew">{{ t('auth.pw_new_password') }}</label>
        <input id="pw-rnew" v-model="f.password" class="rg-input" dir="ltr" type="password" autocomplete="new-password" minlength="8" required />
        <small class="rg-muted">{{ t('auth.pw_password_hint') }}</small>
      </div>
      <div class="rg-field">
        <label for="pw-rnew2">{{ t('auth.pw_password_confirm') }}</label>
        <input id="pw-rnew2" v-model="f.password_confirmation" class="rg-input" dir="ltr" type="password" autocomplete="new-password" minlength="8" required />
      </div>
      <p v-if="error" class="rg-error" role="alert">{{ error }}</p>
      <button class="rg-btn rg-btn-primary" :disabled="busy || f.code.length !== 6">{{ t('auth.pw_save_password') }}</button>
      <button type="button" class="rg-link" @click="go('login')">{{ t('auth.pw_back') }}</button>
    </form>

    <button v-if="props.allowPhone && (mode === 'login')" type="button" class="rg-link rg-pw-phone" @click="emit('phone')">{{ t('auth.pw_use_phone') }}</button>
  </div>
</template>

<style scoped>
.rg-pw-title { margin: 0; font-size: 1.15rem; }
.rg-pw form { display: flex; flex-direction: column; gap: 0.75rem; }
.rg-pw-links { justify-content: space-between; flex-wrap: wrap; }
.rg-link { background: none; border: 0; padding: 0.25rem 0; color: var(--rg-accent-text); cursor: pointer; font: inherit; text-decoration: underline; text-underline-offset: 3px; align-self: flex-start; }
.rg-link:disabled { opacity: 0.6; cursor: default; }
.rg-pw-phone { font-size: 0.9rem; opacity: 0.85; }
</style>
