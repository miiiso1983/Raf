<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { StatePanel, StatusChip, fieldError, formatIQD, get, localized, post, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'
import { baghdadIso } from '../tasks/types'
import type { Campaign } from './types'

interface Retail { id: string; retail_code: string; name: Record<string, string>; address: string | null }

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const router = useRouter()
const list = useResource(() => get<{ data: Campaign[] }>(`/organizations/${props.org}/campaigns`))
const serviceTypes = useResource(() => get<{ data: { key: string; name: Record<string, string> }[] }>('/meta/service-types'))
const open = ref(false)
const tomorrow = new Date(Date.now() + 86_400_000).toISOString().slice(0, 10)
const form = reactive({ name: '', title: '', service_type: '', date: tomorrow, start: '09:00', end: '13:00', required_workers: 1, pay: 25000, assignment_method: 'application', payment_term: 'end_of_day' })
const picked = ref<Retail[]>([])
const search = ref('')
const found = ref<Retail[]>([])
const action = useAction()
async function find() {
  const r = await get<{ data: Retail[] }>(`/retail-locations?q=${encodeURIComponent(search.value)}`)
  found.value = r.data.filter((x) => !picked.value.some((p) => p.id === x.id))
}
function add(r: Retail) {
  picked.value.push(r)
  found.value = found.value.filter((x) => x.id !== r.id)
}
async function create() {
  const r = await action.run(() => post<{ id: string }>(`/organizations/${props.org}/campaigns`, {
    name: form.name, locations: picked.value.map((p) => p.id),
    task: { title: form.title, service_type: form.service_type, starts_at: baghdadIso(form.date, form.start), ends_at: baghdadIso(form.date, form.end),
      required_workers: form.required_workers, pay_per_worker_iqd: form.pay, assignment_method: form.assignment_method, payment_term: form.payment_term },
  }, { 'Idempotency-Key': crypto.randomUUID() }))
  if (r) router.push({ name: 'campaign', params: { org: props.org, campaign: r.id } })
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.campaigns') }}</h1>
    <button v-if="can('campaigns.manage')" class="rg-btn rg-btn-primary" data-testid="new-campaign" @click="open = !open">{{ t('cmp.new') }}</button>
  </div>
  <p class="rg-muted">{{ t('cmp.hint') }}</p>
  <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
  <form v-if="open" class="rg-card rg-stack rg-section" @submit.prevent="create">
    <div class="rg-field"><label for="cname">{{ t('cmp.name') }}</label><input id="cname" v-model="form.name" class="rg-input" required maxlength="200" /></div>
    <fieldset class="rg-card">
      <legend>{{ t('cmp.locations') }} ({{ picked.length }})</legend>
      <ul class="rg-list"><li v-for="p in picked" :key="p.id" class="rg-list-item rg-row"><span>{{ localized(p.name, locale) }} <code dir="ltr">{{ p.retail_code }}</code></span><button type="button" class="rg-btn rg-btn-secondary" @click="picked = picked.filter((x) => x.id !== p.id)">✕</button></li></ul>
      <div class="rg-row"><input v-model="search" class="rg-input" :aria-label="t('cmp.find_store')" :placeholder="t('cmp.find_store')" data-testid="store-search" @keydown.enter.prevent="find" /><button type="button" class="rg-btn rg-btn-secondary" @click="find">{{ t('cat.search') }}</button></div>
      <ul class="rg-list"><li v-for="r in found" :key="r.id" class="rg-list-item rg-row"><span>{{ localized(r.name, locale) }} <code dir="ltr">{{ r.retail_code }}</code> <span class="rg-muted">{{ r.address }}</span></span><button type="button" class="rg-btn rg-btn-secondary" :data-testid="`add-${r.retail_code}`" @click="add(r)">{{ t('cmp.add') }}</button></li></ul>
    </fieldset>
    <div class="rg-row">
      <div class="rg-field"><label for="ctitle">{{ t('task.title') }}</label><input id="ctitle" v-model="form.title" class="rg-input" required maxlength="200" /></div>
      <div class="rg-field"><label for="cst">{{ t('task.service_type') }}</label><select id="cst" v-model="form.service_type" class="rg-select" required><option value="" disabled>—</option><option v-for="s in serviceTypes.data.value?.data ?? []" :key="s.key" :value="s.key">{{ localized(s.name, locale) }}</option></select></div>
    </div>
    <div class="rg-row">
      <div class="rg-field"><label for="cdate">{{ t('task.date') }}</label><input id="cdate" v-model="form.date" type="date" class="rg-input" required /></div>
      <div class="rg-field"><label for="cstart">{{ t('task.start') }}</label><input id="cstart" v-model="form.start" type="time" class="rg-input" required /></div>
      <div class="rg-field"><label for="cend">{{ t('task.end') }}</label><input id="cend" v-model="form.end" type="time" class="rg-input" required /></div>
      <div class="rg-field"><label for="cw">{{ t('task.workers') }}</label><input id="cw" v-model.number="form.required_workers" type="number" min="1" max="200" class="rg-input rg-num" required /></div>
      <div class="rg-field"><label for="cpay">{{ t('task.pay_per_worker') }}</label><input id="cpay" v-model.number="form.pay" type="number" min="1" step="1" class="rg-input rg-num" required /><span class="rg-error">{{ fieldError(action.error.value, 'task.pay_per_worker_iqd') }}</span></div>
    </div>
    <p class="rg-muted">{{ t('cmp.creates', { n: picked.length }) }}</p>
    <div class="rg-row"><button class="rg-btn rg-btn-primary" type="submit" :disabled="!picked.length || action.busy.value" data-testid="save-campaign">{{ t('cmp.create') }}</button></div>
  </form>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" :empty-text="t('cmp.none')" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('cmp.name') }}</th><th>{{ t('cmp.dates') }}</th><th>{{ t('cmp.tasks') }}</th><th>{{ t('cmp.fill') }}</th><th>{{ t('cmp.planned_cost') }}</th><th>{{ t('common.status') }}</th><th></th></tr></thead>
      <tbody>
        <tr v-for="c in list.data.value?.data" :key="c.id">
          <td :data-label="t('cmp.name')">{{ c.name }}<div v-if="c.brand" class="rg-muted">{{ c.brand.name }}</div></td>
          <td :data-label="t('cmp.dates')">{{ c.start_date }} → {{ c.end_date }}</td>
          <td :data-label="t('cmp.tasks')" class="rg-num">{{ c.progress.tasks }}</td>
          <td :data-label="t('cmp.fill')" class="rg-num">{{ c.progress.booked }}/{{ c.progress.places }}</td>
          <td :data-label="t('cmp.planned_cost')" class="rg-num">{{ formatIQD(c.progress.planned_cost_iqd, locale) }}</td>
          <td :data-label="t('common.status')"><StatusChip :status="c.status" /></td>
          <td><RouterLink class="rg-btn rg-btn-secondary" :to="{ name: 'campaign', params: { org, campaign: c.id } }">{{ t('fin.view') }}</RouterLink></td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
</template>
