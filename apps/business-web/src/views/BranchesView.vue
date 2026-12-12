<script setup lang="ts">
import { reactive, ref } from 'vue'
import { StatePanel, WEEK, get, groupHours, patch, post, localized, fieldError, useAction, useI18n, useResource, useSession, type OpenDay } from '@rafgo/web-core'
import GovernorateSelect from './GovernorateSelect.vue'

interface Branch { id: string; name: Record<string, string>; location: { lat: number; lng: number }; address: string | null; governorate_code: string; status: string; working_hours: OpenDay[] | null }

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

// Weekly opening hours: one row per day, Saturday first. A day that is not ticked is closed.
const hoursDialog = ref<HTMLDialogElement>()
const hoursBranch = ref<Branch>()
const hours = ref<{ day: number; on: boolean; open: string; close: string }[]>([])
const hoursAction = useAction()
function editHours(b: Branch) {
  hoursBranch.value = b
  hoursAction.error.value = null
  hours.value = WEEK.map((day) => {
    const h = b.working_hours?.find((x) => x.day === day)
    return { day, on: b.working_hours ? !!h : day !== 5, open: h?.open ?? '09:00', close: h?.close ?? '21:00' }
  })
  hoursDialog.value?.showModal()
}
/** Copies the first open day's times to every other open day. */
function copyFirst() {
  const first = hours.value.find((h) => h.on)
  if (first) hours.value.forEach((h) => h.on && Object.assign(h, { open: first.open, close: first.close }))
}
async function saveHours(clear = false) {
  const working_hours = clear ? null : hours.value.filter((h) => h.on).map(({ day, open, close }) => ({ day, open, close }))
  if (await hoursAction.run(() => patch(`/organizations/${props.org}/branches/${hoursBranch.value!.id}`, { working_hours }), t('common.saved'))) {
    hoursDialog.value?.close()
    list.reload()
  }
}
const days = (g: { from: number; to: number }) => (g.from === g.to ? t(`weekday.${g.from}`) : `${t(`weekday.${g.from}`)} – ${t(`weekday.${g.to}`)}`)
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.branches') }}</h1>
    <button v-if="can('branches.manage')" class="rg-btn rg-btn-primary" @click="dialog?.showModal()">{{ t('branch.add') }}</button>
  </div>
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
  <p v-if="hoursAction.notice.value" class="rg-banner rg-banner-success" role="status">{{ hoursAction.notice.value }}</p>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('common.name') }}</th><th>{{ t('org.governorate') }}</th><th>{{ t('org.address') }}</th><th>{{ t('hours.title') }}</th><th>{{ t('common.status') }}</th><th v-if="can('branches.manage')">{{ t('common.actions') }}</th></tr></thead>
      <tbody>
        <tr v-for="b in list.data.value?.data" :key="b.id">
          <td :data-label="t('common.name')">{{ localized(b.name, locale) }}</td>
          <td :data-label="t('org.governorate')">{{ b.governorate_code }}</td>
          <td :data-label="t('org.address')">{{ b.address ?? '—' }}</td>
          <td :data-label="t('hours.title')">
            <span v-if="!b.working_hours" class="rg-muted">{{ t('hours.not_set') }}</span>
            <div v-for="g in groupHours(b.working_hours ?? [])" v-else :key="g.from">{{ days(g) }}: <span v-if="!g.open" class="rg-muted">{{ t('hours.closed') }}</span><span v-else-if="g.open === g.close">{{ t('hours.all_day') }}</span><bdi v-else dir="ltr" class="rg-num">{{ g.open }} – {{ g.close }}</bdi></div>
          </td>
          <td :data-label="t('common.status')">{{ b.status }}</td>
          <td v-if="can('branches.manage')" :data-label="t('common.actions')"><button class="rg-btn rg-btn-secondary" :data-testid="`hours-${b.id}`" @click="editHours(b)">{{ t('hours.edit') }}</button></td>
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

  <dialog ref="hoursDialog" class="rg-dialog" aria-labelledby="hours-title">
    <form v-if="hoursBranch" @submit.prevent="saveHours()">
      <h2 id="hours-title">{{ t('hours.title') }}: {{ localized(hoursBranch.name, locale) }}</h2>
      <p class="rg-muted">{{ t('hours.hint') }}</p>
      <div class="rg-hours">
        <template v-for="h in hours" :key="h.day">
          <label><input v-model="h.on" type="checkbox" />{{ t(`weekday.${h.day}`) }}</label>
          <template v-if="h.on">
            <input v-model="h.open" type="time" class="rg-input" required :aria-label="`${t(`weekday.${h.day}`)}: ${t('hours.open')}`" />
            <input v-model="h.close" type="time" class="rg-input" required :aria-label="`${t(`weekday.${h.day}`)}: ${t('hours.close')}`" />
          </template>
          <span v-else class="rg-muted closed">{{ t('hours.closed') }}</span>
        </template>
      </div>
      <p v-if="hoursAction.error.value" class="rg-error" role="alert">{{ hoursAction.error.value.message }}</p>
      <div class="rg-row">
        <button class="rg-btn rg-btn-primary" :disabled="hoursAction.busy.value">{{ t('common.save') }}</button>
        <button class="rg-btn rg-btn-secondary" type="button" @click="copyFirst">{{ t('hours.copy') }}</button>
        <button v-if="hoursBranch.working_hours" class="rg-btn rg-btn-ghost" type="button" :disabled="hoursAction.busy.value" @click="saveHours(true)">{{ t('hours.clear') }}</button>
        <button class="rg-btn rg-btn-secondary" type="button" @click="hoursDialog?.close()">{{ t('common.cancel') }}</button>
      </div>
    </form>
  </dialog>
</template>
