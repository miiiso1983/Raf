<script setup lang="ts">
import { StatePanel, StatusChip, formatIQD, get, useI18n, useResource } from '@rafgo/web-core'
import type { Invoice } from './types'

const props = defineProps<{ org: string; invoice: string }>()
const { t, locale } = useI18n()
const inv = useResource(() => get<Invoice>(`/organizations/${props.org}/invoices/${props.invoice}`))
async function print() {
  await inv.reload()   // signed links last 5 minutes: fetch a fresh one
  if (inv.data.value?.print_url) window.open(inv.data.value.print_url, '_blank', 'noopener')
}
</script>

<template>
  <StatePanel :loading="inv.loading.value" :error="inv.error.value" @retry="inv.reload">
    <template v-if="inv.data.value">
      <div class="rg-toolbar">
        <h1><bdi dir="ltr">{{ inv.data.value.number }}</bdi></h1>
        <div class="rg-row"><StatusChip :status="inv.data.value.status" /><button class="rg-btn rg-btn-primary" @click="print">{{ t('bill.print') }}</button></div>
      </div>
      <div class="rg-card rg-section">
        <dl class="rg-dl">
          <dt>{{ t('bill.period') }}</dt><dd><bdi dir="ltr">{{ inv.data.value.period }}</bdi></dd>
          <dt>{{ t('bill.issue_date') }}</dt><dd><bdi dir="ltr">{{ inv.data.value.issue_date }}</bdi></dd>
          <dt>{{ t('bill.due_date') }}</dt><dd><bdi dir="ltr">{{ inv.data.value.due_date }}</bdi></dd>
          <dt>{{ t('bill.total') }}</dt><dd class="rg-num">{{ formatIQD(inv.data.value.total_iqd, locale) }}</dd>
          <dt>{{ t('bill.credited') }}</dt><dd class="rg-num">{{ formatIQD(inv.data.value.credited_iqd, locale) }}</dd>
          <dt>{{ t('bill.paid') }}</dt><dd class="rg-num">{{ formatIQD(inv.data.value.paid_iqd, locale) }}</dd>
          <dt>{{ t('bill.open') }}</dt><dd class="rg-num"><strong>{{ formatIQD(inv.data.value.open_iqd, locale) }}</strong></dd>
        </dl>
      </div>
      <table class="rg-table">
        <thead><tr><th>{{ t('task.title') }}</th><th>{{ t('bill.base') }}</th><th>{{ t('bill.rate') }}</th><th>{{ t('bill.commission') }}</th></tr></thead>
        <tbody>
          <tr v-for="(l, n) in inv.data.value.lines" :key="n">
            <td :data-label="t('task.title')">{{ l.description.title }}<span v-if="l.description.kind === 'overtime'" class="rg-muted"> · {{ t('bill.overtime') }}</span><span v-if="l.description.prior_period" class="rg-muted"> · {{ t('bill.prior', { period: l.description.prior_period }) }}</span></td>
            <td :data-label="t('bill.base')" class="rg-num">{{ formatIQD(l.description.base_iqd, locale) }}</td>
            <td :data-label="t('bill.rate')" class="rg-num"><bdi dir="ltr">{{ l.description.rate_pct !== null ? `${Number(l.description.rate_pct)}%` : '—' }}</bdi></td>
            <td :data-label="t('bill.commission')" class="rg-num">{{ formatIQD(l.amount_iqd, locale) }}</td>
          </tr>
        </tbody>
      </table>
      <section v-if="inv.data.value.credit_notes?.length" class="rg-section">
        <h2>{{ t('bill.credit_notes') }}</h2>
        <ul><li v-for="c in inv.data.value.credit_notes" :key="c.number"><bdi dir="ltr">{{ c.number }}</bdi> · {{ formatIQD(c.amount_iqd, locale) }} · {{ c.reason }}</li></ul>
      </section>
      <section v-if="inv.data.value.collections?.length" class="rg-section">
        <h2>{{ t('bill.collections') }}</h2>
        <ul><li v-for="c in inv.data.value.collections" :key="c.id"><bdi dir="ltr">{{ c.received_on }}</bdi> · {{ formatIQD(c.amount_iqd, locale) }} · {{ t(`fin.method.${c.method}`) }}</li></ul>
      </section>
    </template>
  </StatePanel>
</template>
