<script setup lang="ts">
import { reactive, ref } from 'vue'
import { StatePanel, get, post, localized, fieldError, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'
import GovernorateSelect from './GovernorateSelect.vue'

interface Branch { id: string; name: Record<string, string>; location: { lat: number; lng: number }; address: string | null; governorate_code: string; status: string }

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const list = useResource(() => get<{ data: Branch[] }>(`/organizations/${props.org}/branches`))
const dialog = ref<HTMLDialogElement>()
const blank = () => ({ name: { ar: '', en: '' }, lat: '', lng: '', address: '', governorate_code: '' })
const form = reactive(blank())
const action = useAction()

/** Accepts "33.31, 44.36" pasted from a maps app into the latitude field. */
function splitPaste() {
  const m = form.lat.match(/^\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*$/)
  if (m) Object.assign(form, { lat: m[1], lng: m[2] })
}
async function create() {
  const r = await action.run(
    () => post(`/organizations/${props.org}/branches`, {
      name: { ar: form.name.ar, en: form.name.en || null }, location: { lat: Number(form.lat), lng: Number(form.lng) },
      address: form.address || null, governorate_code: form.governorate_code,
    }, { 'Idempotency-Key': crypto.randomUUID() }),
    t('branch.created'),
  )
  if (r) {
    Object.assign(form, blank())
    dialog.value?.close()
    list.reload()
  }
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.branches') }}</h1>
    <button v-if="can('branches.manage')" class="rg-btn rg-btn-primary" @click="dialog?.showModal()">{{ t('branch.add') }}</button>
  </div>
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('common.name') }}</th><th>{{ t('org.governorate') }}</th><th>{{ t('org.address') }}</th><th>{{ t('common.status') }}</th></tr></thead>
      <tbody>
        <tr v-for="b in list.data.value?.data" :key="b.id">
          <td :data-label="t('common.name')">{{ localized(b.name, locale) }}</td>
          <td :data-label="t('org.governorate')">{{ b.governorate_code }}</td>
          <td :data-label="t('org.address')">{{ b.address ?? '—' }}</td>
          <td :data-label="t('common.status')">{{ b.status }}</td>
        </tr>
      </tbody>
    </table>
  </StatePanel>

  <dialog ref="dialog" class="rg-dialog" aria-labelledby="branch-title">
    <form @submit.prevent="create">
      <h2 id="branch-title">{{ t('branch.add') }}</h2>
      <div class="rg-field"><label for="bn-ar">{{ t('branch.name_ar') }}</label><input id="bn-ar" v-model="form.name.ar" class="rg-input" required /></div>
      <div class="rg-field"><label for="bn-en">{{ t('branch.name_en') }}</label><input id="bn-en" v-model="form.name.en" class="rg-input" dir="ltr" /></div>
      <div class="rg-row">
        <div class="rg-field" style="flex: 1"><label for="lat">{{ t('branch.lat') }}</label><input id="lat" v-model="form.lat" class="rg-input rg-num" dir="ltr" inputmode="decimal" required @blur="splitPaste" /></div>
        <div class="rg-field" style="flex: 1"><label for="lng">{{ t('branch.lng') }}</label><input id="lng" v-model="form.lng" class="rg-input rg-num" dir="ltr" inputmode="decimal" required /></div>
      </div>
      <p class="rg-muted">{{ t('branch.coords_hint') }}</p>
      <span class="rg-error">{{ fieldError(action.error.value, 'location.lat') ?? fieldError(action.error.value, 'location.lng') }}</span>
      <div class="rg-field"><label for="bgov">{{ t('org.governorate') }}</label><GovernorateSelect id="bgov" v-model="form.governorate_code" required /></div>
      <div class="rg-field"><label for="badr">{{ t('org.address') }}</label><textarea id="badr" v-model="form.address" class="rg-textarea" /></div>
      <p v-if="action.error.value && !Object.keys(action.error.value.errors).length" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <div class="rg-row">
        <button class="rg-btn rg-btn-primary" :disabled="action.busy.value">{{ t('common.save') }}</button>
        <button class="rg-btn rg-btn-secondary" type="button" @click="dialog?.close()">{{ t('common.cancel') }}</button>
      </div>
    </form>
  </dialog>
</template>
