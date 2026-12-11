<script setup lang="ts">
import { reactive } from 'vue'
import { StatePanel, StatusChip, formatDateTime, formatIQD, get, post, useAction, useI18n, useResource } from '@rafgo/web-core'
import FinanceTabs from './FinanceTabs.vue'

interface Rec { id: string; status: string; total_iqd: number; recorded_paid_iqd: number; confirmed_paid_iqd: number; outstanding_iqd: number; due_at: string | null; overdue: boolean; worker?: { name: string }; organization?: { name: string }; task: { title: string } | null }
interface Dispute { id: string; status: string; reason: string; claim_amount_iqd: number | null; opened_at: string; receivable: Rec }
interface WriteOff { id: string; receivable_id: string; amount_iqd: number; reason: string; requested_by_me: boolean }

const { t, locale } = useI18n()
const disputes = useResource(() => get<{ data: Dispute[] }>('/admin/finance/disputes'))
const open = useResource(() => get<{ data: Rec[]; write_offs: WriteOff[] }>('/admin/finance/receivables?overdue=1'))
const action = useAction()
const decision = reactive({ id: '', note: '', adjustment_iqd: 0 })
const wo = reactive({ id: '', reason: '' })
async function decide() {
  if (await action.run(() => post(`/admin/finance/disputes/${decision.id}/decision`, { note: decision.note, adjustment_iqd: decision.adjustment_iqd }), t('afin.dispute_done'))) {
    decision.id = ''
    disputes.reload()
  }
}
async function requestWriteOff() {
  if (await action.run(() => post(`/admin/finance/receivables/${wo.id}/write-offs`, { reason: wo.reason }), t('afin.wo_requested'))) {
    wo.id = ''
    open.reload()
  }
}
async function decideWriteOff(w: WriteOff, approve: boolean) {
  if (await action.run(() => post(`/admin/finance/write-offs/${w.id}/decision`, { approve }), t(approve ? 'afin.wo_approved' : 'afin.wo_declined'))) open.reload()
}
</script>

<template>
  <div class="rg-toolbar"><h1>{{ t('nav.finance') }}</h1></div>
  <FinanceTabs />
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
  <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
  <h2>{{ t('afin.disputes') }}</h2>
  <StatePanel :loading="disputes.loading.value" :error="disputes.error.value" :empty="!disputes.data.value?.data.length" :empty-text="t('afin.no_disputes')" @retry="disputes.reload">
    <div v-for="d in disputes.data.value?.data" :key="d.id" class="rg-card rg-section">
      <p><strong>{{ d.receivable.worker?.name }}</strong> ← {{ d.receivable.organization?.name }} · {{ d.receivable.task?.title }}</p>
      <p>{{ d.reason }}</p>
      <dl class="rg-dl">
        <dt>{{ t('afin.claim') }}</dt><dd class="rg-num">{{ d.claim_amount_iqd ? formatIQD(d.claim_amount_iqd, locale) : '—' }}</dd>
        <dt>{{ t('afin.total') }}</dt><dd class="rg-num">{{ formatIQD(d.receivable.total_iqd, locale) }}</dd>
        <dt>{{ t('afin.recorded') }}</dt><dd class="rg-num">{{ formatIQD(d.receivable.recorded_paid_iqd, locale) }}</dd>
        <dt>{{ t('afin.confirmed') }}</dt><dd class="rg-num">{{ formatIQD(d.receivable.confirmed_paid_iqd, locale) }}</dd>
        <dt>{{ t('afin.opened') }}</dt><dd>{{ formatDateTime(d.opened_at, locale) }}</dd>
      </dl>
      <button v-if="decision.id !== d.id" class="rg-btn rg-btn-primary" @click="Object.assign(decision, { id: d.id, note: '', adjustment_iqd: 0 })">{{ t('afin.decide') }}</button>
      <form v-else class="rg-row" @submit.prevent="decide">
        <div class="rg-field"><label for="dnote">{{ t('afin.decision_note') }}</label><input id="dnote" v-model="decision.note" class="rg-input" minlength="5" required /></div>
        <div class="rg-field"><label for="dadj">{{ t('afin.adjustment') }}</label><input id="dadj" v-model.number="decision.adjustment_iqd" type="number" step="250" class="rg-input rg-num" /></div>
        <button class="rg-btn rg-btn-primary" type="submit" :disabled="action.busy.value">{{ t('common.confirm') }}</button>
      </form>
    </div>
  </StatePanel>

  <h2 class="rg-section">{{ t('afin.overdue') }}</h2>
  <div v-if="open.data.value?.write_offs.length" class="rg-card rg-section">
    <h3>{{ t('afin.pending_wo') }}</h3>
    <div v-for="w in open.data.value?.write_offs" :key="w.id" class="rg-row">
      <span class="rg-num">{{ formatIQD(w.amount_iqd, locale) }}</span><span>{{ w.reason }}</span>
      <template v-if="!w.requested_by_me"><button class="rg-btn rg-btn-primary" @click="decideWriteOff(w, true)">{{ t('afin.approve') }}</button><button class="rg-btn rg-btn-secondary" @click="decideWriteOff(w, false)">{{ t('afin.decline') }}</button></template>
      <span v-else class="rg-muted">{{ t('afin.needs_second') }}</span>
    </div>
  </div>
  <StatePanel :loading="open.loading.value" :error="open.error.value" :empty="!open.data.value?.data.length" @retry="open.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('afin.worker') }}</th><th>{{ t('afin.organization') }}</th><th>{{ t('afin.outstanding') }}</th><th>{{ t('afin.due') }}</th><th>{{ t('common.status') }}</th><th></th></tr></thead>
      <tbody>
        <tr v-for="r in open.data.value?.data" :key="r.id">
          <td>{{ r.worker?.name }}</td><td>{{ r.organization?.name }}</td><td class="rg-num">{{ formatIQD(r.outstanding_iqd, locale) }}</td><td>{{ formatDateTime(r.due_at, locale) }}</td><td><StatusChip :status="r.status" /></td>
          <td>
            <button v-if="wo.id !== r.id" class="rg-btn rg-btn-secondary" @click="Object.assign(wo, { id: r.id, reason: '' })">{{ t('afin.write_off') }}</button>
            <form v-else class="rg-row" @submit.prevent="requestWriteOff"><input v-model="wo.reason" class="rg-input" :aria-label="t('common.reason')" :placeholder="t('common.reason')" minlength="10" required /><button class="rg-btn rg-btn-primary" type="submit">{{ t('common.confirm') }}</button></form>
          </td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
</template>
