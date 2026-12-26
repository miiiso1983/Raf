<script setup lang="ts">
import { computed, reactive } from 'vue'
import { get } from '../api'
import { formatDateTime, formatIQD, localized } from '../format'
import { useI18n } from '../i18n'
import { useResource } from '../resource'
import StatePanel from './StatePanel.vue'

type KpiValue = number | null | { unavailable: string } | Record<string, number>
interface Report {
  filters: { from: string; to: string }
  kpis: Record<string, KpiValue>
  series: { day: string; posted: number; filled: number; completed: number; no_show: number; gmv_iqd: number; commission_iqd: number }[]
  breakdown: { by: string; rows: { label: string | null; posted: number; filled: number; completed: number; no_show: number; gmv_iqd: number; fill_rate: number | null }[] }
  refreshed_at: string | null
  export: { csv: string; print: string } | null
}

/** KPI report (REQ-RPT-001, MDP §37), shared by the business app (org scope) and the admin app (`admin`, platform scope). */
const props = defineProps<{ org?: string; admin?: boolean }>()
const { t, locale } = useI18n()
const days = (n: number) => new Date(Date.now() - n * 86_400_000).toISOString().slice(0, 10)
const f = reactive({ from: days(29), to: days(0), governorate: '', branch_id: '', campaign_id: '', brand_id: '', service_type: '', by: props.admin ? 'organization' : 'governorate' })
const path = computed(() => (props.admin ? '/admin/reports/kpis' : `/organizations/${props.org}/reports/kpis`))
const report = useResource(() => get<Report>(`${path.value}?${new URLSearchParams(Object.entries(f).filter(([, v]) => v) as [string, string][])}`))
const govs = useResource(() => get<{ data: { code: string; name: Record<string, string> }[] }>('/meta/governorates'))
const services = useResource(() => get<{ data: { key: string; name: Record<string, string> }[] }>('/meta/service-types'))
const branches = useResource(() => (props.org ? get<{ data: { id: string; name: Record<string, string> }[] }>(`/organizations/${props.org}/branches`) : Promise.resolve({ data: [] })))
const campaigns = useResource(() => (props.org ? get<{ data: { id: string; name: string }[] }>(`/organizations/${props.org}/campaigns`) : Promise.resolve({ data: [] })))
const brands = useResource(() => (props.org ? get<{ data: { id: string; name: string }[] }>(`/organizations/${props.org}/brands`) : Promise.resolve({ data: [] })))

const MONEY = ['gross_merchandise_value_iqd', 'worker_earnings_iqd', 'commission_iqd', 'outstanding_commission_iqd', 'platform_revenue_iqd']
const PCT = ['fill_rate', 'completion_rate', 'no_show_rate', 'cancellation_rate', 'repeat_booking_rate', 'dispute_rate', 'collection_rate', 'customer_retention_rate', 'product_availability', 'stock_out_rate', 'planogram_compliance', 'price_compliance']
function show(k: string, v: KpiValue): string {
  if (v === null || v === undefined) return '—'
  if (typeof v === 'object') return 'unavailable' in v ? t('rpt.unavailable') : Object.values(v).join(' / ')
  if (MONEY.includes(k)) return formatIQD(v, locale.value)
  if (PCT.includes(k)) return `${v}%`
  return String(v)
}
const kpis = computed(() => Object.entries(report.data.value?.kpis ?? {}).filter(([, v]) => !(v && typeof v === 'object' && 'unavailable' in v)))
const unavailable = computed(() => Object.entries(report.data.value?.kpis ?? {}).filter(([, v]) => v && typeof v === 'object' && 'unavailable' in v))
const maxPosted = computed(() => Math.max(1, ...(report.data.value?.series ?? []).map((s) => s.posted)))
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('rpt.title') }}</h1>
    <div v-if="report.data.value?.export" class="rg-row">
      <a class="rg-btn rg-btn-secondary" :href="report.data.value.export.csv" data-testid="export-csv">{{ t('rpt.export_excel') }}</a>
      <a class="rg-btn rg-btn-secondary" :href="report.data.value.export.print" target="_blank" rel="noopener">{{ t('rpt.export_pdf') }}</a>
    </div>
  </div>
  <form class="rg-card rg-row" @submit.prevent="report.reload()">
    <div class="rg-field"><label for="rfrom">{{ t('rpt.from') }}</label><input id="rfrom" v-model="f.from" type="date" class="rg-input" /></div>
    <div class="rg-field"><label for="rto">{{ t('rpt.to') }}</label><input id="rto" v-model="f.to" type="date" class="rg-input" /></div>
    <div class="rg-field"><label for="rgov">{{ t('rpt.dim.governorate') }}</label><select id="rgov" v-model="f.governorate" class="rg-select"><option value="">{{ t('rpt.all') }}</option><option v-for="g in govs.data.value?.data ?? []" :key="g.code" :value="g.code">{{ localized(g.name, locale) }}</option></select></div>
    <div class="rg-field"><label for="rst">{{ t('rpt.dim.service_type') }}</label><select id="rst" v-model="f.service_type" class="rg-select"><option value="">{{ t('rpt.all') }}</option><option v-for="s in services.data.value?.data ?? []" :key="s.key" :value="s.key">{{ localized(s.name, locale) }}</option></select></div>
    <template v-if="org">
      <div class="rg-field"><label for="rbr">{{ t('rpt.dim.branch') }}</label><select id="rbr" v-model="f.branch_id" class="rg-select"><option value="">{{ t('rpt.all') }}</option><option v-for="b in branches.data.value?.data ?? []" :key="b.id" :value="b.id">{{ localized(b.name, locale) }}</option></select></div>
      <div class="rg-field"><label for="rcmp">{{ t('rpt.dim.campaign') }}</label><select id="rcmp" v-model="f.campaign_id" class="rg-select"><option value="">{{ t('rpt.all') }}</option><option v-for="c in campaigns.data.value?.data ?? []" :key="c.id" :value="c.id">{{ c.name }}</option></select></div>
      <div class="rg-field"><label for="rbrand">{{ t('rpt.dim.brand') }}</label><select id="rbrand" v-model="f.brand_id" class="rg-select"><option value="">{{ t('rpt.all') }}</option><option v-for="b in brands.data.value?.data ?? []" :key="b.id" :value="b.id">{{ b.name }}</option></select></div>
    </template>
    <div class="rg-field"><label for="rby">{{ t('rpt.by') }}</label><select id="rby" v-model="f.by" class="rg-select"><option v-for="d in (admin ? ['organization', 'governorate', 'service_type'] : ['governorate', 'branch', 'campaign', 'brand', 'service_type'])" :key="d" :value="d">{{ t(`rpt.dim.${d}`) }}</option></select></div>
    <button class="rg-btn rg-btn-primary" type="submit" data-testid="apply-filters">{{ t('rpt.apply') }}</button>
  </form>
  <StatePanel :loading="report.loading.value" :error="report.error.value" @retry="report.reload">
    <template v-if="report.data.value">
      <p class="rg-muted">{{ t('rpt.refreshed', { at: report.data.value.refreshed_at ? formatDateTime(report.data.value.refreshed_at, locale) : '—' }) }}</p>
      <div class="rg-grid rg-section">
        <div v-for="[k, v] in kpis" :key="k" class="rg-card"><div class="rg-muted">{{ t(`rpt.kpi.${k}`) }}</div><div class="rg-kpi rg-num" :data-testid="`kpi-${k}`">{{ show(k, v) }}</div></div>
      </div>
      <section class="rg-card rg-section">
        <h2>{{ t('rpt.daily') }}</h2>
        <div class="rg-bars" role="img" :aria-label="t('rpt.daily_aria')">
          <span v-for="s in report.data.value.series" :key="s.day" :class="{ filled: s.filled === s.posted && s.posted > 0 }" :style="{ height: Math.max(2, (100 * s.posted) / maxPosted) + '%' }" :title="`${s.day}: ${s.filled}/${s.posted}`" />
        </div>
        <p v-if="!report.data.value.series.length" class="rg-muted">{{ t('rpt.no_data') }}</p>
      </section>
      <section class="rg-card rg-section">
        <h2>{{ t('rpt.breakdown', { by: t(`rpt.dim.${report.data.value.breakdown.by}`) }) }}</h2>
        <table v-if="report.data.value.breakdown.rows.length" class="rg-table">
          <thead><tr><th>{{ t(`rpt.dim.${report.data.value.breakdown.by}`) }}</th><th>{{ t('rpt.kpi.slots_posted') }}</th><th>{{ t('rpt.kpi.slots_filled') }}</th><th>{{ t('rpt.kpi.fill_rate') }}</th><th>{{ t('rpt.kpi.slots_completed') }}</th><th>{{ t('rpt.kpi.gross_merchandise_value_iqd') }}</th></tr></thead>
          <tbody>
            <tr v-for="(r, i) in report.data.value.breakdown.rows" :key="i">
              <td>{{ r.label ?? t('rpt.none_dim') }}</td><td class="rg-num">{{ r.posted }}</td><td class="rg-num">{{ r.filled }}</td><td class="rg-num">{{ r.fill_rate ?? '—' }}%</td><td class="rg-num">{{ r.completed }}</td><td class="rg-num">{{ formatIQD(r.gmv_iqd, locale) }}</td>
            </tr>
          </tbody>
        </table>
        <p v-else class="rg-muted">{{ t('rpt.no_data') }}</p>
      </section>
      <section v-if="unavailable.length" class="rg-card rg-section">
        <h2>{{ t('rpt.coming') }}</h2>
        <ul class="rg-list"><li v-for="[k, v] in unavailable" :key="k" class="rg-list-item">{{ t(`rpt.kpi.${k}`) }} — <span class="rg-kpi-na">{{ t(`rpt.why.${(v as { unavailable: string }).unavailable}`) }}</span></li></ul>
      </section>
    </template>
  </StatePanel>
</template>
