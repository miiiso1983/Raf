<script setup lang="ts">
import { computed, reactive } from 'vue'
import { useRouter } from 'vue-router'
import { fieldError, get, localized, post, useAction, useI18n, useResource, useSession, withinHours, type OpenDay } from '@rafgo/web-core'
import GovernorateSelect from '../GovernorateSelect.vue'
import { baghdadIso, type TaskFull } from './types'

interface Named { key: string; name: Record<string, string> }
interface Branch { id: string; name: Record<string, string>; working_hours: OpenDay[] | null }

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const router = useRouter()
const serviceTypes = useResource(() => get<{ data: Named[] }>('/meta/service-types'))
const skills = useResource(() => get<{ data: Named[] }>('/meta/skills'))
const templates = useResource(() => get<{ data: { id: string; name: Record<string, string>; scope: string; latest_version: unknown }[] }>(`/organizations/${props.org}/sop-templates`))
const branches = useResource(() => get<{ data: Branch[] }>(`/organizations/${props.org}/branches`))
const brands = useResource(() => get<{ data: { id: string; name: string }[] }>(`/organizations/${props.org}/brands`))
const courses = useResource(() => get<{ data: { id: string; title: Record<string, string>; status: string }[] }>(`/organizations/${props.org}/courses`))
const products = useResource(() => get<{ data: { id: string; sku: string; name: string; brand: { id: string } | null }[] }>(`/organizations/${props.org}/products`))
const brandProducts = computed(() => (products.data.value?.data ?? []).filter((p) => !form.brand_id || p.brand?.id === form.brand_id))
const tomorrow = new Date(Date.now() + 86_400_000).toISOString().slice(0, 10)

const form = reactive({
  title: '', service_type: '', description: '', where: 'branch' as 'branch' | 'point', branch_id: '', lat: '', lng: '', governorate_code: '', address: '',
  date: tomorrow, start: '09:00', end: '13:00', required_workers: 1, pay: 25000, assignment_method: 'instant', payment_term: 'end_of_day', payment_term_days: 7,
  is_urgent: false, sop_template_id: '', requires_site_approval: false, required_skills: [] as string[], min_experience_years: 0, sop_summary: '',
  repeat: false, weekdays: [] as number[], end_date: '', brand_id: '', product_ids: [] as string[], required_course_ids: [] as string[],
})
const action = useAction()
const err = (f: string) => fieldError(action.error.value, f) ?? fieldError(action.error.value, `task.${f}`)
const weekdays = computed(() => [6, 7, 1, 2, 3, 4, 5].map((d) => ({ d, label: t(`weekday.${d}`) })))   // Iraqi week starts on Saturday

/** Only a hint: stores often want stocking or cleaning done while they are closed. */
const outsideHours = computed(() => {
  const h = form.where === 'branch' && !form.repeat && branches.data.value?.data.find((b) => b.id === form.branch_id)?.working_hours
  return !!h && !!form.date && form.start < form.end && !withinHours(h, baghdadIso(form.date, form.start), baghdadIso(form.date, form.end))
})

function taskBody() {
  return {
    title: form.title, service_type: form.service_type, description: form.description || null,
    ...(form.where === 'branch' ? { branch_id: form.branch_id } : { location: { lat: Number(form.lat), lng: Number(form.lng) }, governorate_code: form.governorate_code }),
    address: form.address || null, required_workers: form.required_workers, pay_per_worker_iqd: form.pay, assignment_method: form.assignment_method,
    payment_term: form.payment_term, payment_term_days: form.payment_term === 'custom_days' ? form.payment_term_days : null,
    is_urgent: form.is_urgent, sop_template_id: form.sop_template_id || null, requires_site_approval: form.requires_site_approval, required_skills: form.required_skills, min_experience_years: form.min_experience_years || null, sop_summary: form.sop_summary || null,
    brand_id: form.brand_id || null, product_ids: form.product_ids, required_course_ids: form.required_course_ids,
  }
}

async function save(publish: boolean) {
  const key = { 'Idempotency-Key': crypto.randomUUID() }
  if (form.repeat) {
    const r = await action.run(() => post<{ id: string }>(`/organizations/${props.org}/recurring-schedules`, {
      task: taskBody(), weekdays: form.weekdays, start_time: form.start, end_time: form.end, start_date: form.date, end_date: form.end_date, auto_publish: publish,
    }, key))
    if (r) router.push({ name: 'recurring', params: { org: props.org } })
    return
  }
  const created = await action.run(() => post<TaskFull>(`/organizations/${props.org}/tasks`, {
    ...taskBody(), starts_at: baghdadIso(form.date, form.start), ends_at: baghdadIso(form.date, form.end),
  }, key))
  if (!created) return
  if (publish) await action.run(() => post(`/organizations/${props.org}/tasks/${created.id}/publish`))
  router.push({ name: 'task', params: { org: props.org, task: created.id } })
}
</script>

<template>
  <h1>{{ t('task.new') }}</h1>
  <form class="rg-card rg-stack" @submit.prevent="save(false)">
    <div class="rg-field"><label for="tt">{{ t('task.title') }}</label><input id="tt" v-model="form.title" class="rg-input" required maxlength="200" /><span class="rg-error">{{ err('title') }}</span></div>
    <div class="rg-field">
      <label for="tst">{{ t('task.service_type') }}</label>
      <select id="tst" v-model="form.service_type" class="rg-select" required>
        <option value="" disabled>—</option>
        <option v-for="s in serviceTypes.data.value?.data ?? []" :key="s.key" :value="s.key">{{ localized(s.name, locale) }}</option>
      </select>
    </div>

    <fieldset class="rg-checks">
      <legend>{{ t('task.where') }}</legend>
      <label><input v-model="form.where" type="radio" value="branch" />{{ t('task.where.branch') }}</label>
      <label><input v-model="form.where" type="radio" value="point" />{{ t('task.where.point') }}</label>
    </fieldset>
    <div v-if="form.where === 'branch'" class="rg-field">
      <label for="tbr">{{ t('nav.branches') }}</label>
      <select id="tbr" v-model="form.branch_id" class="rg-select" required>
        <option value="" disabled>—</option>
        <option v-for="b in branches.data.value?.data ?? []" :key="b.id" :value="b.id">{{ localized(b.name, locale) }}</option>
      </select>
      <span class="rg-error">{{ err('branch_id') }}</span>
    </div>
    <template v-else>
      <div class="rg-row">
        <div class="rg-field" style="flex: 1"><label for="tlat">{{ t('branch.lat') }}</label><input id="tlat" v-model="form.lat" class="rg-input rg-num" dir="ltr" inputmode="decimal" required /></div>
        <div class="rg-field" style="flex: 1"><label for="tlng">{{ t('branch.lng') }}</label><input id="tlng" v-model="form.lng" class="rg-input rg-num" dir="ltr" inputmode="decimal" required /></div>
      </div>
      <span class="rg-error">{{ err('location.lat') ?? err('location.lng') }}</span>
      <div class="rg-field"><label for="tgov">{{ t('org.governorate') }}</label><GovernorateSelect id="tgov" v-model="form.governorate_code" required /></div>
    </template>
    <div class="rg-field"><label for="tadr">{{ t('org.address') }}</label><input id="tadr" v-model="form.address" class="rg-input" /></div>
    <div v-if="brands.data.value?.data.length" class="rg-row">
      <div class="rg-field"><label for="tbrand">{{ t('cat.brand') }} ({{ t('common.optional') }})</label>
        <select id="tbrand" v-model="form.brand_id" class="rg-select" @change="form.product_ids = []"><option value="">—</option><option v-for="b in brands.data.value?.data" :key="b.id" :value="b.id">{{ b.name }}</option></select>
      </div>
    </div>
    <fieldset v-if="brandProducts.length" class="rg-checks">
      <legend>{{ t('cat.products') }} ({{ t('common.optional') }})</legend>
      <label v-for="p in brandProducts.slice(0, 40)" :key="p.id"><input v-model="form.product_ids" type="checkbox" :value="p.id" />{{ p.name }} <span class="rg-muted" dir="ltr">{{ p.sku }}</span></label>
    </fieldset>

    <div class="rg-row">
      <div class="rg-field"><label for="tdate">{{ form.repeat ? t('task.start_date') : t('task.date') }}</label><input id="tdate" v-model="form.date" type="date" class="rg-input" required /></div>
      <div class="rg-field"><label for="tstart">{{ t('task.start') }}</label><input id="tstart" v-model="form.start" type="time" class="rg-input" required /></div>
      <div class="rg-field"><label for="tend">{{ t('task.end') }}</label><input id="tend" v-model="form.end" type="time" class="rg-input" required /></div>
    </div>
    <p class="rg-muted">{{ t('task.time_hint') }}</p>
    <p v-if="outsideHours" class="rg-banner rg-banner-warning" role="status" data-testid="outside-hours">{{ t('hours.outside') }}</p>
    <span class="rg-error">{{ err('starts_at') ?? err('ends_at') ?? err('end_time') }}</span>

    <label class="rg-row"><input v-model="form.repeat" type="checkbox" />{{ t('task.repeat') }}</label>
    <template v-if="form.repeat">
      <fieldset class="rg-checks">
        <legend>{{ t('task.weekdays') }}</legend>
        <label v-for="w in weekdays" :key="w.d"><input v-model="form.weekdays" type="checkbox" :value="w.d" />{{ w.label }}</label>
      </fieldset>
      <span class="rg-error">{{ err('weekdays') }}</span>
      <div class="rg-field"><label for="tendd">{{ t('task.end_date') }}</label><input id="tendd" v-model="form.end_date" type="date" class="rg-input" required /><span class="rg-error">{{ err('end_date') }}</span></div>
    </template>

    <div class="rg-row">
      <div class="rg-field"><label for="tw">{{ t('task.workers') }}</label><input id="tw" v-model.number="form.required_workers" type="number" min="1" max="200" class="rg-input rg-num" required /></div>
      <div class="rg-field"><label for="tpay">{{ t('task.pay_per_worker') }}</label><input id="tpay" v-model.number="form.pay" type="number" min="1" step="1" class="rg-input rg-num" required /><span class="rg-error">{{ err('pay_per_worker_iqd') }}</span></div>
    </div>
    <div class="rg-row">
      <div class="rg-field">
        <label for="tm">{{ t('task.method') }}</label>
        <select id="tm" v-model="form.assignment_method" class="rg-select">
          <option v-for="m in ['instant', 'application', 'direct']" :key="m" :value="m">{{ t(`task.method.${m}`) }}</option>
        </select>
      </div>
      <div class="rg-field">
        <label for="tpt">{{ t('task.payment_term') }}</label>
        <select id="tpt" v-model="form.payment_term" class="rg-select">
          <option v-for="p in ['immediate', 'end_of_day', 'weekly', 'biweekly', 'monthly', 'custom_days']" :key="p" :value="p">{{ t(`task.payment_term.${p}`) }}</option>
        </select>
      </div>
      <div v-if="form.payment_term === 'custom_days'" class="rg-field"><label for="tptd">{{ t('task.payment_term_days') }}</label><input id="tptd" v-model.number="form.payment_term_days" type="number" min="1" max="90" class="rg-input rg-num" /></div>
    </div>
    <p class="rg-muted">{{ t('task.money_note') }}</p>
    <label class="rg-row"><input v-model="form.is_urgent" type="checkbox" />{{ t('task.urgent_hint') }}</label>

    <fieldset class="rg-checks">
      <legend>{{ t('task.skills') }}</legend>
      <label v-for="s in skills.data.value?.data ?? []" :key="s.key"><input v-model="form.required_skills" type="checkbox" :value="s.key" />{{ localized(s.name, locale) }}</label>
    </fieldset>
    <div class="rg-field"><label for="texp">{{ t('task.min_experience') }}</label><input id="texp" v-model.number="form.min_experience_years" type="number" min="0" max="50" class="rg-input rg-num" /></div>
    <div class="rg-field">
      <label for="tsopt">{{ t('task.sop_template') }}</label>
      <select id="tsopt" v-model="form.sop_template_id" class="rg-select">
        <option value="">{{ t('task.no_template') }}</option>
        <option v-for="x in (templates.data.value?.data ?? []).filter((x) => x.latest_version)" :key="x.id" :value="x.id">{{ localized(x.name, locale) }}{{ x.scope === 'organization' ? ' ★' : '' }}</option>
      </select>
    </div>
    <fieldset v-if="courses.data.value?.data.some((c) => c.status === 'published')" class="rg-checks">
      <legend>{{ t('course.required') }}</legend>
      <label v-for="c in courses.data.value.data.filter((c) => c.status === 'published')" :key="c.id"><input v-model="form.required_course_ids" type="checkbox" :value="c.id" />{{ localized(c.title, locale) }}</label>
      <p class="rg-muted" style="width: 100%; margin: 0">{{ t('course.required_hint') }}</p>
    </fieldset>
    <label class="rg-row"><input v-model="form.requires_site_approval" type="checkbox" />{{ t('task.requires_site_approval') }}</label>
    <div class="rg-field"><label for="tsop">{{ t('task.sop') }}</label><textarea id="tsop" v-model="form.sop_summary" class="rg-textarea" maxlength="2000" /></div>
    <div class="rg-field"><label for="tdesc">{{ t('task.description') }}</label><textarea id="tdesc" v-model="form.description" class="rg-textarea" maxlength="5000" /></div>

    <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
    <div class="rg-row">
      <button class="rg-btn rg-btn-secondary" :disabled="action.busy.value">{{ t('task.save_draft') }}</button>
      <button v-if="can('tasks.publish')" class="rg-btn rg-btn-primary" type="button" :disabled="action.busy.value" @click="save(true)">{{ t('task.save_publish') }}</button>
    </div>
  </form>
</template>
