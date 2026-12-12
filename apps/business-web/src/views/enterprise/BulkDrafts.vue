<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { fieldError, get, localized, post, useAction, useI18n, useResource } from '@rafgo/web-core'
import { baghdadIso } from '../tasks/types'

interface Retail { id: string; retail_code: string; name: Record<string, string>; address: string | null }

/** Adds one draft task per chosen branch or store to a campaign that already exists. */
const props = defineProps<{ org: string; campaign: string; brand: string | null }>()
const emit = defineEmits<{ created: [result: { created: number; skipped: number }] }>()
const { t, locale } = useI18n()
const base = `/organizations/${props.org}`
const branches = useResource(() => get<{ data: { id: string; name: Record<string, string> }[] }>(`${base}/branches`))
const serviceTypes = useResource(() => get<{ data: { key: string; name: Record<string, string> }[] }>('/meta/service-types'))
const products = useResource(() => get<{ data: { id: string; sku: string; name: string; brand: { id: string } | null }[] }>(`${base}/products`))
const brandProducts = computed(() => (products.data.value?.data ?? []).filter((p) => !props.brand || p.brand?.id === props.brand).slice(0, 40))
const tomorrow = new Date(Date.now() + 86_400_000).toISOString().slice(0, 10)
const form = reactive({ title: '', service_type: '', date: tomorrow, start: '09:00', end: '13:00', required_workers: 1, pay: 25000, assignment_method: 'application', payment_term: 'end_of_day', product_ids: [] as string[] })
const chosen = ref<string[]>([])
const stores = ref<Retail[]>([])
const search = ref('')
const found = ref<Retail[]>([])
const searched = ref(false)
const action = useAction()
const finder = useAction()
const count = computed(() => chosen.value.length + stores.value.length)
const all = computed({
  get: () => !!branches.data.value?.data.length && chosen.value.length === branches.data.value.data.length,
  set: (on: boolean) => { chosen.value = on ? (branches.data.value?.data ?? []).map((b) => b.id) : [] },
})

async function find() {
  const r = await finder.run(() => get<{ data: Retail[] }>(`/retail-locations?q=${encodeURIComponent(search.value)}`))
  if (!r) return
  searched.value = true
  found.value = r.data.filter((x) => !stores.value.some((s) => s.id === x.id))
}
function add(r: Retail) {
  stores.value.push(r)
  found.value = found.value.filter((x) => x.id !== r.id)
}
async function create() {
  const r = await action.run(() => post<{ task_ids: string[]; skipped: string[] }>(`${base}/campaigns/${props.campaign}/tasks`, {
    ...(chosen.value.length ? { branches: chosen.value } : {}), ...(stores.value.length ? { locations: stores.value.map((s) => s.id) } : {}),
    task: { title: form.title, service_type: form.service_type, starts_at: baghdadIso(form.date, form.start), ends_at: baghdadIso(form.date, form.end), required_workers: form.required_workers,
      pay_per_worker_iqd: form.pay, assignment_method: form.assignment_method, payment_term: form.payment_term, product_ids: form.product_ids },
  }, { 'Idempotency-Key': crypto.randomUUID() }))
  if (r) emit('created', { created: r.task_ids.length, skipped: r.skipped.length })
}
</script>

<template>
  <form class="rg-card rg-stack rg-section" data-testid="bulk-drafts" @submit.prevent="create">
    <h2>{{ t('bulk.title') }}</h2>
    <p class="rg-muted">{{ t('bulk.hint') }}</p>
    <fieldset v-if="branches.data.value?.data.length" class="rg-checks">
      <legend>{{ t('nav.branches') }} ({{ chosen.length }})</legend>
      <label><input v-model="all" type="checkbox" data-testid="bulk-all" /><strong>{{ t('bulk.all') }}</strong></label>
      <label v-for="b in branches.data.value.data" :key="b.id"><input v-model="chosen" type="checkbox" :value="b.id" />{{ localized(b.name, locale) }}</label>
    </fieldset>
    <fieldset class="rg-card">
      <legend>{{ t('cmp.locations') }} ({{ stores.length }})</legend>
      <ul v-if="stores.length" class="rg-list"><li v-for="s in stores" :key="s.id" class="rg-list-item rg-row"><span>{{ localized(s.name, locale) }} <code dir="ltr">{{ s.retail_code }}</code></span><button type="button" class="rg-btn rg-btn-secondary" :aria-label="`${t('bulk.remove')}: ${localized(s.name, locale)}`" @click="stores = stores.filter((x) => x.id !== s.id)">✕</button></li></ul>
      <div class="rg-row"><input v-model="search" class="rg-input" :aria-label="t('cmp.find_store')" :placeholder="t('cmp.find_store')" @keydown.enter.prevent="find" /><button type="button" class="rg-btn rg-btn-secondary" :disabled="finder.busy.value" @click="find">{{ t('cat.search') }}</button></div>
      <p v-if="finder.error.value" class="rg-error" role="alert">{{ finder.error.value.message }}</p>
      <p v-else-if="searched && !found.length" class="rg-muted">{{ t('bulk.no_store') }}</p>
      <ul v-if="found.length" class="rg-list"><li v-for="r in found" :key="r.id" class="rg-list-item rg-row"><span>{{ localized(r.name, locale) }} <code dir="ltr">{{ r.retail_code }}</code> <span class="rg-muted">{{ r.address }}</span></span><button type="button" class="rg-btn rg-btn-secondary" @click="add(r)">{{ t('cmp.add') }}</button></li></ul>
    </fieldset>
    <div class="rg-row">
      <div class="rg-field"><label for="btitle">{{ t('task.title') }}</label><input id="btitle" v-model="form.title" class="rg-input" required maxlength="200" /></div>
      <div class="rg-field"><label for="bst">{{ t('task.service_type') }}</label><select id="bst" v-model="form.service_type" class="rg-select" required><option value="" disabled>—</option><option v-for="s in serviceTypes.data.value?.data ?? []" :key="s.key" :value="s.key">{{ localized(s.name, locale) }}</option></select></div>
      <div class="rg-field"><label for="bdate">{{ t('task.date') }}</label><input id="bdate" v-model="form.date" type="date" class="rg-input" required /></div>
      <div class="rg-field"><label for="bstart">{{ t('task.start') }}</label><input id="bstart" v-model="form.start" type="time" class="rg-input" required /></div>
      <div class="rg-field"><label for="bend">{{ t('task.end') }}</label><input id="bend" v-model="form.end" type="time" class="rg-input" required /></div>
    </div>
    <div class="rg-row">
      <div class="rg-field"><label for="bw">{{ t('task.workers') }}</label><input id="bw" v-model.number="form.required_workers" type="number" min="1" max="200" class="rg-input rg-num" required /></div>
      <div class="rg-field"><label for="bpay">{{ t('task.pay_per_worker') }}</label><input id="bpay" v-model.number="form.pay" type="number" min="1" step="1" class="rg-input rg-num" required /><span class="rg-error">{{ fieldError(action.error.value, 'task.pay_per_worker_iqd') }}</span></div>
      <div class="rg-field"><label for="bm">{{ t('task.method') }}</label><select id="bm" v-model="form.assignment_method" class="rg-select"><option v-for="m in ['instant', 'application', 'direct']" :key="m" :value="m">{{ t(`task.method.${m}`) }}</option></select></div>
      <div class="rg-field"><label for="bpt">{{ t('task.payment_term') }}</label><select id="bpt" v-model="form.payment_term" class="rg-select"><option v-for="p in ['immediate', 'end_of_day', 'weekly', 'biweekly', 'monthly']" :key="p" :value="p">{{ t(`task.payment_term.${p}`) }}</option></select></div>
    </div>
    <fieldset v-if="brandProducts.length" class="rg-checks">
      <legend>{{ t('cat.products') }} ({{ t('common.optional') }})</legend>
      <label v-for="p in brandProducts" :key="p.id"><input v-model="form.product_ids" type="checkbox" :value="p.id" />{{ p.name }} <span class="rg-muted" dir="ltr">{{ p.sku }}</span></label>
    </fieldset>
    <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
    <div class="rg-row"><button class="rg-btn rg-btn-primary" :disabled="!count || action.busy.value" data-testid="bulk-create">{{ t('bulk.create', { n: count }) }}</button></div>
  </form>
</template>
