<script setup lang="ts">
import { reactive, ref } from 'vue'
import { ApiError, StatePanel, StatusChip, get, post, localized, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'
import GovernorateSelect from './GovernorateSelect.vue'

interface Retail { id: string; retail_code: string; name: Record<string, string>; store_type: string; location: { lat: number; lng: number }; verification_status: string; distance_m?: number }

defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const TYPES = ['hypermarket', 'supermarket', 'minimarket', 'pharmacy', 'wholesale', 'other']
const filters = reactive({ q: '', near: '' })
const list = useResource(() => {
  const qs = new URLSearchParams()
  if (filters.q) qs.set('q', filters.q)
  if (filters.near) qs.set('near', filters.near.replace(/\s/g, ''))
  return get<{ data: Retail[] }>(`/retail-locations?${qs}`)
})

const dialog = ref<HTMLDialogElement>()
const blank = () => ({ name: { ar: '', en: '' }, store_type: 'supermarket', lat: '', lng: '', governorate_code: '', address: '' })
const form = reactive(blank())
const duplicates = ref<Retail[]>([])
const action = useAction()

async function create(confirmNew = false) {
  const body = {
    name: { ar: form.name.ar, en: form.name.en || null }, store_type: form.store_type,
    location: { lat: Number(form.lat), lng: Number(form.lng) }, governorate_code: form.governorate_code,
    address: form.address || null, confirm_new: confirmNew,
  }
  const r = await action.run(() => post<Retail & { duplicates?: Retail[] }>('/retail-locations', body))
  if (r?.duplicates) {
    duplicates.value = r.duplicates
  } else if (r) {
    action.notice.value = t('retail.created', { code: r.retail_code })
    closeDialog()
    list.reload()
  } else if (action.error.value instanceof ApiError && action.error.value.code === 'retail.duplicate') {
    const existing = action.error.value.extra.existing as Retail | undefined
    action.error.value = new ApiError(409, 'retail.duplicate', t('retail.duplicate_exact', { code: existing?.retail_code ?? '' }))
  }
}
function closeDialog() {
  Object.assign(form, blank())
  duplicates.value = []
  dialog.value?.close()
}

const claimFor = ref<Retail | null>(null)
const claimNote = ref('')
const claim = useAction()
async function sendClaim() {
  if (!claimFor.value) return
  const r = await claim.run(() => post(`/retail-locations/${claimFor.value!.id}/claims`, { evidence_note: claimNote.value }), t('retail.claim_sent'))
  if (r) {
    claimFor.value = null
    claimNote.value = ''
  }
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.retail') }}</h1>
    <button v-if="can('retail.contribute')" class="rg-btn rg-btn-primary" @click="dialog?.showModal()">{{ t('retail.add') }}</button>
  </div>
  <form class="rg-row" style="margin-block-end: var(--rg-space-4)" role="search" @submit.prevent="list.reload">
    <input v-model="filters.q" class="rg-input" :placeholder="t('retail.search_placeholder')" :aria-label="t('common.search')" />
    <input v-model="filters.near" class="rg-input" dir="ltr" :placeholder="t('retail.near')" :aria-label="t('retail.near')" />
    <button class="rg-btn rg-btn-secondary">{{ t('common.search') }}</button>
  </form>
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
  <p v-if="claim.notice.value" class="rg-banner rg-banner-success" role="status">{{ claim.notice.value }}</p>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('retail.code') }}</th><th>{{ t('common.name') }}</th><th>{{ t('retail.type') }}</th><th>{{ t('common.status') }}</th><th>{{ t('common.actions') }}</th></tr></thead>
      <tbody>
        <tr v-for="r in list.data.value?.data" :key="r.id">
          <td :data-label="t('retail.code')" dir="ltr" class="rg-num">{{ r.retail_code }}</td>
          <td :data-label="t('common.name')">{{ localized(r.name, locale) }}</td>
          <td :data-label="t('retail.type')">{{ t(`retail.type.${r.store_type}`) }}</td>
          <td :data-label="t('common.status')"><StatusChip :status="r.verification_status" /></td>
          <td :data-label="t('common.actions')">
            <button v-if="can('org.profile.update')" class="rg-btn rg-btn-secondary" @click="claimFor = r">{{ t('retail.claim') }}</button>
          </td>
        </tr>
      </tbody>
    </table>
  </StatePanel>

  <dialog ref="dialog" class="rg-dialog" aria-labelledby="retail-title" @close="duplicates = []">
    <form v-if="!duplicates.length" @submit.prevent="create(false)">
      <h2 id="retail-title">{{ t('retail.add') }}</h2>
      <div class="rg-field"><label for="rn-ar">{{ t('branch.name_ar') }}</label><input id="rn-ar" v-model="form.name.ar" class="rg-input" required minlength="2" /></div>
      <div class="rg-field"><label for="rn-en">{{ t('branch.name_en') }}</label><input id="rn-en" v-model="form.name.en" class="rg-input" dir="ltr" /></div>
      <div class="rg-field">
        <label for="rt">{{ t('retail.type') }}</label>
        <select id="rt" v-model="form.store_type" class="rg-select"><option v-for="ty in TYPES" :key="ty" :value="ty">{{ t(`retail.type.${ty}`) }}</option></select>
      </div>
      <div class="rg-row">
        <div class="rg-field" style="flex: 1"><label for="rlat">{{ t('branch.lat') }}</label><input id="rlat" v-model="form.lat" class="rg-input rg-num" dir="ltr" inputmode="decimal" required /></div>
        <div class="rg-field" style="flex: 1"><label for="rlng">{{ t('branch.lng') }}</label><input id="rlng" v-model="form.lng" class="rg-input rg-num" dir="ltr" inputmode="decimal" required /></div>
      </div>
      <div class="rg-field"><label for="rgov">{{ t('org.governorate') }}</label><GovernorateSelect id="rgov" v-model="form.governorate_code" required /></div>
      <div class="rg-field"><label for="radr">{{ t('org.address') }}</label><textarea id="radr" v-model="form.address" class="rg-textarea" /></div>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <div class="rg-row">
        <button class="rg-btn rg-btn-primary" :disabled="action.busy.value">{{ t('common.save') }}</button>
        <button class="rg-btn rg-btn-secondary" type="button" @click="closeDialog">{{ t('common.cancel') }}</button>
      </div>
    </form>
    <div v-else>
      <h2 id="retail-title">{{ t('retail.duplicates_title') }}</h2>
      <p class="rg-muted">{{ t('retail.duplicates_hint') }}</p>
      <ul class="rg-list">
        <li v-for="d in duplicates" :key="d.id" class="rg-list-item">
          <span>{{ localized(d.name, locale) }} <span class="rg-muted rg-num" dir="ltr">{{ d.retail_code }}</span></span>
          <span class="rg-num">{{ t('retail.distance') }}: {{ d.distance_m }} m</span>
        </li>
      </ul>
      <div class="rg-row" style="margin-block-start: var(--rg-space-4)">
        <button class="rg-btn rg-btn-primary" :disabled="action.busy.value" @click="create(true)">{{ t('retail.add_anyway') }}</button>
        <button class="rg-btn rg-btn-secondary" type="button" @click="closeDialog">{{ t('common.cancel') }}</button>
      </div>
    </div>
  </dialog>

  <dialog :open="!!claimFor" class="rg-dialog" aria-labelledby="claim-title" style="position: fixed; inset-block-start: 20vh">
    <form @submit.prevent="sendClaim">
      <h2 id="claim-title">{{ t('retail.claim') }}: {{ claimFor ? localized(claimFor.name, locale) : '' }}</h2>
      <div class="rg-field"><label for="cn">{{ t('retail.claim_note') }}</label><textarea id="cn" v-model="claimNote" class="rg-textarea" required maxlength="2000" /></div>
      <p v-if="claim.error.value" class="rg-error" role="alert">{{ claim.error.value.message }}</p>
      <div class="rg-row">
        <button class="rg-btn rg-btn-primary" :disabled="claim.busy.value">{{ t('common.confirm') }}</button>
        <button class="rg-btn rg-btn-secondary" type="button" @click="claimFor = null">{{ t('common.cancel') }}</button>
      </div>
    </form>
  </dialog>
</template>
