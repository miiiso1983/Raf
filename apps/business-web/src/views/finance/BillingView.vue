<script setup lang="ts">
import { reactive, ref } from 'vue'
import { StatePanel, StatusChip, formatIQD, get, useAction, useI18n, useResource } from '@rafgo/web-core'
import type { Credit, Invoice } from './types'

interface Statement { opening_balance_iqd: number; closing_balance_iqd: number; entries: { date: string; type: string; number: string; amount_iqd: number; balance_iqd: number }[]; csv_url: string }

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const summary = useResource(() => get<{ credit: Credit }>(`/organizations/${props.org}/finance/summary`))
const invoices = useResource(() => get<{ data: Invoice[] }>(`/organizations/${props.org}/invoices`))
const day = (d: Date) => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Baghdad' }).format(d)
const range = reactive({ from: day(new Date(Date.now() - 90 * 864e5)), to: day(new Date()) })
const statement = ref<Statement | null>(null)
const action = useAction()
async function loadStatement() {
  statement.value = (await action.run(() => get<Statement>(`/organizations/${props.org}/statement?from=${range.from}&to=${range.to}`))) ?? null
}
</script>

<template>
  <div class="rg-toolbar"><h1>{{ t('nav.billing') }}</h1></div>
  <p class="rg-muted">{{ t('bill.hint') }}</p>
  <StatePanel :loading="summary.loading.value" :error="summary.error.value" @retry="summary.reload">
    <div v-if="summary.data.value" class="rg-grid rg-section">
      <div class="rg-card"><div class="rg-muted">{{ t('bill.available') }}</div><div class="rg-kpi rg-num" data-testid="credit-available">{{ formatIQD(summary.data.value.credit.available_iqd, locale) }}</div><div class="rg-muted">{{ t('bill.of_limit', { limit: formatIQD(summary.data.value.credit.limit_iqd, locale) }) }}</div></div>
      <div class="rg-card"><div class="rg-muted">{{ t('bill.exposure') }}</div><div class="rg-kpi rg-num">{{ formatIQD(summary.data.value.credit.exposure_iqd, locale) }}</div>
        <div class="rg-muted">{{ t('bill.exposure_parts', { due: formatIQD(summary.data.value.credit.invoices_due_iqd, locale), uninvoiced: formatIQD(summary.data.value.credit.uninvoiced_iqd, locale), reserved: formatIQD(summary.data.value.credit.reserved_iqd, locale) }) }}</div></div>
    </div>
  </StatePanel>

  <section class="rg-section">
    <h2>{{ t('bill.invoices') }}</h2>
    <StatePanel :loading="invoices.loading.value" :error="invoices.error.value" :empty="!invoices.data.value?.data.length" :empty-text="t('bill.no_invoices')" @retry="invoices.reload">
      <table class="rg-table">
        <thead><tr><th>{{ t('bill.number') }}</th><th>{{ t('bill.period') }}</th><th>{{ t('bill.total') }}</th><th>{{ t('bill.open') }}</th><th>{{ t('bill.due_date') }}</th><th>{{ t('common.status') }}</th><th></th></tr></thead>
        <tbody>
          <tr v-for="i in invoices.data.value?.data" :key="i.id">
            <td :data-label="t('bill.number')"><bdi dir="ltr">{{ i.number }}</bdi></td>
            <td :data-label="t('bill.period')"><bdi dir="ltr">{{ i.period }}</bdi></td>
            <td :data-label="t('bill.total')" class="rg-num">{{ formatIQD(i.total_iqd, locale) }}</td>
            <td :data-label="t('bill.open')" class="rg-num">{{ formatIQD(i.open_iqd, locale) }}</td>
            <td :data-label="t('bill.due_date')"><bdi dir="ltr">{{ i.due_date }}</bdi></td>
            <td :data-label="t('common.status')"><StatusChip :status="i.status" /></td>
            <td><RouterLink class="rg-btn rg-btn-secondary" :to="{ name: 'invoice', params: { org, invoice: i.id } }">{{ t('fin.view') }}</RouterLink></td>
          </tr>
        </tbody>
      </table>
    </StatePanel>
  </section>

  <section class="rg-section">
    <h2>{{ t('bill.statement') }}</h2>
    <form class="rg-row" @submit.prevent="loadStatement">
      <div class="rg-field"><label for="sfrom">{{ t('bill.from') }}</label><input id="sfrom" v-model="range.from" type="date" class="rg-input" required /></div>
      <div class="rg-field"><label for="sto">{{ t('bill.to') }}</label><input id="sto" v-model="range.to" type="date" class="rg-input" required /></div>
      <button class="rg-btn rg-btn-secondary" type="submit" :disabled="action.busy.value">{{ t('bill.show_statement') }}</button>
    </form>
    <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
    <template v-if="statement">
      <table class="rg-table">
        <thead><tr><th>{{ t('bill.date') }}</th><th>{{ t('bill.entry') }}</th><th>{{ t('bill.amount') }}</th><th>{{ t('bill.balance') }}</th></tr></thead>
        <tbody>
          <tr><td colspan="3">{{ t('bill.opening') }}</td><td class="rg-num">{{ formatIQD(statement.opening_balance_iqd, locale) }}</td></tr>
          <tr v-for="(e, n) in statement.entries" :key="n">
            <td :data-label="t('bill.date')"><bdi dir="ltr">{{ e.date }}</bdi></td>
            <td :data-label="t('bill.entry')">{{ t(`bill.type.${e.type}`) }} <bdi dir="ltr">{{ e.number }}</bdi></td>
            <td :data-label="t('bill.amount')" class="rg-num">{{ formatIQD(e.amount_iqd, locale) }}</td>
            <td :data-label="t('bill.balance')" class="rg-num">{{ formatIQD(e.balance_iqd, locale) }}</td>
          </tr>
          <tr><td colspan="3"><strong>{{ t('bill.closing') }}</strong></td><td class="rg-num"><strong>{{ formatIQD(statement.closing_balance_iqd, locale) }}</strong></td></tr>
        </tbody>
      </table>
      <a class="rg-btn rg-btn-secondary" :href="statement.csv_url" download>{{ t('bill.download_csv') }}</a>
    </template>
  </section>
</template>
