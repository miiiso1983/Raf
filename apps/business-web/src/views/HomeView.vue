<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted } from 'vue'
import { NavIcon, StatePanel, formatDate, formatDateTime, formatIQD, formatTime, get, localized, useI18n, useResource, useSession } from '@rafgo/web-core'

type State = 'no_show' | 'late' | 'awaiting_site_approval' | 'on_site' | 'upcoming' | 'submitted' | 'no_show_confirmed'
interface Row {
  assignment_id: string; task_id: string; title: string; state: State; starts_at: string; ends_at: string; arrived_at: string | null; late_minutes: number | null
  place: Record<string, string> | null; address: string | null; worker: { name: string; phone: string | null }
}
interface Today {
  date: string
  generated_at: string
  tasks: { total: number; open_slots: number }
  attendance: { total: number; arrived: number; late: number; no_show: number; upcoming: number; awaiting_site_approval: number; data: Row[] }
  review: { total: number; data: { assignment_id: string; task_id: string; title: string; worker: string; submitted_at: string | null; review_due_at: string | null }[] } | null
  overdue_payments: { count: number; amount_iqd: number; oldest_due_at: string | null } | null
}

const REFRESH_MS = 60_000
const TONE: Record<State, string> = { no_show: 'danger', late: 'warning', awaiting_site_approval: 'warning', on_site: 'success', upcoming: 'info', submitted: 'success', no_show_confirmed: 'danger' }

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can, activeContext } = useSession()
const res = useResource(() => get<Today>(`/organizations/${props.org}/today`))
const d = computed(() => res.data.value)
const unverified = computed(() => !!activeContext.value && activeContext.value.verification_status !== 'verified')

/** The page stays open on a desk all day: refresh every minute while it is visible, and at once when it comes back. */
let timer: ReturnType<typeof setInterval> | undefined
const refresh = () => { if (!document.hidden && !res.loading.value) void res.reload() }
onMounted(() => {
  timer = setInterval(refresh, REFRESH_MS)
  document.addEventListener('visibilitychange', refresh)
})
onBeforeUnmount(() => {
  clearInterval(timer)
  document.removeEventListener('visibilitychange', refresh)
})

const place = (r: Row) => localized(r.place, locale.value) || r.address || ''
const duration = (m: number) => (m < 60 ? t('home.minutes', { n: m }) : t('home.hours', { h: Math.floor(m / 60), m: m % 60 }))
/** No-shows of earlier days stay listed until decided, so their date is shown. */
const otherDay = (r: Row) => d.value && formatDate(r.starts_at, locale.value) !== formatDate(d.value.generated_at, locale.value)
</script>

<template>
  <StatePanel :loading="res.loading.value && !d" :error="d ? null : res.error.value" @retry="res.reload">
    <template v-if="d">
      <div class="rg-toolbar">
        <div>
          <h1>{{ t('home.title') }}</h1>
          <p class="rg-muted sub">{{ formatDate(d.generated_at, locale) }} · {{ t('home.updated', { time: formatTime(d.generated_at, locale) }) }}</p>
        </div>
        <div class="rg-row">
          <button class="rg-btn rg-btn-secondary" :disabled="res.loading.value" @click="res.reload">{{ t('home.refresh') }}</button>
          <RouterLink v-if="can('tasks.create_draft')" class="rg-btn rg-btn-primary" :to="{ name: 'task-new', params: { org } }">{{ t('task.new') }}</RouterLink>
        </div>
      </div>
      <p v-if="res.error.value" class="rg-banner rg-banner-warning" role="status">{{ t('home.stale') }}</p>
      <p v-if="unverified" class="rg-banner rg-banner-warning" data-testid="home-verify">{{ t('home.verify') }} <RouterLink :to="{ name: 'company', params: { org } }">{{ t('home.verify_open') }}</RouterLink></p>

      <div class="kpis">
        <div class="rg-card"><div class="rg-muted">{{ t('home.arrived') }}</div><div class="rg-kpi rg-num" data-testid="home-arrived">{{ d.attendance.arrived }}</div><div class="rg-muted">{{ t('home.arrived_of', { n: d.attendance.total }) }}</div></div>
        <div class="rg-card"><div class="rg-muted">{{ t('home.late') }}</div><div :class="['rg-kpi rg-num', { warn: d.attendance.late }]" data-testid="home-late">{{ d.attendance.late }}</div><div :class="d.attendance.no_show ? 'bad' : 'rg-muted'">{{ t('home.no_shows', { n: d.attendance.no_show }) }}</div></div>
        <div v-if="d.review" class="rg-card"><div class="rg-muted">{{ t('home.review') }}</div><div class="rg-kpi rg-num" data-testid="home-review">{{ d.review.total }}</div><div class="rg-muted">{{ d.review.data[0]?.review_due_at ? t('home.review_oldest', { time: formatDateTime(d.review.data[0].review_due_at, locale) }) : d.review.total ? '' : t('home.review_none') }}</div></div>
        <component :is="d.overdue_payments.count ? 'RouterLink' : 'div'" v-if="d.overdue_payments" class="rg-card" v-bind="d.overdue_payments.count ? { to: { name: 'receivables', params: { org }, query: { filter: 'overdue' } } } : {}">
          <div class="rg-muted">{{ t('home.overdue') }}</div>
          <div :class="['rg-kpi rg-num', { bad: d.overdue_payments.count }]" data-testid="home-overdue">{{ formatIQD(d.overdue_payments.amount_iqd, locale) }}</div>
          <div class="rg-muted">{{ d.overdue_payments.count ? t('home.overdue_count', { n: d.overdue_payments.count }) : t('home.overdue_none') }}</div>
        </component>
      </div>

      <p v-if="d.tasks.open_slots" class="rg-banner rg-banner-warning open" data-testid="home-open-slots">{{ t('home.open_slots', { n: d.tasks.open_slots }) }} <RouterLink :to="{ name: 'tasks', params: { org } }">{{ t('home.see_tasks') }}</RouterLink></p>

      <section class="rg-section">
        <h2>{{ t('home.attendance') }}</h2>
        <StatePanel :empty="!d.attendance.data.length" :empty-text="t('home.none_today')">
          <table class="rg-table" data-testid="home-attendance">
            <thead><tr><th>{{ t('home.worker') }}</th><th>{{ t('home.task') }}</th><th>{{ t('home.time') }}</th><th>{{ t('common.status') }}</th><th></th></tr></thead>
            <tbody>
              <tr v-for="r in d.attendance.data" :key="r.assignment_id">
                <td :data-label="t('home.worker')"><div><strong>{{ r.worker.name }}</strong><a v-if="r.worker.phone" class="line" dir="ltr" :href="`tel:${r.worker.phone}`">{{ r.worker.phone }}</a></div></td>
                <td :data-label="t('home.task')"><div>{{ r.title }}<span v-if="place(r)" class="line rg-muted">{{ place(r) }}</span></div></td>
                <td :data-label="t('home.time')" class="rg-num"><div>{{ formatTime(r.starts_at, locale) }} – {{ formatTime(r.ends_at, locale) }}<span v-if="otherDay(r)" class="line rg-muted">{{ formatDate(r.starts_at, locale) }}</span></div></td>
                <td :data-label="t('common.status')">
                  <div>
                    <span :class="['rg-chip', `rg-chip-${TONE[r.state]}`]">{{ t(`home.state.${r.state}`) }}</span>
                    <span v-if="r.arrived_at || r.late_minutes" class="line rg-muted rg-num">
                      <template v-if="r.arrived_at">{{ t('home.arrived_at', { time: formatTime(r.arrived_at, locale) }) }}</template><template v-if="r.arrived_at && r.late_minutes"> · </template><template v-if="r.late_minutes">{{ t('home.late_by', { d: duration(r.late_minutes) }) }}</template>
                    </span>
                  </div>
                </td>
                <td><RouterLink class="rg-btn rg-btn-secondary" :aria-label="`${t('home.open')}: ${r.worker.name}`" :to="{ name: 'work', params: { org, task: r.task_id, assignment: r.assignment_id } }">{{ t('home.open') }}</RouterLink></td>
              </tr>
            </tbody>
          </table>
          <p v-if="d.attendance.total > d.attendance.data.length" class="rg-muted">{{ t('home.more', { shown: d.attendance.data.length, total: d.attendance.total }) }}</p>
        </StatePanel>
      </section>

      <section v-if="d.review?.total" class="rg-section">
        <h2>{{ t('home.review_queue') }}</h2>
        <table class="rg-table" data-testid="home-review-list">
          <thead><tr><th>{{ t('home.worker') }}</th><th>{{ t('task.title') }}</th><th>{{ t('home.submitted_at') }}</th><th>{{ t('home.review_due') }}</th><th></th></tr></thead>
          <tbody>
            <tr v-for="r in d.review.data" :key="r.assignment_id">
              <td :data-label="t('home.worker')"><strong>{{ r.worker }}</strong></td>
              <td :data-label="t('task.title')">{{ r.title }}</td>
              <td :data-label="t('home.submitted_at')" class="rg-num">{{ formatDateTime(r.submitted_at, locale) }}</td>
              <td :data-label="t('home.review_due')" class="rg-num">{{ formatDateTime(r.review_due_at, locale) }}</td>
              <td><RouterLink class="rg-btn rg-btn-primary" :aria-label="`${t('home.review_open')}: ${r.worker}`" :to="{ name: 'work', params: { org, task: r.task_id, assignment: r.assignment_id } }">{{ t('home.review_open') }}</RouterLink></td>
            </tr>
          </tbody>
        </table>
        <p v-if="d.review.total > d.review.data.length" class="rg-muted">{{ t('home.review_more', { shown: d.review.data.length, total: d.review.total }) }}</p>
      </section>
    </template>
  </StatePanel>
</template>

<style scoped>
.sub { margin: var(--rg-space-1) 0 0; }
.kpis { display: grid; gap: var(--rg-space-4); grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); }
.kpis .rg-card { padding: var(--rg-space-5); color: inherit; text-decoration: none; }
.kpis .rg-kpi { white-space: nowrap; }
a.rg-card:hover { border-color: var(--rg-accent-text); }
.warn { color: var(--rg-warning); }
.bad { color: var(--rg-danger); }
.open { margin-block: var(--rg-space-4) 0; }
.line { display: block; font-size: var(--rg-font-size-caption); }
a.line { width: fit-content; }
@media (max-width: 767px) {
  .kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: var(--rg-space-3); }
  .kpis .rg-card { padding: var(--rg-space-4); }
  .kpis .rg-kpi { font-size: 1.35rem; }
  .rg-table td > div { text-align: end; }
  a.line { margin-inline-start: auto; }
}
</style>
