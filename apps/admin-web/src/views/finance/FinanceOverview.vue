<script setup lang="ts">
import { ref } from 'vue'
import { StatePanel, formatIQD, get, post, useAction, useI18n, useResource } from '@rafgo/web-core'
import FinanceTabs from './FinanceTabs.vue'

interface Overview { period: string; worker_wages: { approved_iqd: number; confirmed_paid_iqd: number; open_iqd: number; overdue_count: number; open_disputes: number }; platform_revenue: { commission_earned_iqd: number; uninvoiced_iqd: number; invoiced_iqd: number; collected_iqd: number; receivable_iqd: number } }
type Bucket = 'current' | 'd0_30' | 'd31_60' | 'd61_90' | 'd90_plus' | 'total'
interface Aging { data: ({ organization: { id: string; name: string } } & Record<Bucket, number>)[]; totals: Record<Bucket, number> }

const { t, locale } = useI18n()
const month = (d: Date) => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Baghdad', year: 'numeric', month: '2-digit' }).format(d)
const period = ref(month(new Date()))
const lastMonth = month(new Date(new Date().setDate(0)))
const overview = useResource(() => get<Overview>(`/admin/finance/overview?period=${period.value}`))
const aging = useResource(() => get<Aging>('/admin/finance/aging'))
const runPeriod = ref(lastMonth)
const action = useAction()
const buckets: Bucket[] = ['current', 'd0_30', 'd31_60', 'd61_90', 'd90_plus', 'total']
async function run() {
  const r = await action.run(() => post<{ invoices_created: number; lines_created: number }>('/admin/finance/billing-runs', { period: runPeriod.value }),
    (r) => t('afin.run_done', { invoices: r.invoices_created, lines: r.lines_created }))
  if (r) {
    overview.reload()
    aging.reload()
  }
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.finance') }}</h1>
    <input v-model="period" type="month" class="rg-input" :aria-label="t('afin.period')" @change="overview.reload()" />
  </div>
  <FinanceTabs />
  <StatePanel :loading="overview.loading.value" :error="overview.error.value" @retry="overview.reload">
    <div v-if="overview.data.value" class="rg-grid">
      <div class="rg-card" data-testid="wages">
        <h2>{{ t('afin.wages') }}</h2>
        <p class="rg-muted">{{ t('afin.wages_note') }}</p>
        <dl class="rg-dl">
          <dt>{{ t('afin.approved') }}</dt><dd class="rg-num">{{ formatIQD(overview.data.value.worker_wages.approved_iqd, locale) }}</dd>
          <dt>{{ t('afin.confirmed') }}</dt><dd class="rg-num">{{ formatIQD(overview.data.value.worker_wages.confirmed_paid_iqd, locale) }}</dd>
          <dt>{{ t('afin.open') }}</dt><dd class="rg-num">{{ formatIQD(overview.data.value.worker_wages.open_iqd, locale) }}</dd>
          <dt>{{ t('afin.overdue_count') }}</dt><dd class="rg-num">{{ overview.data.value.worker_wages.overdue_count }}</dd>
          <dt>{{ t('afin.open_disputes') }}</dt><dd class="rg-num">{{ overview.data.value.worker_wages.open_disputes }}</dd>
        </dl>
      </div>
      <div class="rg-card" data-testid="revenue">
        <h2>{{ t('afin.revenue') }}</h2>
        <p class="rg-muted">{{ t('afin.revenue_note') }}</p>
        <dl class="rg-dl">
          <dt>{{ t('afin.earned') }}</dt><dd class="rg-num">{{ formatIQD(overview.data.value.platform_revenue.commission_earned_iqd, locale) }}</dd>
          <dt>{{ t('afin.uninvoiced') }}</dt><dd class="rg-num">{{ formatIQD(overview.data.value.platform_revenue.uninvoiced_iqd, locale) }}</dd>
          <dt>{{ t('afin.invoiced') }}</dt><dd class="rg-num">{{ formatIQD(overview.data.value.platform_revenue.invoiced_iqd, locale) }}</dd>
          <dt>{{ t('afin.collected') }}</dt><dd class="rg-num">{{ formatIQD(overview.data.value.platform_revenue.collected_iqd, locale) }}</dd>
          <dt>{{ t('afin.receivable') }}</dt><dd class="rg-num">{{ formatIQD(overview.data.value.platform_revenue.receivable_iqd, locale) }}</dd>
        </dl>
      </div>
    </div>
  </StatePanel>

  <section class="rg-section rg-card">
    <h2>{{ t('afin.billing_run') }}</h2>
    <p class="rg-muted">{{ t('afin.billing_hint') }}</p>
    <form class="rg-row" @submit.prevent="run">
      <div class="rg-field"><label for="runp">{{ t('afin.period') }}</label><input id="runp" v-model="runPeriod" type="month" class="rg-input" required /></div>
      <button class="rg-btn rg-btn-primary" type="submit" :disabled="action.busy.value">{{ t('afin.run') }}</button>
    </form>
    <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
    <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
  </section>

  <section class="rg-section">
    <h2>{{ t('afin.aging') }}</h2>
    <StatePanel :loading="aging.loading.value" :error="aging.error.value" :empty="!aging.data.value?.data.length" @retry="aging.reload">
      <table class="rg-table">
        <thead><tr><th>{{ t('afin.organization') }}</th><th v-for="b in buckets" :key="b">{{ t(`afin.bucket.${b}`) }}</th></tr></thead>
        <tbody>
          <tr v-for="r in aging.data.value?.data" :key="r.organization.id"><td>{{ r.organization.name }}</td><td v-for="b in buckets" :key="b" class="rg-num" :data-label="t(`afin.bucket.${b}`)">{{ formatIQD(r[b], locale) }}</td></tr>
          <tr v-if="aging.data.value"><td><strong>{{ t('afin.total') }}</strong></td><td v-for="b in buckets" :key="b" class="rg-num"><strong>{{ formatIQD(aging.data.value.totals[b], locale) }}</strong></td></tr>
        </tbody>
      </table>
    </StatePanel>
  </section>
</template>
