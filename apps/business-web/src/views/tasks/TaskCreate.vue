<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick, onMounted, reactive, ref, useTemplateRef, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  plusDays, baghdadClock, fieldError, formatDateTime, formatIQD, get, localized, nearestGovernorate, parseCoordinates, post, repeatDate, shiftTimes,
  useAction, useI18n, useResource, useSession, type ApiError, type LatLng,
} from '@rafgo/web-core'
import { lastTask, type OfferOutcome, type TaskFull, type TaskOutcome } from './types'

// The map library is only downloaded when a place is picked on the map.
const MapPicker = defineAsyncComponent(() => import('./MapPicker.vue'))

interface Named { key: string; name: Record<string, string> }
interface Branch { id: string; name: Record<string, string> }
interface Gov { code: string; name: Record<string, string>; capital?: LatLng | null }

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const router = useRouter()
const route = useRoute()
const serviceTypes = useResource(() => get<{ data: Named[] }>('/meta/service-types'))
const skills = useResource(() => get<{ data: Named[] }>('/meta/skills'))
const govs = useResource(() => get<{ data: Gov[] }>('/meta/governorates'))
const templates = useResource(() => get<{ data: { id: string; name: Record<string, string>; scope: string; latest_version: unknown }[] }>(`/organizations/${props.org}/sop-templates`))
const branches = useResource(() => get<{ data: Branch[] }>(`/organizations/${props.org}/branches`))
const brands = useResource(() => get<{ data: { id: string; name: string }[] }>(`/organizations/${props.org}/brands`))
const courses = useResource(() => get<{ data: { id: string; title: Record<string, string>; status: string }[] }>(`/organizations/${props.org}/courses`))
const products = useResource(() => get<{ data: { id: string; sku: string; name: string; brand: { id: string } | null }[] }>(`/organizations/${props.org}/products`))
const brandProducts = computed(() => (products.data.value?.data ?? []).filter((p) => !form.brand_id || p.brand?.id === form.brand_id))
const usableTemplates = computed(() => (templates.data.value?.data ?? []).filter((x) => x.latest_version))
const usableCourses = computed(() => (courses.data.value?.data ?? []).filter((c) => c.status === 'published'))
const last = useResource(() => lastTask(props.org))

const form = reactive({
  title: '', service_type: '', description: '', where: 'branch' as 'branch' | 'point' | 'store', branch_id: '', point: null as LatLng | null, governorate_code: '', address: '',
  date: plusDays(baghdadClock(Date.now()).date, 1), start: '09:00', end: '13:00', required_workers: 1, pay: 25000, assignment_method: 'instant', payment_term: 'end_of_day', payment_term_days: 7,
  is_urgent: false, sop_template_id: '', requires_site_approval: false, required_skills: [] as string[], min_experience_years: 0, sop_summary: '',
  repeat: false, weekdays: [] as number[], end_date: '', brand_id: '', product_ids: [] as string[], required_course_ids: [] as string[],
})
const action = useAction()
const err = (f: string) => fieldError(action.error.value, f) ?? fieldError(action.error.value, `task.${f}`)
const weekdays = computed(() => [6, 7, 1, 2, 3, 4, 5].map((d) => ({ d, label: t(`weekday.${d}`) })))   // Iraqi week starts on Saturday

/* ---- Place on the map ---- */
const pointMissing = ref(false)
const pasted = ref('')
const pasteFailed = ref(false)
const capital = computed(() => govs.data.value?.data.find((g) => g.code === form.governorate_code)?.capital ?? null)
watch(() => form.point, (p) => {
  if (!p) return
  pointMissing.value = false
  if (!form.governorate_code) form.governorate_code = nearestGovernorate(p, govs.data.value?.data ?? []) ?? ''
})
function usePasted() {
  if (!pasted.value.trim()) return (pasteFailed.value = false)
  const p = parseCoordinates(pasted.value)
  pasteFailed.value = !p
  if (p) form.point = p
}

/* ---- Three steps ---- */
const STEPS = [1, 2, 3] as const
const step = ref(1)
const formEl = useTemplateRef<HTMLFormElement>('formEl')
const section = (n: number) => formEl.value?.querySelector<HTMLElement>(`[data-step="${n}"]`)
async function go(n: number) {
  step.value = n
  await nextTick()
  section(n)?.querySelector<HTMLElement>('h2')?.focus()
}
/** Shows the first problem of a step; hidden steps are opened first, because a browser cannot point at a hidden field. */
async function check(n: number): Promise<boolean> {
  const bad = section(n)?.querySelector<HTMLInputElement>('input:invalid, select:invalid, textarea:invalid')
  const noPoint = n === 1 && form.where === 'point' && !form.point
  if (!bad && !noPoint) return true
  if (step.value !== n) await go(n)
  if (noPoint) pointMissing.value = true
  bad?.closest('details')?.setAttribute('open', '')
  bad?.reportValidity()
  return false
}
async function next() {
  if (await check(step.value)) await go(step.value + 1)
}
async function jump(n: number) {
  for (let i = step.value; i < n; i++) if (!(await check(i))) return
  await go(n)
}
const FIELD_STEP: [RegExp, number][] = [
  [/^(title|service_type|branch_id|retail_location_id|location|governorate_code|address|brand_id|product_ids)/, 1],
  [/^(starts_at|ends_at|start_|end_|weekdays|required_workers|pay_per|assignment_method|payment_term|is_urgent)/, 2],
]
function showFailedStep(e: ApiError | null) {
  const steps = Object.keys(e?.errors ?? {}).map((f) => FIELD_STEP.find(([re]) => re.test(f.replace(/^task\./, '')))?.[1] ?? 3)
  if (steps.length) void go(Math.min(...steps))
}

/* ---- Repeat an earlier task ---- */
const source = ref<TaskFull | null>(null)
const sourceWorkers = computed(() => {
  const seen = new Map<string, string>()
  for (const a of source.value?.assignments ?? []) if (['active', 'completed'].includes(a.status)) seen.set(a.worker.id, a.worker.name)
  return [...seen].map(([id, name]) => ({ id, name }))
})
const againIds = ref<string[]>([])
const repeating = useAction()
const lists = [templates, branches, brands, courses, products]
const listsReady = () => Promise.all(lists.map((r) => new Promise<void>((done) => {
  const stop = watch(r.loading, (busy) => {
    if (busy) return
    done()
    void nextTick(() => stop())
  }, { immediate: true })
})))
/** Keeps a remembered id only if it can still be chosen (an archived branch or template cannot). */
const still = (id: string | null | undefined, list: { id: string }[] | undefined) => (id && (!list || list.some((x) => x.id === id)) ? id : '')

async function repeatTask(id: string) {
  const x = await repeating.run(async () => (await Promise.all([get<TaskFull>(`/organizations/${props.org}/tasks/${id}`), listsReady()]))[0])
  if (!x) return
  const from = baghdadClock(x.starts_at)
  Object.assign(form, {
    title: x.title, service_type: x.service_type, description: x.description ?? '',
    where: x.retail_location ? 'store' : x.branch_id ? 'branch' : 'point',
    branch_id: still(x.branch_id, branches.data.value?.data), point: x.retail_location || x.branch_id ? null : { ...x.location }, governorate_code: x.governorate_code, address: x.address ?? '',
    date: repeatDate(x.starts_at), start: from.time, end: baghdadClock(x.ends_at).time,
    required_workers: x.required_workers, pay: x.pay_per_worker_iqd, assignment_method: x.assignment_method, payment_term: x.payment_term, payment_term_days: x.payment_term_days ?? 7,
    is_urgent: x.is_urgent, sop_template_id: still(x.sop_template?.id, templates.data.value ? usableTemplates.value : undefined), requires_site_approval: x.requires_site_approval,
    required_skills: [...x.required_skills], min_experience_years: x.min_experience_years, sop_summary: x.sop_summary ?? '', repeat: false,
    brand_id: still(x.brand?.id, brands.data.value?.data), product_ids: x.products.map((p) => p.id).filter((p) => still(p, products.data.value?.data)),
    required_course_ids: x.required_courses.map((c) => c.id).filter((c) => still(c, courses.data.value ? usableCourses.value : undefined)),
  })
  source.value = x
  againIds.value = can('applications.select') ? sourceWorkers.value.slice(0, x.required_workers).map((w) => w.id) : []
  action.error.value = null
  await nextTick()
  await jumpToReview()
}
async function jumpToReview() {
  for (const n of [1, 2]) if (!(await check(n))) return
  await go(3)
}
onMounted(() => {
  if (typeof route.query.repeat === 'string') void repeatTask(route.query.repeat)
})

/* ---- Review ---- */
const nightShift = computed(() => !!form.start && !!form.end && form.end < form.start)
const times = computed(() => (form.date && form.start && form.end ? shiftTimes(form.date, form.start, form.end) : null))
const placeName = computed(() => {
  if (form.where === 'store') return localized(source.value?.retail_location?.name, locale.value)
  if (form.where === 'branch') return localized(branches.data.value?.data.find((b) => b.id === form.branch_id)?.name, locale.value)
  return form.address || localized(govs.data.value?.data.find((g) => g.code === form.governorate_code)?.name, locale.value) || t('task.where.point')
})
const repeatDays = computed(() => weekdays.value.filter((w) => form.weekdays.includes(w.d)).map((w) => w.label).join(locale.value === 'en' ? ', ' : '، '))
const money = (n: number) => (Number.isSafeInteger(n) ? formatIQD(n, locale.value) : '—')

function placeBody() {
  if (form.where === 'store') return { retail_location_id: source.value?.retail_location?.id }
  if (form.where === 'branch') return { branch_id: form.branch_id }
  return { location: form.point, governorate_code: form.governorate_code || null }
}
function taskBody() {
  const x = source.value
  return {
    title: form.title, service_type: form.service_type, description: form.description || null,
    ...placeBody(),
    address: form.address || null, required_workers: form.required_workers, pay_per_worker_iqd: form.pay, assignment_method: form.assignment_method,
    payment_term: form.payment_term, payment_term_days: form.payment_term === 'custom_days' ? form.payment_term_days : null,
    is_urgent: form.is_urgent, sop_template_id: form.sop_template_id || null, requires_site_approval: form.requires_site_approval, required_skills: form.required_skills, min_experience_years: form.min_experience_years || null, sop_summary: form.sop_summary || null,
    brand_id: form.brand_id || null, product_ids: form.product_ids, required_course_ids: form.required_course_ids,
    // Requirements this form has no field for stay as they were on the repeated task.
    ...(x && { min_rating: x.min_rating, allow_unrated: x.allow_unrated, max_distance_m: x.max_distance_m, photo_requirements: x.photo_requirements, geofence_radius_m: x.geofence_radius_m }),
  }
}

/** Offers the published task to the chosen workers. One refusal (e.g. already booked then) does not stop the others. */
async function offerAgain(task: string, published: boolean): Promise<OfferOutcome[]> {
  const out: OfferOutcome[] = []
  for (const w of sourceWorkers.value.filter((x) => againIds.value.includes(x.id))) {
    if (!published) {
      out.push({ ...w, status: 'waiting' })
      continue
    }
    try {
      await post(`/organizations/${props.org}/tasks/${task}/offers`, { worker_id: w.id }, { 'Idempotency-Key': crypto.randomUUID() })
      out.push({ ...w, status: 'sent' })
    } catch (e) {
      out.push({ ...w, status: 'failed', message: (e as Error).message })
    }
  }
  return out
}

async function save(publish: boolean) {
  for (const n of STEPS) if (!(await check(n))) return
  const key = { 'Idempotency-Key': crypto.randomUUID() }
  if (form.repeat) {
    const r = await action.run(() => post<{ id: string }>(`/organizations/${props.org}/recurring-schedules`, {
      task: taskBody(), weekdays: form.weekdays, start_time: form.start, end_time: form.end, start_date: form.date, end_date: form.end_date, auto_publish: publish,
    }, key))
    if (r) router.push({ name: 'recurring', params: { org: props.org } })
    else showFailedStep(action.error.value)
    return
  }
  const done = await action.run(async () => {
    const created = await post<TaskFull>(`/organizations/${props.org}/tasks`, { ...taskBody(), ...shiftTimes(form.date, form.start, form.end) }, key)
    const outcome: TaskOutcome = { offers: [] }
    let live = false
    if (publish) {
      try {
        const p = await post<TaskFull>(`/organizations/${props.org}/tasks/${created.id}/publish`)
        live = p.posting_status === 'published'
        outcome.warnings = p.warnings
      } catch (e) {
        outcome.publishError = (e as Error).message   // the draft is saved; its page says why it is not published
      }
    }
    outcome.offers = await offerAgain(created.id, live)
    return { id: created.id, outcome }
  })
  if (done) router.push({ name: 'task', params: { org: props.org, task: done.id }, state: { outcome: JSON.stringify(done.outcome) } })
  else showFailedStep(action.error.value)
}
const submit = () => (step.value < 3 ? next() : save(false))
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('task.new') }}</h1>
    <button v-if="last.data.value && !source" class="rg-btn rg-btn-secondary" type="button" :disabled="repeating.busy.value" data-testid="repeat-last" @click="repeatTask(last.data.value.id)">{{ t('task.repeat_last') }}</button>
  </div>
  <p v-if="repeating.error.value" class="rg-error" role="alert">{{ repeating.error.value.message }}</p>
  <p v-if="source" class="rg-banner" role="status" data-testid="repeat-banner">{{ t('task.repeat_banner', { title: source.title }) }}</p>

  <ol class="steps" :aria-label="t('task.steps')">
    <li v-for="n in STEPS" :key="n" :class="{ on: n === step, done: n < step }">
      <button type="button" :aria-current="n === step ? 'step' : undefined" @click="n > step ? jump(n) : go(n)"><b>{{ n }}</b>{{ t(`task.step.${n}`) }}</button>
    </li>
  </ol>

  <form ref="formEl" class="rg-card" novalidate @submit.prevent="submit">
    <section v-show="step === 1" data-step="1" class="rg-stack">
      <h2 tabindex="-1">{{ t('task.step.1') }}</h2>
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
        <label v-if="source?.retail_location"><input v-model="form.where" type="radio" value="store" />{{ localized(source.retail_location.name, locale) }}</label>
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
      <template v-else-if="form.where === 'point'">
        <div class="rg-field">
          <label for="tgov">{{ t('org.governorate') }}</label>
          <select id="tgov" v-model="form.governorate_code" class="rg-select">
            <option value="">{{ t('map.gov_auto') }}</option>
            <option v-for="g in govs.data.value?.data ?? []" :key="g.code" :value="g.code">{{ localized(g.name, locale) }}</option>
          </select>
        </div>
        <div>
          <p class="rg-muted" style="margin-block-start: 0">{{ t('map.hint') }}</p>
          <MapPicker v-model="form.point" :center="capital" />
          <p v-if="form.point" class="rg-muted" data-testid="point">{{ t('map.picked') }} <bdi dir="ltr" class="rg-num">{{ form.point.lat }}, {{ form.point.lng }}</bdi></p>
          <span class="rg-error" role="alert">{{ pointMissing ? t('map.required') : (err('location.lat') ?? err('location.lng')) }}</span>
        </div>
        <div class="rg-field">
          <label for="tpaste">{{ t('map.paste') }} ({{ t('common.optional') }})</label>
          <input id="tpaste" v-model="pasted" class="rg-input rg-num" dir="ltr" placeholder="33.3128, 44.4211" @change="usePasted" />
          <span class="rg-error" role="alert">{{ pasteFailed ? t('map.paste_failed') : '' }}</span>
        </div>
      </template>
      <div class="rg-field"><label for="tadr">{{ t('org.address') }}</label><input id="tadr" v-model="form.address" class="rg-input" maxlength="500" /></div>
      <div v-if="brands.data.value?.data.length" class="rg-row">
        <div class="rg-field"><label for="tbrand">{{ t('cat.brand') }} ({{ t('common.optional') }})</label>
          <select id="tbrand" v-model="form.brand_id" class="rg-select" @change="form.product_ids = []"><option value="">—</option><option v-for="b in brands.data.value?.data" :key="b.id" :value="b.id">{{ b.name }}</option></select>
        </div>
      </div>
      <fieldset v-if="brandProducts.length" class="rg-checks">
        <legend>{{ t('cat.products') }} ({{ t('common.optional') }})</legend>
        <label v-for="p in brandProducts.slice(0, 40)" :key="p.id"><input v-model="form.product_ids" type="checkbox" :value="p.id" />{{ p.name }} <span class="rg-muted" dir="ltr">{{ p.sku }}</span></label>
      </fieldset>
    </section>

    <section v-show="step === 2" data-step="2" class="rg-stack">
      <h2 tabindex="-1">{{ t('task.step.2') }}</h2>
      <div class="rg-row">
        <div class="rg-field"><label for="tdate">{{ form.repeat ? t('task.start_date') : t('task.date') }}</label><input id="tdate" v-model="form.date" type="date" class="rg-input" required /></div>
        <div class="rg-field"><label for="tstart">{{ t('task.start') }}</label><input id="tstart" v-model="form.start" type="time" class="rg-input" required /></div>
        <div class="rg-field"><label for="tend">{{ t('task.end') }}</label><input id="tend" v-model="form.end" type="time" class="rg-input" required /></div>
      </div>
      <p class="rg-muted">{{ t('task.time_hint') }} {{ nightShift ? t('task.night_shift') : '' }}</p>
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
    </section>

    <section v-show="step === 3" data-step="3" class="rg-stack">
      <h2 tabindex="-1">{{ t('task.step.3') }}</h2>
      <dl v-if="step === 3" class="rg-dl" data-testid="review">
        <dt>{{ t('task.title') }}</dt><dd>{{ form.title }}</dd>
        <dt>{{ t('task.where') }}</dt><dd>{{ placeName }} <button type="button" class="link" @click="go(1)">{{ t('task.change') }}</button></dd>
        <dt>{{ t('task.when') }}</dt>
        <dd>
          <template v-if="form.repeat">{{ repeatDays }} · <bdi dir="ltr">{{ form.start }}–{{ form.end }}</bdi></template>
          <template v-else-if="times">{{ formatDateTime(times.starts_at, locale) }} → {{ formatDateTime(times.ends_at, locale) }}</template>
          {{ ' ' }}<button type="button" class="link" @click="go(2)">{{ t('task.change') }}</button>
        </dd>
        <dt>{{ t('task.pay') }}</dt><dd>{{ money(form.pay) }} × {{ form.required_workers }}<template v-if="form.required_workers > 1"> = {{ money(form.pay * form.required_workers) }}</template></dd>
      </dl>
      <fieldset v-if="sourceWorkers.length && !form.repeat && can('applications.select')" class="rg-checks" data-testid="again">
        <legend>{{ t('task.same_workers') }}</legend>
        <label v-for="w in sourceWorkers" :key="w.id"><input v-model="againIds" type="checkbox" :value="w.id" />{{ w.name }}</label>
        <p class="rg-muted" style="width: 100%; margin: 0">{{ t('task.same_workers_hint') }}</p>
      </fieldset>
      <details class="more">
        <summary>{{ t('task.more_options') }}</summary>
        <div class="rg-stack">
          <fieldset class="rg-checks">
            <legend>{{ t('task.skills') }}</legend>
            <label v-for="s in skills.data.value?.data ?? []" :key="s.key"><input v-model="form.required_skills" type="checkbox" :value="s.key" />{{ localized(s.name, locale) }}</label>
          </fieldset>
          <div class="rg-field"><label for="texp">{{ t('task.min_experience') }}</label><input id="texp" v-model.number="form.min_experience_years" type="number" min="0" max="50" class="rg-input rg-num" /></div>
          <div class="rg-field">
            <label for="tsopt">{{ t('task.sop_template') }}</label>
            <select id="tsopt" v-model="form.sop_template_id" class="rg-select">
              <option value="">{{ t('task.no_template') }}</option>
              <option v-for="x in usableTemplates" :key="x.id" :value="x.id">{{ localized(x.name, locale) }}{{ x.scope === 'organization' ? ' ★' : '' }}</option>
            </select>
          </div>
          <fieldset v-if="usableCourses.length" class="rg-checks">
            <legend>{{ t('course.required') }}</legend>
            <label v-for="c in usableCourses" :key="c.id"><input v-model="form.required_course_ids" type="checkbox" :value="c.id" />{{ localized(c.title, locale) }}</label>
            <p class="rg-muted" style="width: 100%; margin: 0">{{ t('course.required_hint') }}</p>
          </fieldset>
          <label class="rg-row"><input v-model="form.requires_site_approval" type="checkbox" />{{ t('task.requires_site_approval') }}</label>
          <div class="rg-field"><label for="tsop">{{ t('task.sop') }}</label><textarea id="tsop" v-model="form.sop_summary" class="rg-textarea" maxlength="2000" /></div>
          <div class="rg-field"><label for="tdesc">{{ t('task.description') }}</label><textarea id="tdesc" v-model="form.description" class="rg-textarea" maxlength="5000" /></div>
        </div>
      </details>
    </section>

    <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
    <div class="rg-row actions">
      <button v-if="step > 1" class="rg-btn rg-btn-ghost" type="button" @click="go(step - 1)">{{ t('task.back') }}</button>
      <button v-if="step < 3" class="rg-btn rg-btn-primary" data-testid="next">{{ t('task.next') }}</button>
      <template v-else>
        <button class="rg-btn rg-btn-secondary" :disabled="action.busy.value">{{ t('task.save_draft') }}</button>
        <button v-if="can('tasks.publish')" class="rg-btn rg-btn-primary" type="button" :disabled="action.busy.value" @click="save(true)">{{ t('task.save_publish') }}</button>
      </template>
    </div>
  </form>
</template>

<style scoped>
.steps { list-style: none; display: flex; gap: var(--rg-space-2); margin: 0 0 var(--rg-space-4); padding: 0; }
.steps li { flex: 1; min-width: 0; }
.steps button { inline-size: 100%; block-size: 100%; display: flex; align-items: center; gap: var(--rg-space-2); padding: var(--rg-space-2); border: 0; border-block-end: 3px solid var(--rg-border); background: none;
  color: var(--rg-text-muted); font: inherit; font-size: var(--rg-font-size-small); font-weight: 700; text-align: start; cursor: pointer; }
.steps b { flex: none; inline-size: 26px; block-size: 26px; display: grid; place-items: center; border-radius: 50%; background: var(--rg-hover); }
.steps .on button, .steps .done button { border-color: var(--rg-accent-text); color: var(--rg-text); }
.steps .on b { background: var(--rg-accent); color: var(--rg-on-accent); }
.rg-stack > h2 { margin: 0; outline: none; }
.link { padding: 0; border: 0; background: none; color: var(--rg-accent-text); font: inherit; font-weight: 400; text-decoration: underline; cursor: pointer; }
.more summary { cursor: pointer; font-weight: 700; padding-block: var(--rg-space-2); }
.actions { margin-block-start: var(--rg-space-5); }
</style>
