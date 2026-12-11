<script setup lang="ts">
import { reactive, ref } from 'vue'
import { StatePanel, StatusChip, formatIQD, get, post, useAction, useI18n, useResource } from '@rafgo/web-core'
import FinanceTabs from './FinanceTabs.vue'

interface Invoice { id: string; number: string; period: string; status: string; total_iqd: number; open_iqd: number; credited_iqd: number; paid_iqd: number; due_date: string; organization: { id: string; name: string }; print_url?: string; lines?: { description: { title: string | null }; amount_iqd: number }[] }
interface Collection { id: string; organization: { name: string }; amount_iqd: number; method: string; received_on: string; reference: string | null; allocated_iqd: number }

const { t, locale } = useI18n()
const invoices = useResource(() => get<{ data: Invoice[] }>('/admin/finance/invoices'))
const collections = useResource(() => get<{ data: Collection[] }>('/admin/finance/collections'))
const orgs = useResource(() => get<{ data: { organization: { id: string; name: string } }[] }>('/admin/finance/credit-limits'))
const selected = ref<Invoice | null>(null)
const action = useAction()
const credit = reactive({ amount_iqd: 0, reason: '' })
const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Baghdad' }).format(new Date())
const col = reactive({ organization_id: '', amount_iqd: 0, method: 'bank_transfer', received_on: today(), reference: '' })

async function open(i: Invoice) {
  selected.value = (await action.run(() => get<Invoice>(`/admin/finance/invoices/${i.id}`))) ?? null
}
async function issueCredit() {
  const r = await action.run(() => post<{ number: string }>(`/admin/finance/invoices/${selected.value!.id}/credit-notes`, credit), (r) => t('afin.credit_done', { number: r.number }))
  if (r) {
    credit.amount_iqd = 0
    credit.reason = ''
    await open(selected.value!)
    invoices.reload()
  }
}
async function recordCollection() {
  const r = await action.run(() => post('/admin/finance/collections', { ...col, reference: col.reference || null }, { 'Idempotency-Key': crypto.randomUUID() }), t('afin.collection_done'))
  if (r) {
    col.amount_iqd = 0
    col.reference = ''
    invoices.reload()
    collections.reload()
  }
}
</script>

<template>
  <div class="rg-toolbar"><h1>{{ t('nav.finance') }}</h1></div>
  <FinanceTabs />
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
  <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
  <StatePanel :loading="invoices.loading.value" :error="invoices.error.value" :empty="!invoices.data.value?.data.length" @retry="invoices.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('afin.number') }}</th><th>{{ t('afin.organization') }}</th><th>{{ t('afin.period') }}</th><th>{{ t('afin.total') }}</th><th>{{ t('afin.balance') }}</th><th>{{ t('common.status') }}</th><th></th></tr></thead>
      <tbody>
        <tr v-for="i in invoices.data.value?.data" :key="i.id">
          <td><bdi dir="ltr">{{ i.number }}</bdi></td><td>{{ i.organization.name }}</td><td><bdi dir="ltr">{{ i.period }}</bdi></td>
          <td class="rg-num">{{ formatIQD(i.total_iqd, locale) }}</td><td class="rg-num">{{ formatIQD(i.open_iqd, locale) }}</td>
          <td><StatusChip :status="i.status" /></td><td><button class="rg-btn rg-btn-secondary" @click="open(i)">{{ t('afin.view') }}</button></td>
        </tr>
      </tbody>
    </table>
  </StatePanel>

  <section v-if="selected" class="rg-section rg-card">
    <div class="rg-toolbar"><h2><bdi dir="ltr">{{ selected.number }}</bdi> · {{ selected.organization.name }}</h2><a v-if="selected.print_url" class="rg-btn rg-btn-secondary" :href="selected.print_url" target="_blank" rel="noopener">{{ t('afin.print') }}</a></div>
    <ul><li v-for="(l, n) in selected.lines" :key="n">{{ l.description.title }} · {{ formatIQD(l.amount_iqd, locale) }}</li></ul>
    <form class="rg-row" @submit.prevent="issueCredit">
      <div class="rg-field"><label for="cnamt">{{ t('afin.credit_amount') }}</label><input id="cnamt" v-model.number="credit.amount_iqd" type="number" min="1" :max="selected.open_iqd" class="rg-input rg-num" required /></div>
      <div class="rg-field"><label for="cnr">{{ t('common.reason') }}</label><input id="cnr" v-model="credit.reason" class="rg-input" minlength="5" required /></div>
      <button class="rg-btn rg-btn-secondary" type="submit" :disabled="action.busy.value || selected.open_iqd <= 0">{{ t('afin.issue_credit') }}</button>
    </form>
  </section>

  <section class="rg-section rg-card">
    <h2>{{ t('afin.record_collection') }}</h2>
    <p class="rg-muted">{{ t('afin.collection_hint') }}</p>
    <form @submit.prevent="recordCollection">
      <div class="rg-row">
        <div class="rg-field"><label for="corg">{{ t('afin.organization') }}</label>
          <select id="corg" v-model="col.organization_id" class="rg-select" required><option v-for="o in orgs.data.value?.data" :key="o.organization.id" :value="o.organization.id">{{ o.organization.name }}</option></select></div>
        <div class="rg-field"><label for="camt">{{ t('afin.amount') }}</label><input id="camt" v-model.number="col.amount_iqd" type="number" min="1" class="rg-input rg-num" required /></div>
        <div class="rg-field"><label for="cmeth">{{ t('afin.method') }}</label>
          <select id="cmeth" v-model="col.method" class="rg-select"><option v-for="m in ['bank_transfer', 'cash', 'cheque', 'zaincash', 'qi_card']" :key="m" :value="m">{{ t(`afin.method.${m}`) }}</option></select></div>
        <div class="rg-field"><label for="cdate">{{ t('afin.received_on') }}</label><input id="cdate" v-model="col.received_on" type="date" class="rg-input" required /></div>
        <div class="rg-field"><label for="cref">{{ t('afin.reference') }}</label><input id="cref" v-model="col.reference" class="rg-input" /></div>
      </div>
      <button class="rg-btn rg-btn-primary" type="submit" :disabled="action.busy.value">{{ t('common.save') }}</button>
    </form>
    <table v-if="collections.data.value?.data.length" class="rg-table rg-section">
      <thead><tr><th>{{ t('afin.received_on') }}</th><th>{{ t('afin.organization') }}</th><th>{{ t('afin.amount') }}</th><th>{{ t('afin.allocated') }}</th></tr></thead>
      <tbody><tr v-for="c in collections.data.value?.data" :key="c.id"><td><bdi dir="ltr">{{ c.received_on }}</bdi></td><td>{{ c.organization.name }}</td><td class="rg-num">{{ formatIQD(c.amount_iqd, locale) }}</td><td class="rg-num">{{ formatIQD(c.allocated_iqd, locale) }}</td></tr></tbody>
    </table>
  </section>
</template>
