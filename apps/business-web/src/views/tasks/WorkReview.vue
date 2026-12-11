<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import TrustPanel from '../trust/TrustPanel.vue'
import { StatePanel, StatusChip, formatDateTime, formatIQD, get, localized, post, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'

interface Field { key: string; type: string; label: Record<string, string>; category?: string; options?: { value: string; label: Record<string, string> }[]; items?: { value: string; label: Record<string, string> }[] }
interface Evidence { id: string; category: string; form_field_key: string | null; url: string; captured_at: string | null; received_at: string }
interface Extension { id: string; status: string; requested_by: string; additional_minutes: number; additional_pay_iqd: number; new_total_iqd: number }
interface WorkView {
  id: string
  status: string
  task: { id: string; title: string; requires_site_approval: boolean }
  execution_status: string
  review_status: string
  review_version: number
  review_due_at: string | null
  correction_rounds: number
  sop: { sections: { key: string; title: Record<string, string>; fields: Field[] }[] } | null
  answers: Record<string, unknown>
  evidence: Evidence[]
  timeline: Record<string, string | null>
  extensions: Extension[]
  worker: { id: string; name: string; phone: string | null }
  attendance: { kind: string; method: string; distance_m: number | null; accuracy_m: number | null; within_geofence: boolean | null; server_time: string; exception_reason: string | null }[]
  risk_signals: { kind: string; severity: string }[]
  alerts: { rule_key: string; severity: string; message: Record<string, string> | null }[]
  reviews: { action: string; note: string | null; items: string[] | null; round: number; at: string }[]
}

const props = defineProps<{ org: string; task: string; assignment: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const base = computed(() => `/organizations/${props.org}/tasks/${props.task}/assignments/${props.assignment}`)
const res = useResource(() => get<WorkView>(base.value))
const w = computed(() => res.data.value)
const action = useAction()
const dialog = ref<HTMLDialogElement>()
const decision = reactive({ kind: '' as '' | 'correct' | 'reject' | 'supervisor' | 'extend', reason: '', items: [] as string[], minutes: 60, pay: 0 })

const fields = computed(() => (w.value?.sop?.sections ?? []).flatMap((s) => s.fields))
const photosFor = (key: string, category?: string) => (w.value?.evidence ?? []).filter((e) => e.form_field_key === key || (!e.form_field_key && e.category === category))
const unassigned = computed(() => (w.value?.evidence ?? []).filter((e) => !fields.value.some((f) => f.type === 'photo' && (f.key === e.form_field_key || (!e.form_field_key && f.category === e.category)))))
const pendingExtension = computed(() => w.value?.extensions.find((e) => e.status === 'pending'))

function answer(f: Field): string {
  const v = w.value?.answers[f.key]
  if (v === undefined || v === null || v === '') return '—'
  if (typeof v === 'boolean') return t(v ? 'common.yes' : 'common.no')
  const label = (val: unknown) => localized([...(f.options ?? []), ...(f.items ?? [])].find((o) => o.value === val)?.label, locale.value) || String(val)
  return Array.isArray(v) ? v.map(label).join('، ') : f.options ? label(v) : f.type === 'currency' ? formatIQD(Number(v), locale.value) : String(v)
}

async function run(path: string, body: object = {}, notice?: string) {
  const r = await action.run(() => post(`${base.value}${path}`, body), notice)
  if (r) {
    dialog.value?.close()
    await res.reload()
  }
}
const approve = () => run('/approve', { review_version: w.value!.review_version }, t('work.approved'))
function open(kind: typeof decision.kind) {
  Object.assign(decision, { kind, reason: '', items: [], minutes: 60, pay: 0 })
  dialog.value?.showModal()
}
function confirmDialog() {
  const v = w.value!.review_version
  if (decision.kind === 'correct') return run('/request-correction', { review_version: v, items: decision.items, reason: decision.reason }, t('work.correction_sent'))
  if (decision.kind === 'reject') return run('/reject', { review_version: v, reason: decision.reason }, t('work.rejected'))
  if (decision.kind === 'supervisor') return run('/supervisor-check-in', { reason: decision.reason }, t('work.arrival_recorded'))
  return run('/extensions', { additional_minutes: decision.minutes, additional_pay_iqd: decision.pay }, t('work.extension_sent'))
}
</script>

<template>
  <StatePanel :loading="res.loading.value && !w" :error="res.error.value" :empty="false" @retry="res.reload">
    <template v-if="w">
      <p><RouterLink :to="{ name: 'task', params: { org, task } }">← {{ w.task.title }}</RouterLink></p>
      <div class="rg-toolbar">
        <h1>{{ w.worker.name }}</h1>
        <div class="rg-row"><StatusChip :status="w.execution_status" /><StatusChip :status="w.review_status" /></div>
      </div>
      <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>

      <div class="rg-row" style="flex-wrap: wrap">
        <template v-if="w.review_status === 'under_review' && can('work.review')">
          <button class="rg-btn rg-btn-primary" :disabled="action.busy.value" @click="approve">{{ t('work.approve') }}</button>
          <button class="rg-btn rg-btn-secondary" @click="open('correct')">{{ t('work.request_correction') }}</button>
          <button class="rg-btn rg-btn-secondary" @click="open('reject')">{{ t('work.reject') }}</button>
        </template>
        <button v-if="w.execution_status === 'start_approval_pending' && can('attendance.site_approve')" class="rg-btn rg-btn-primary" :disabled="action.busy.value" @click="run('/site-approval', {}, t('work.start_approved'))">{{ t('work.approve_start') }}</button>
        <button v-if="w.execution_status === 'booked' && can('attendance.exception_approve')" class="rg-btn rg-btn-secondary" @click="open('supervisor')">{{ t('work.record_arrival') }}</button>
        <template v-if="w.execution_status === 'no_show' && w.status === 'active' && can('attendance.exception_approve')">
          <button class="rg-btn rg-btn-primary" @click="run('/no-show', { confirm: true }, t('work.no_show_confirmed'))">{{ t('work.confirm_no_show') }}</button>
          <button class="rg-btn rg-btn-secondary" @click="run('/no-show', { confirm: false }, t('work.no_show_reversed'))">{{ t('work.reverse_no_show') }}</button>
        </template>
        <button v-if="['arrived', 'start_approval_pending', 'in_progress'].includes(w.execution_status) && !pendingExtension && can('extensions.approve')" class="rg-btn rg-btn-secondary" @click="open('extend')">{{ t('work.propose_extension') }}</button>
      </div>
      <p v-if="w.review_status === 'under_review' && w.review_due_at" class="rg-muted">{{ t('work.auto_approve_at') }} {{ formatDateTime(w.review_due_at, locale) }}</p>

      <section v-if="pendingExtension" class="rg-card rg-section">
        <h2>{{ t('work.extension') }}</h2>
        <p>+{{ pendingExtension.additional_minutes }} {{ t('work.minutes') }} · +{{ formatIQD(pendingExtension.additional_pay_iqd, locale) }} · {{ t('work.new_total') }} {{ formatIQD(pendingExtension.new_total_iqd, locale) }}</p>
        <div v-if="pendingExtension.requested_by === 'worker' && can('extensions.approve')" class="rg-row">
          <button class="rg-btn rg-btn-primary" @click="run(`/extensions/${pendingExtension.id}/decision`, { accept: true })">{{ t('work.accept') }}</button>
          <button class="rg-btn rg-btn-secondary" @click="run(`/extensions/${pendingExtension.id}/decision`, { accept: false })">{{ t('work.decline') }}</button>
        </div>
        <p v-else class="rg-muted">{{ t('work.waiting_worker') }}</p>
      </section>

      <section v-if="w.risk_signals.length || w.alerts.length" class="rg-section">
        <h2>{{ t('work.attention') }}</h2>
        <ul class="rg-list">
          <li v-for="(s, i) in w.risk_signals" :key="'r' + i"><span :class="['rg-chip', s.severity === 'high' ? 'rg-chip-danger' : 'rg-chip-warning']">{{ t(`risk.${s.kind}`) }}</span></li>
          <li v-for="a in w.alerts" :key="a.rule_key"><span :class="['rg-chip', a.severity === 'high' ? 'rg-chip-danger' : 'rg-chip-warning']">{{ t('work.alert') }}: {{ a.message ? localized(a.message, locale) : a.rule_key }}</span></li>
        </ul>
        <p class="rg-muted">{{ t('work.signals_hint') }}</p>
      </section>

      <section class="rg-section">
        <h2>{{ t('work.answers') }}</h2>
        <template v-if="w.sop">
          <div v-for="s in w.sop.sections" :key="s.key" class="rg-card rg-section">
            <h3>{{ localized(s.title, locale) }}</h3>
            <dl class="rg-dl">
              <template v-for="f in s.fields" :key="f.key">
                <dt>{{ localized(f.label, locale) }}</dt>
                <dd v-if="f.type !== 'photo'">{{ answer(f) }}</dd>
                <dd v-else class="rg-photos">
                  <a v-for="p in photosFor(f.key, f.category)" :key="p.id" :href="p.url" target="_blank" rel="noopener"><img :src="p.url" :alt="localized(f.label, locale)" loading="lazy" /></a>
                  <span v-if="!photosFor(f.key, f.category).length">—</span>
                </dd>
              </template>
            </dl>
          </div>
        </template>
        <p v-else>{{ (w.answers as Record<string, string>).notes ?? '—' }}</p>
        <div v-if="unassigned.length" class="rg-photos">
          <a v-for="p in unassigned" :key="p.id" :href="p.url" target="_blank" rel="noopener"><img :src="p.url" :alt="t(`work.photo.${p.category}`)" loading="lazy" /></a>
        </div>
      </section>

      <section class="rg-section">
        <h2>{{ t('work.timeline') }}</h2>
        <dl class="rg-dl">
          <template v-for="(v, k) in w.timeline" :key="k">
            <template v-if="v"><dt>{{ t(`work.time.${k}`) }}</dt><dd>{{ formatDateTime(v, locale) }}</dd></template>
          </template>
        </dl>
        <table v-if="w.attendance.length" class="rg-table">
          <thead><tr><th>{{ t('work.event') }}</th><th>{{ t('work.method') }}</th><th>{{ t('work.distance') }}</th><th>{{ t('work.when') }}</th></tr></thead>
          <tbody>
            <tr v-for="(e, i) in w.attendance" :key="i">
              <td :data-label="t('work.event')">{{ t(`work.kind.${e.kind}`) }}</td>
              <td :data-label="t('work.method')">{{ t(`work.method.${e.method}`) }}<template v-if="e.exception_reason"> — {{ e.exception_reason }}</template></td>
              <td :data-label="t('work.distance')" class="rg-num">{{ e.distance_m !== null ? `${e.distance_m} م ± ${e.accuracy_m}` : '—' }}</td>
              <td :data-label="t('work.when')">{{ formatDateTime(e.server_time, locale) }}</td>
            </tr>
          </tbody>
        </table>
        <ul v-if="w.reviews.length" class="rg-list">
          <li v-for="(r, i) in w.reviews" :key="i">{{ t(`work.action.${r.action}`) }} · {{ formatDateTime(r.at, locale) }}<template v-if="r.note"> — {{ r.note }}</template></li>
        </ul>
      </section>

      <TrustPanel :org="org" :task="task" :assignment="assignment" :worker="w.worker.id" :approved="w.review_status === 'approved'" />

      <dialog ref="dialog" class="rg-dialog" aria-labelledby="decision-title">
        <form @submit.prevent="confirmDialog">
          <h2 id="decision-title">{{ t(`work.dialog.${decision.kind}`) }}</h2>
          <fieldset v-if="decision.kind === 'correct'" class="rg-checks">
            <legend>{{ t('work.what_to_fix') }}</legend>
            <label v-for="f in fields" :key="f.key"><input v-model="decision.items" type="checkbox" :value="f.key" />{{ localized(f.label, locale) }}</label>
            <label v-if="!fields.length"><input v-model="decision.items" type="checkbox" value="after_photos" />{{ t('work.photo.after') }}</label>
          </fieldset>
          <template v-if="decision.kind === 'extend'">
            <div class="rg-row">
              <div class="rg-field"><label for="xm">{{ t('work.extra_minutes') }}</label><input id="xm" v-model.number="decision.minutes" type="number" min="15" max="480" step="15" class="rg-input rg-num" required /></div>
              <div class="rg-field"><label for="xp">{{ t('work.extra_pay') }}</label><input id="xp" v-model.number="decision.pay" type="number" min="0" step="250" class="rg-input rg-num" required /></div>
            </div>
            <p class="rg-muted">{{ t('work.extension_hint') }}</p>
          </template>
          <div v-else class="rg-field"><label for="dreason">{{ t('common.reason') }}</label><textarea id="dreason" v-model="decision.reason" class="rg-textarea" required minlength="5" /></div>
          <div class="rg-row">
            <button class="rg-btn rg-btn-primary" :disabled="action.busy.value || (decision.kind === 'correct' && !decision.items.length)">{{ t('common.confirm') }}</button>
            <button class="rg-btn rg-btn-secondary" type="button" @click="dialog?.close()">{{ t('common.cancel') }}</button>
          </div>
        </form>
      </dialog>
    </template>
  </StatePanel>
</template>

<style scoped>
.rg-photos { display: flex; flex-wrap: wrap; gap: 8px; }
.rg-photos img { width: 120px; height: 90px; object-fit: cover; border-radius: 8px; border: 1px solid var(--rg-border); }
</style>
