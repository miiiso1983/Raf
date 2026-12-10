<script setup lang="ts">
import { reactive } from 'vue'
import { useRouter } from 'vue-router'
import { post, loadMe, fieldError, useAction, useI18n } from '@rafgo/web-core'
import GovernorateSelect from './GovernorateSelect.vue'

const { t } = useI18n()
const router = useRouter()
const form = reactive({ type: 'fmcg_company', legal_name: '', trade_name: { ar: '', en: '' }, registration_number: '', governorate_code: '', address: '', billing_email: '' })
const action = useAction()

async function submit() {
  const body = { ...form, trade_name: { ar: form.trade_name.ar, en: form.trade_name.en || null } }
  for (const k of ['registration_number', 'governorate_code', 'address', 'billing_email'] as const) if (!body[k]) (body as Record<string, unknown>)[k] = null
  const org = await action.run(() => post<{ id: string }>('/organizations', body, { 'Idempotency-Key': crypto.randomUUID() }))
  if (org) {
    await loadMe()
    router.push({ name: 'overview', params: { org: org.id } })
  }
}
</script>

<template>
  <main id="rg-main" class="rg-main" style="margin-inline: auto; max-width: 640px">
    <RouterLink :to="{ name: 'contexts' }">←</RouterLink>
    <h1>{{ t('ctx.create_org') }}</h1>
    <form class="rg-card" @submit.prevent="submit">
      <div class="rg-field">
        <label for="type">{{ t('org.type') }}</label>
        <select id="type" v-model="form.type" class="rg-select">
          <option v-for="o in ['fmcg_company', 'retailer', 'retail_chain']" :key="o" :value="o">{{ t(`org.type.${o}`) }}</option>
        </select>
      </div>
      <div class="rg-field">
        <label for="legal">{{ t('org.legal_name') }}</label>
        <input id="legal" v-model="form.legal_name" class="rg-input" required maxlength="255" />
        <span class="rg-error">{{ fieldError(action.error.value, 'legal_name') }}</span>
      </div>
      <div class="rg-field">
        <label for="tn-ar">{{ t('org.trade_name_ar') }}</label>
        <input id="tn-ar" v-model="form.trade_name.ar" class="rg-input" required maxlength="255" />
      </div>
      <div class="rg-field">
        <label for="tn-en">{{ t('org.trade_name_en') }}</label>
        <input id="tn-en" v-model="form.trade_name.en" class="rg-input" dir="ltr" maxlength="255" />
      </div>
      <div class="rg-field">
        <label for="reg">{{ t('org.registration_number') }}</label>
        <input id="reg" v-model="form.registration_number" class="rg-input" dir="ltr" maxlength="60" />
      </div>
      <div class="rg-field">
        <label for="gov">{{ t('org.governorate') }}</label>
        <GovernorateSelect id="gov" v-model="form.governorate_code" />
      </div>
      <div class="rg-field">
        <label for="addr">{{ t('org.address') }}</label>
        <textarea id="addr" v-model="form.address" class="rg-textarea" maxlength="500" />
      </div>
      <div class="rg-field">
        <label for="email">{{ t('org.billing_email') }}</label>
        <input id="email" v-model="form.billing_email" class="rg-input" type="email" dir="ltr" />
        <span class="rg-error">{{ fieldError(action.error.value, 'billing_email') }}</span>
      </div>
      <p v-if="action.error.value && !Object.keys(action.error.value.errors).length" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <button class="rg-btn rg-btn-primary" :disabled="action.busy.value">{{ t('org.create') }}</button>
    </form>
  </main>
</template>
