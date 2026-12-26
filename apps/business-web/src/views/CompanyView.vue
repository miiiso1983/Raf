<script setup lang="ts">
import { reactive, watch } from 'vue'
import { StatePanel, StatusChip, get, patch, post, put, loadMe, fieldError, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'

interface Org { id: string; type: string; legal_name: string; trade_name: Record<string, string>; registration_number: string | null; address: string | null; billing_email: string | null; verification_status: string; show_in_worker_passport: boolean; rating: { average: number | null; count: number } }

const props = defineProps<{ org: string }>()
const { t } = useI18n()
const { can } = useSession()
const res = useResource(() => get<Org>(`/organizations/${props.org}`))
const form = reactive({ legal_name: '', registration_number: '', address: '', billing_email: '' })
watch(res.data, (o) => o && Object.assign(form, { legal_name: o.legal_name, registration_number: o.registration_number ?? '', address: o.address ?? '', billing_email: o.billing_email ?? '' }))
const save = useAction()
const verify = useAction()

async function submitProfile() {
  const r = await save.run(() => patch<Org>(`/organizations/${props.org}`, { ...form, billing_email: form.billing_email || null }), t('org.saved'))
  if (r) res.data.value = r
}
const ratings = useResource(() => get<{ average: number | null; count: number; criteria: Record<string, number | null> }>(`/organizations/${props.org}/ratings/summary`))
const vis = useAction()
async function setVisibility(v: boolean) {
  if (await vis.run(() => put(`/organizations/${props.org}/passport-visibility`, { show_in_worker_passport: v }))) res.reload()
}
async function submitVerification() {
  const r = await verify.run(() => post(`/organizations/${props.org}/verification/submit`), t('org.verification_sent'))
  if (r) {
    await res.reload()
    await loadMe()
  }
}
</script>

<template>
  <StatePanel :loading="res.loading.value && !res.data.value" :error="res.error.value" @retry="res.reload">
    <template v-if="res.data.value">
      <div class="rg-toolbar">
        <h1>{{ t('org.profile') }}</h1>
        <StatusChip :status="res.data.value.verification_status" />
      </div>
      <div class="rg-grid">
        <form class="rg-card" @submit.prevent="submitProfile">
          <fieldset :disabled="!can('org.profile.update')" style="border: 0; padding: 0; margin: 0">
            <div class="rg-field"><label for="ln">{{ t('org.legal_name') }}</label><input id="ln" v-model="form.legal_name" class="rg-input" required /></div>
            <div class="rg-field">
              <label for="rn">{{ t('org.registration_number') }}</label><input id="rn" v-model="form.registration_number" class="rg-input" dir="ltr" />
              <span class="rg-error">{{ fieldError(save.error.value, 'registration_number') }}</span>
            </div>
            <div class="rg-field"><label for="ad">{{ t('org.address') }}</label><textarea id="ad" v-model="form.address" class="rg-textarea" /></div>
            <div class="rg-field">
              <label for="be">{{ t('org.billing_email') }}</label><input id="be" v-model="form.billing_email" class="rg-input" type="email" dir="ltr" />
              <span class="rg-error">{{ fieldError(save.error.value, 'billing_email') }}</span>
            </div>
            <p v-if="save.notice.value" class="rg-banner rg-banner-success" role="status">{{ save.notice.value }}</p>
            <button class="rg-btn rg-btn-primary" :disabled="save.busy.value">{{ t('common.save') }}</button>
          </fieldset>
        </form>
        <section class="rg-card">
          <h2>{{ t('org.verification') }}</h2>
          <p class="rg-muted">{{ t('org.verification_hint') }}</p>
          <p v-if="verify.error.value" class="rg-error" role="alert">{{ verify.error.value.message }}</p>
          <p v-if="verify.notice.value" class="rg-banner rg-banner-success" role="status">{{ verify.notice.value }}</p>
          <button
            v-if="can('org.verification.submit') && !['verification_pending', 'under_review', 'verified', 'suspended'].includes(res.data.value.verification_status)"
            class="rg-btn rg-btn-primary" :disabled="verify.busy.value" @click="submitVerification"
          >{{ t('org.submit_verification') }}</button>
        </section>
        <section class="rg-card">
          <h2>{{ t('rating.summary') }}</h2>
          <template v-if="ratings.data.value">
            <p class="rg-kpi rg-num">{{ ratings.data.value.average ?? '—' }} <span class="rg-muted" style="font-size: 14px; font-weight: 400">/ 5 · {{ t('rating.count', { n: ratings.data.value.count }) }}</span></p>
            <dl class="rg-dl"><template v-for="(v, k) in ratings.data.value.criteria" :key="k"><dt>{{ t(`rating.c.${k}`) }}</dt><dd class="rg-num">{{ v ?? '—' }}</dd></template></dl>
          </template>
          <hr />
          <label class="rg-row" style="flex-wrap: nowrap; align-items: flex-start">
            <input type="checkbox" :checked="res.data.value.show_in_worker_passport" :disabled="!can('org.profile.update') || vis.busy.value" data-testid="passport-visibility" @change="setVisibility(($event.target as HTMLInputElement).checked)" />
            <span><strong>{{ t('passport.visibility') }}</strong><br /><span class="rg-muted">{{ t('passport.visibility_hint') }}</span></span>
          </label>
        </section>
      </div>
    </template>
  </StatePanel>
</template>
