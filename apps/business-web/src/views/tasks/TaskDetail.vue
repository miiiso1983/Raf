<script setup lang="ts">
import { computed, ref } from 'vue'
import QRCode from 'qrcode'
import { useRouter } from 'vue-router'
import { StatePanel, StatusChip, formatDateTime, formatIQD, get, localized, post, put, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'
import { OPEN_STATES, type TaskFull, type WorkerPublic } from './types'

interface Waiting { worker: WorkerPublic; status: string; position: number | null; joined_at: string; offer_expires_at: string | null }
interface Applicant { id: string; status: string; note: string | null; match_score: number; worker: WorkerPublic }

const props = defineProps<{ org: string; task: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const router = useRouter()
const base = computed(() => `/organizations/${props.org}/tasks/${props.task}`)
const res = useResource(() => get<TaskFull>(base.value))
const applicants = useResource(() => get<{ data: Applicant[] }>(`${base.value}/applications`), false)
const waitlist = useResource(() => get<{ data: Waiting[] }>(`${base.value}/waitlist`), false)
const favorites = useResource(() => get<{ data: WorkerPublic[] }>(`/organizations/${props.org}/favorites`), false)
const action = useAction()
const warnings = ref<string[]>([])
const cancelDialog = ref<HTMLDialogElement>()
const qrDialog = ref<HTMLDialogElement>()
const qrImage = ref('')
const qrLeft = ref(0)
let qrTimer: ReturnType<typeof setInterval> | undefined
/** Site screen: the code rotates every 30 s, so a photo of it is useless after a minute (REQ-ATT-004). */
async function refreshQr() {
  const r = await get<{ token: string; expires_in: number }>(`${base.value}/check-in-qr`)
  qrImage.value = await QRCode.toDataURL(r.token, { width: 280, margin: 1 })
  qrLeft.value = r.expires_in
}
async function showQr() {
  await refreshQr()
  qrDialog.value?.showModal()
  qrTimer = setInterval(() => (--qrLeft.value <= 0 ? void refreshQr() : undefined), 1000)
}
function closeQr() {
  clearInterval(qrTimer)
  qrDialog.value?.close()
}
const cancelReason = ref('')
const offerWorker = ref('')
const key = () => ({ 'Idempotency-Key': crypto.randomUUID() })

const task = computed(() => res.data.value)
const open = computed(() => !!task.value && OPEN_STATES.includes(task.value.posting_status))
if (can('applications.select')) {
  void applicants.reload()
  void waitlist.reload()
}
if (can('favorites.manage')) void favorites.reload()

async function refresh(r: unknown) {
  if (r) {
    await res.reload()
    if (can('applications.select')) {
      void applicants.reload()
      void waitlist.reload()
    }
  }
}
async function publish() {
  const r = await action.run(() => post<TaskFull>(`${base.value}/publish`), (x) => t(x.approval && x.posting_status === 'internal_approval_pending' ? 'apr.sent_for_approval' : 'task.published'))
  warnings.value = r?.warnings ?? []
  await refresh(r)
}
async function cancel() {
  const r = await action.run(() => post(`${base.value}/cancel`, { reason: cancelReason.value }), t('task.cancelled'))
  cancelDialog.value?.close()
  await refresh(r)
}
async function duplicate() {
  const r = await action.run(() => post<TaskFull>(`${base.value}/duplicate`, {}, key()))
  if (r) router.push({ name: 'task', params: { org: props.org, task: r.id } })
}
const select = async (a: Applicant) => refresh(await action.run(() => post(`${base.value}/applications/${a.id}/select`, {}, key()), t('task.offer_sent')))
const reject = async (a: Applicant) => refresh(await action.run(() => post(`${base.value}/applications/${a.id}/reject`)))
const revoke = async (id: string) => refresh(await action.run(() => post(`${base.value}/offers/${id}/revoke`)))
const offer = async () => refresh(await action.run(() => post(`${base.value}/offers`, { worker_id: offerWorker.value }, key()), t('task.offer_sent')))
const favorite = async (workerId: string) => {
  await action.run(() => put(`/organizations/${props.org}/favorites/${workerId}`, {}), t('task.favorite_added'))
  void favorites.reload()
}
</script>

<template>
  <StatePanel :loading="res.loading.value && !task" :error="res.error.value" :empty="false" @retry="res.reload">
    <template v-if="task">
      <div class="rg-toolbar">
        <h1>{{ task.title }} <StatusChip :status="task.posting_status" /></h1>
        <div class="rg-row">
          <button v-if="task.posting_status === 'draft' && can('tasks.publish')" class="rg-btn rg-btn-primary" :disabled="action.busy.value" @click="publish">{{ t('task.publish') }}</button>
          <button v-if="can('tasks.create_draft')" class="rg-btn rg-btn-secondary" :disabled="action.busy.value" @click="duplicate">{{ t('task.duplicate') }}</button>
          <button v-if="['published', 'filled', 'in_execution'].includes(task.posting_status) && task.booked_count && can('attendance.site_approve')" class="rg-btn rg-btn-secondary" @click="showQr">{{ t('work.show_qr') }}</button>
          <button v-if="open && can('tasks.cancel')" class="rg-btn rg-btn-secondary" @click="cancelDialog?.showModal()">{{ t('task.cancel') }}</button>
        </div>
      </div>
      <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <p v-for="w in warnings" :key="w" class="rg-banner" role="status">{{ t(`task.warning.${w}`) }}</p>
      <p v-if="task.approval && ['pending', 'returned', 'rejected', 'expired'].includes(task.approval.status)" class="rg-banner" role="status" data-testid="approval-banner">
        {{ t(`apr.task_banner.${task.approval.status}`) }}<template v-if="task.approval.reason"> — {{ task.approval.reason }}</template>
        <RouterLink :to="{ name: 'approval', params: { org, approval: task.approval.id } }">{{ t('apr.view_request') }}</RouterLink>
      </p>

      <section class="rg-card">
        <dl class="rg-dl">
          <dt>{{ t('task.when') }}</dt><dd>{{ formatDateTime(task.starts_at, locale) }} → {{ formatDateTime(task.ends_at, locale) }}</dd>
          <dt>{{ t('org.address') }}</dt><dd>{{ task.address ?? task.governorate_code }}</dd>
          <template v-if="task.brand"><dt>{{ t('cat.brand') }}</dt><dd>{{ task.brand.name }}</dd></template>
          <template v-if="task.products?.length"><dt>{{ t('cat.products') }}</dt><dd>{{ task.products.map((p) => `${p.name} (${p.sku})`).join('، ') }}</dd></template>
          <dt>{{ t('task.workers') }}</dt><dd class="rg-num">{{ task.booked_count }} / {{ task.required_workers }}</dd>
          <dt>{{ t('task.pay_per_worker') }}</dt><dd>{{ formatIQD(task.pay_per_worker_iqd, locale) }}</dd>
          <dt>{{ t('task.method') }}</dt><dd>{{ t(`task.method.${task.assignment_method}`) }}</dd>
          <dt>{{ t('task.payment_term') }}</dt><dd>{{ t(`task.payment_term.${task.payment_term}`) }}<template v-if="task.payment_term_days"> ({{ task.payment_term_days }})</template></dd>
          <template v-if="task.sop_summary"><dt>{{ t('task.sop') }}</dt><dd>{{ task.sop_summary }}</dd></template>
          <template v-if="task.sop_template"><dt>{{ t('task.sop_template') }}</dt><dd>{{ localized(task.sop_template.name, locale) }} (v{{ task.sop_template.version }})</dd></template>
          <template v-if="task.cancel_reason"><dt>{{ t('common.reason') }}</dt><dd>{{ task.cancel_reason }}</dd></template>
        </dl>
        <p class="rg-muted">{{ t('task.money_note') }}</p>
      </section>

      <section class="rg-section">
        <h2>{{ t('task.booked_workers') }}</h2>
        <p class="rg-row"><StatusChip v-for="s in task.slots" :key="s.id" :status="s.status" /></p>
        <StatePanel :loading="false" :error="null" :empty="!task.assignments.length">
          <table class="rg-table">
            <thead><tr><th>{{ t('common.name') }}</th><th>{{ t('member.phone') }}</th><th>{{ t('common.status') }}</th><th>{{ t('work.progress') }}</th><th>{{ t('common.actions') }}</th></tr></thead>
            <tbody>
              <tr v-for="a in task.assignments" :key="a.id">
                <td :data-label="t('common.name')">{{ a.worker.name }}</td>
                <td :data-label="t('member.phone')" dir="ltr">{{ a.worker.phone ?? '—' }}</td>
                <td :data-label="t('common.status')"><StatusChip :status="a.status" /></td>
                <td :data-label="t('work.progress')">
                  <StatusChip v-if="a.execution_status" :status="a.execution_status" />
                  <StatusChip v-if="a.review_status && a.review_status !== 'not_submitted'" :status="a.review_status" />
                </td>
                <td :data-label="t('common.actions')" class="rg-row">
                  <RouterLink v-if="a.execution_status" class="rg-btn rg-btn-secondary" :to="{ name: 'work', params: { org, task: task.id, assignment: a.id } }">{{ t('work.open') }}</RouterLink>
                  <button v-if="can('favorites.manage') && !favorites.data.value?.data.some((f) => f.id === a.worker.id)" class="rg-btn rg-btn-secondary" @click="favorite(a.worker.id)">☆ {{ t('task.add_favorite') }}</button>
                </td>
              </tr>
            </tbody>
          </table>
        </StatePanel>
      </section>

      <section v-if="task.pending_offers.length" class="rg-section">
        <h2>{{ t('task.pending_offers') }}</h2>
        <ul class="rg-list">
          <li v-for="o in task.pending_offers" :key="o.id" class="rg-row">
            {{ o.worker.name }} · {{ t('task.expires') }} {{ formatDateTime(o.expires_at, locale) }}
            <button class="rg-btn rg-btn-secondary" @click="revoke(o.id)">{{ t('task.revoke') }}</button>
          </li>
        </ul>
      </section>

      <section v-if="task.assignment_method === 'application' && can('applications.select')" class="rg-section">
        <h2>{{ t('task.applicants') }}</h2>
        <StatePanel :loading="applicants.loading.value" :error="applicants.error.value" :empty="!applicants.data.value?.data.length" @retry="applicants.reload">
          <table class="rg-table">
            <thead><tr><th>{{ t('common.name') }}</th><th>{{ t('task.match') }}</th><th>{{ t('task.rating') }}</th><th>{{ t('task.experience') }}</th><th>{{ t('common.actions') }}</th></tr></thead>
            <tbody>
              <tr v-for="a in applicants.data.value?.data" :key="a.id">
                <td :data-label="t('common.name')">{{ a.worker.name }} <span v-if="a.worker.is_new" class="rg-chip rg-chip-info">{{ t('task.new_worker') }}</span></td>
                <td :data-label="t('task.match')" class="rg-num">{{ Math.round(a.match_score * 100) }}%</td>
                <td :data-label="t('task.rating')" class="rg-num">{{ a.worker.rating_avg ?? '—' }} ({{ a.worker.rating_count }})</td>
                <td :data-label="t('task.experience')" class="rg-num">{{ a.worker.experience_years }}</td>
                <td :data-label="t('common.actions')" class="rg-row">
                  <template v-if="a.status === 'submitted' && open">
                    <button class="rg-btn rg-btn-primary" :disabled="action.busy.value" @click="select(a)">{{ t('task.select') }}</button>
                    <button class="rg-btn rg-btn-secondary" :disabled="action.busy.value" @click="reject(a)">{{ t('task.reject') }}</button>
                  </template>
                  <StatusChip v-else :status="a.status" />
                </td>
              </tr>
            </tbody>
          </table>
        </StatePanel>
      </section>

      <section v-if="can('applications.select') && (waitlist.error.value || waitlist.data.value?.data.length)" class="rg-section" data-testid="waitlist">
        <h2>{{ t('wait.title') }}</h2>
        <p class="rg-muted">{{ t('wait.hint') }}</p>
        <StatePanel :loading="waitlist.loading.value && !waitlist.data.value" :error="waitlist.error.value" :empty="false" @retry="waitlist.reload">
          <table class="rg-table">
            <thead><tr><th>{{ t('wait.position') }}</th><th>{{ t('common.name') }}</th><th>{{ t('task.rating') }}</th><th>{{ t('wait.joined') }}</th><th>{{ t('common.status') }}</th></tr></thead>
            <tbody>
              <tr v-for="x in waitlist.data.value?.data" :key="x.worker.id">
                <td :data-label="t('wait.position')" class="rg-num">{{ x.position ?? '—' }}</td>
                <td :data-label="t('common.name')">{{ x.worker.name }} <span v-if="x.worker.is_new" class="rg-chip rg-chip-info">{{ t('task.new_worker') }}</span></td>
                <td :data-label="t('task.rating')" class="rg-num">{{ x.worker.rating_avg ?? '—' }} ({{ x.worker.rating_count }})</td>
                <td :data-label="t('wait.joined')">{{ formatDateTime(x.joined_at, locale) }}</td>
                <td :data-label="t('common.status')"><StatusChip :status="x.status" :label="t(`wait.status.${x.status}`)" /><div v-if="x.status === 'offered' && x.offer_expires_at" class="rg-muted">{{ t('task.expires') }} {{ formatDateTime(x.offer_expires_at, locale) }}</div></td>
              </tr>
            </tbody>
          </table>
        </StatePanel>
      </section>

      <section v-if="open && task.posting_status !== 'draft' && can('applications.select') && favorites.data.value?.data.length" class="rg-section">
        <h2>{{ t('task.direct_offer') }}</h2>
        <form class="rg-row" @submit.prevent="offer">
          <label class="rg-sr-only" for="ofw">{{ t('nav.favorites') }}</label>
          <select id="ofw" v-model="offerWorker" class="rg-select" required>
            <option value="" disabled>—</option>
            <option v-for="f in favorites.data.value?.data" :key="f.id" :value="f.id">{{ f.name }}</option>
          </select>
          <button class="rg-btn rg-btn-primary" :disabled="action.busy.value">{{ t('task.send_offer') }}</button>
        </form>
      </section>

      <dialog ref="qrDialog" class="rg-dialog" aria-labelledby="qr-title" @cancel="closeQr">
        <h2 id="qr-title">{{ t('work.show_qr') }}</h2>
        <img :src="qrImage" :alt="t('work.qr_alt')" width="280" height="280" />
        <p class="rg-muted">{{ t('work.qr_hint') }} ({{ qrLeft }})</p>
        <button class="rg-btn rg-btn-secondary" type="button" @click="closeQr">{{ t('common.cancel') }}</button>
      </dialog>

      <dialog ref="cancelDialog" class="rg-dialog" aria-labelledby="cancel-title">
        <form @submit.prevent="cancel">
          <h2 id="cancel-title">{{ t('task.cancel') }}</h2>
          <p v-if="task.booked_count" class="rg-banner">{{ t('task.cancel_booked_warning') }}</p>
          <div class="rg-field"><label for="creason">{{ t('common.reason') }}</label><textarea id="creason" v-model="cancelReason" class="rg-textarea" required minlength="3" /></div>
          <div class="rg-row">
            <button class="rg-btn rg-btn-primary" :disabled="action.busy.value">{{ t('common.confirm') }}</button>
            <button class="rg-btn rg-btn-secondary" type="button" @click="cancelDialog?.close()">{{ t('common.cancel') }}</button>
          </div>
        </form>
      </dialog>
    </template>
  </StatePanel>
</template>
