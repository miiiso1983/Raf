<script setup lang="ts">
import { reactive, ref } from 'vue'
import { StatePanel, StatusChip, fieldError, formatDateTime, formatIQD, get, post, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'
import { PAYMENT_METHODS, type Receivable } from './types'

const props = defineProps<{ org: string; receivable: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const base = `/organizations/${props.org}/receivables/${props.receivable}`
const r = useResource(() => get<Receivable>(base))
const action = useAction()
const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Baghdad' }).format(new Date())
const form = reactive({ amount_iqd: 0, method: 'cash', paid_on: today(), reference: '', note: '' })
const showForm = ref(false)
let key = crypto.randomUUID()

function openForm() {
  form.amount_iqd = r.data.value?.unrecorded_iqd ?? 0
  form.paid_on = today()
  key = crypto.randomUUID()
  showForm.value = true
}
async function record() {
  const res = await action.run(() => post(`${base}/payments`, { ...form, reference: form.reference || null, note: form.note || null }, { 'Idempotency-Key': key }), t('fin.recorded'))
  if (res) {
    showForm.value = false
    r.reload()
  }
}
const voiding = reactive({ id: '', reason: '' })
async function cancelPayment() {
  if (await action.run(() => post(`${base}/payments/${voiding.id}/void`, { reason: voiding.reason }), t('fin.voided'))) {
    voiding.id = ''
    r.reload()
  }
}
</script>

<template>
  <StatePanel :loading="r.loading.value" :error="r.error.value" @retry="r.reload">
    <template v-if="r.data.value">
      <div class="rg-toolbar">
        <h1>{{ t('fin.receivable_for', { name: r.data.value.worker?.name ?? '' }) }}</h1>
        <div class="rg-row">
          <StatusChip :status="r.data.value.status" />
          <span v-if="r.data.value.overdue" class="rg-chip rg-chip-danger">{{ t('fin.overdue') }}</span>
          <span v-if="r.data.value.dispute_open" class="rg-chip rg-chip-danger">{{ t('fin.disputed') }}</span>
        </div>
      </div>
      <p class="rg-muted">{{ t('fin.direct_note') }}</p>
      <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>

      <div class="rg-card rg-section">
        <dl class="rg-dl">
          <dt>{{ t('task.title') }}</dt><dd><RouterLink v-if="r.data.value.task" :to="{ name: 'task', params: { org, task: r.data.value.task.id } }">{{ r.data.value.task.title }}</RouterLink></dd>
          <dt>{{ t('fin.total') }}</dt><dd class="rg-num" data-testid="total">{{ formatIQD(r.data.value.total_iqd, locale) }}</dd>
          <dt>{{ t('fin.recorded_paid') }}</dt><dd class="rg-num">{{ formatIQD(r.data.value.recorded_paid_iqd, locale) }}</dd>
          <dt>{{ t('fin.confirmed_paid') }}</dt><dd class="rg-num">{{ formatIQD(r.data.value.confirmed_paid_iqd, locale) }}</dd>
          <dt>{{ t('fin.outstanding') }}</dt><dd class="rg-num"><strong>{{ formatIQD(r.data.value.outstanding_iqd, locale) }}</strong></dd>
          <dt>{{ t('task.payment_term') }}</dt><dd>{{ t(`task.payment_term.${r.data.value.payment_term}`) }}</dd>
          <dt>{{ t('fin.due') }}</dt><dd>{{ formatDateTime(r.data.value.due_at, locale) }}</dd>
        </dl>
        <div class="rg-row rg-section">
          <button v-if="can('payments.record') && r.data.value.unrecorded_iqd > 0 && r.data.value.status !== 'written_off'" class="rg-btn rg-btn-primary" @click="openForm">{{ t('fin.record_payment') }}</button>
        </div>
        <form v-if="showForm" class="rg-card" @submit.prevent="record">
          <h2>{{ t('fin.record_payment') }}</h2>
          <div class="rg-row">
            <div class="rg-field"><label for="pamt">{{ t('fin.amount') }}</label><input id="pamt" v-model.number="form.amount_iqd" type="number" min="1" :max="r.data.value.unrecorded_iqd" step="1" class="rg-input rg-num" required /><span v-if="fieldError(action.error.value, 'amount_iqd')" class="rg-error">{{ fieldError(action.error.value, 'amount_iqd') }}</span></div>
            <div class="rg-field"><label for="pmethod">{{ t('fin.method') }}</label><select id="pmethod" v-model="form.method" class="rg-select"><option v-for="m in PAYMENT_METHODS" :key="m" :value="m">{{ t(`fin.method.${m}`) }}</option></select></div>
            <div class="rg-field"><label for="pdate">{{ t('fin.paid_on') }}</label><input id="pdate" v-model="form.paid_on" type="date" class="rg-input" required /></div>
          </div>
          <div class="rg-row">
            <div class="rg-field"><label for="pref">{{ t('fin.reference') }}</label><input id="pref" v-model="form.reference" class="rg-input" maxlength="120" /></div>
            <div class="rg-field"><label for="pnote">{{ t('fin.note') }}</label><input id="pnote" v-model="form.note" class="rg-input" maxlength="500" /></div>
          </div>
          <p class="rg-muted">{{ t('fin.record_hint') }}</p>
          <div class="rg-row"><button class="rg-btn rg-btn-primary" type="submit" :disabled="action.busy.value">{{ t('common.save') }}</button><button class="rg-btn rg-btn-secondary" type="button" @click="showForm = false">{{ t('common.cancel') }}</button></div>
        </form>
      </div>

      <section class="rg-section">
        <h2>{{ t('fin.lines') }}</h2>
        <table class="rg-table">
          <tbody><tr v-for="(l, i) in r.data.value.lines" :key="i"><td>{{ t(`fin.line.${l.kind}`) }}<span v-if="l.note" class="rg-muted"> · {{ l.note }}</span></td><td class="rg-num">{{ formatIQD(l.amount_iqd, locale) }}</td></tr></tbody>
        </table>
      </section>

      <section class="rg-section">
        <h2>{{ t('fin.payments') }}</h2>
        <p v-if="!r.data.value.payments?.length" class="rg-muted">{{ t('fin.no_payments') }}</p>
        <table v-else class="rg-table">
          <thead><tr><th>{{ t('fin.paid_on') }}</th><th>{{ t('fin.amount') }}</th><th>{{ t('fin.method') }}</th><th>{{ t('fin.worker_says') }}</th><th></th></tr></thead>
          <tbody>
            <tr v-for="p in r.data.value.payments" :key="p.id" :class="{ 'rg-muted': p.voided }">
              <td :data-label="t('fin.paid_on')"><bdi dir="ltr">{{ p.paid_on }}</bdi><span v-if="p.reference" class="rg-muted"> · {{ p.reference }}</span></td>
              <td :data-label="t('fin.amount')" class="rg-num"><s v-if="p.voided">{{ formatIQD(p.amount_iqd, locale) }}</s><template v-else>{{ formatIQD(p.amount_iqd, locale) }}</template></td>
              <td :data-label="t('fin.method')">{{ t(`fin.method.${p.method}`) }}</td>
              <td :data-label="t('fin.worker_says')">
                <span v-if="p.voided" class="rg-chip rg-chip-info">{{ t('fin.cancelled') }}</span>
                <span v-else-if="!p.confirmation" class="rg-chip rg-chip-warning">{{ t('fin.awaiting_worker') }}</span>
                <span v-else :class="['rg-chip', p.confirmation.outcome === 'confirmed_full' ? 'rg-chip-success' : 'rg-chip-danger']">{{ t(`fin.outcome.${p.confirmation.outcome}`, { amount: formatIQD(p.confirmation.amount_iqd, locale) }) }}</span>
              </td>
              <td>
                <button v-if="!p.voided && !p.confirmation && can('payments.record') && voiding.id !== p.id" class="rg-btn rg-btn-secondary" @click="Object.assign(voiding, { id: p.id, reason: '' })">{{ t('fin.void') }}</button>
                <form v-if="voiding.id === p.id" class="rg-row" @submit.prevent="cancelPayment">
                  <input v-model="voiding.reason" class="rg-input" :aria-label="t('fin.void_reason')" :placeholder="t('fin.void_reason')" required minlength="5" />
                  <button class="rg-btn rg-btn-primary" type="submit">{{ t('common.confirm') }}</button>
                </form>
              </td>
            </tr>
          </tbody>
        </table>
      </section>

      <section v-if="r.data.value.disputes?.length" class="rg-section">
        <h2>{{ t('fin.disputes') }}</h2>
        <div v-for="d in r.data.value.disputes" :key="d.id" class="rg-card">
          <p><span :class="['rg-chip', d.status === 'open' ? 'rg-chip-danger' : 'rg-chip-success']">{{ t(`fin.dispute.${d.status}`) }}</span> {{ d.reason }}</p>
          <p v-if="d.claim_amount_iqd" class="rg-muted">{{ t('fin.claim') }}: {{ formatIQD(d.claim_amount_iqd, locale) }}</p>
          <p v-if="d.decision" class="rg-muted">{{ t('fin.decision') }}: {{ d.decision.note }} ({{ formatIQD(d.decision.adjustment_iqd, locale) }})</p>
        </div>
      </section>
    </template>
  </StatePanel>
</template>
