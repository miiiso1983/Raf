<script setup lang="ts">
import { ref } from 'vue'
import { post, ApiError } from '../api'
import { t } from '../i18n'
import { deviceUid, setToken } from '../session'

const emit = defineEmits<{ authenticated: [] }>()
const phone = ref('')
const code = ref('')
const step = ref<'phone' | 'code'>('phone')
const busy = ref(false)
const error = ref('')

async function send() {
  error.value = ''
  busy.value = true
  try {
    await post('/auth/otp/request', { phone: phone.value, purpose: 'login', device_uid: deviceUid() })
    step.value = 'code'
  } catch (e) {
    error.value = (e as ApiError).message
  } finally {
    busy.value = false
  }
}

async function verify() {
  error.value = ''
  busy.value = true
  try {
    const res = await post<{ token: string }>('/auth/otp/verify', {
      phone: phone.value, code: code.value, device: { device_uid: deviceUid(), platform: 'web' },
    })
    setToken(res.token)
    emit('authenticated')
  } catch (e) {
    error.value = (e as ApiError).message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <form v-if="step === 'phone'" @submit.prevent="send">
    <div class="rg-field">
      <label for="rg-phone">{{ t('auth.phone') }}</label>
      <input id="rg-phone" v-model="phone" class="rg-input" dir="ltr" inputmode="tel" autocomplete="tel" :placeholder="t('auth.phone_hint')" required />
    </div>
    <p v-if="error" class="rg-error" role="alert">{{ error }}</p>
    <button class="rg-btn rg-btn-primary" :disabled="busy || phone.length < 10">{{ t('auth.send_code') }}</button>
  </form>
  <form v-else @submit.prevent="verify">
    <p class="rg-muted">{{ t('auth.code_sent', { phone }) }}</p>
    <div class="rg-field">
      <label for="rg-code">{{ t('auth.code') }}</label>
      <input id="rg-code" v-model="code" class="rg-input rg-num" dir="ltr" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required />
    </div>
    <p v-if="error" class="rg-error" role="alert">{{ error }}</p>
    <div class="rg-row">
      <button class="rg-btn rg-btn-primary" :disabled="busy || code.length !== 6">{{ t('auth.verify') }}</button>
      <button class="rg-btn rg-btn-secondary" type="button" @click="step = 'phone'; code = ''">{{ t('auth.change_phone') }}</button>
    </div>
  </form>
</template>
