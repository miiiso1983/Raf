<script setup lang="ts">
import { reactive } from 'vue'
import { StatePanel, StatusChip, formatIQD, get, post, useAction, useI18n, useResource } from '@rafgo/web-core'
import FinanceTabs from './FinanceTabs.vue'

interface Rule { id: string; name: string; rule_type: string; calc: string; rate_pct: string | null; fixed_iqd: number | null; tiers: { min_slots: number; rate_pct: string }[] | null; organization: { name: string } | null; status: string; created_by_me: boolean }

const { t, locale } = useI18n()
const rules = useResource(() => get<{ data: Rule[]; default_rate_pct: string }>('/admin/finance/commission-rules'))
const orgs = useResource(() => get<{ data: { organization: { id: string; name: string } }[] }>('/admin/finance/credit-limits'))
const action = useAction()
const form = reactive({ name: '', rule_type: 'organization', calc: 'percentage', rate_pct: '10', fixed_iqd: 0, organization_id: '', service_type: '', tiers: '1:12, 50:10', valid_to: '' })
const types = ['organization', 'promotional', 'service', 'retailer', 'volume_tier', 'exemption']
function describe(r: Rule): string {
  if (r.rule_type === 'exemption') return t('afin.rule.exempt')
  if (r.calc === 'fixed') return formatIQD(r.fixed_iqd ?? 0, locale.value)
  if (r.calc === 'tiers') return (r.tiers ?? []).map((x) => `≥${x.min_slots}: ${Number(x.rate_pct)}%`).join(' · ')
  return `${Number(r.rate_pct)}%`
}
async function create() {
  const calc = form.rule_type === 'volume_tier' ? 'tiers' : form.calc
  const body: Record<string, unknown> = { name: form.name, rule_type: form.rule_type, calc, valid_to: form.valid_to || null }
  if (calc === 'percentage') body.rate_pct = form.rate_pct
  if (calc === 'fixed') body.fixed_iqd = form.fixed_iqd
  if (calc === 'tiers') body.tiers = form.tiers.split(',').map((p) => p.split(':').map((x) => x.trim())).map(([min, rate]) => ({ min_slots: Number(min), rate_pct: rate }))
  if (form.organization_id) body.organization_id = form.organization_id
  if (form.rule_type === 'service') body.service_type = form.service_type
  if (await action.run(() => post('/admin/finance/commission-rules', body), t('afin.rule_created'))) rules.reload()
}
async function act(r: Rule, what: 'activate' | 'retire') {
  if (await action.run(() => post(`/admin/finance/commission-rules/${r.id}/${what}`), t(`afin.rule_${what}d`))) rules.reload()
}
</script>

<template>
  <div class="rg-toolbar"><h1>{{ t('nav.finance') }}</h1></div>
  <FinanceTabs />
  <p class="rg-muted">{{ t('afin.rules_hint', { rate: Number(rules.data.value?.default_rate_pct ?? 0) }) }}</p>
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
  <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
  <StatePanel :loading="rules.loading.value" :error="rules.error.value" :empty="!rules.data.value?.data.length" @retry="rules.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('common.name') }}</th><th>{{ t('afin.rule_type') }}</th><th>{{ t('afin.value') }}</th><th>{{ t('afin.organization') }}</th><th>{{ t('common.status') }}</th><th></th></tr></thead>
      <tbody>
        <tr v-for="r in rules.data.value?.data" :key="r.id">
          <td>{{ r.name }}</td><td>{{ t(`afin.type.${r.rule_type}`) }}</td><td class="rg-num"><bdi dir="ltr">{{ describe(r) }}</bdi></td><td>{{ r.organization?.name ?? t('afin.all_orgs') }}</td>
          <td><StatusChip :status="r.status" /></td>
          <td class="rg-row">
            <button v-if="r.status === 'draft' && !r.created_by_me" class="rg-btn rg-btn-primary" @click="act(r, 'activate')">{{ t('afin.activate') }}</button>
            <span v-if="r.status === 'draft' && r.created_by_me" class="rg-muted">{{ t('afin.needs_second') }}</span>
            <button v-if="r.status !== 'retired'" class="rg-btn rg-btn-secondary" @click="act(r, 'retire')">{{ t('afin.retire') }}</button>
          </td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
  <form class="rg-section rg-card" @submit.prevent="create">
    <h2>{{ t('afin.new_rule') }}</h2>
    <div class="rg-row">
      <div class="rg-field"><label for="rname">{{ t('common.name') }}</label><input id="rname" v-model="form.name" class="rg-input" required /></div>
      <div class="rg-field"><label for="rtype">{{ t('afin.rule_type') }}</label><select id="rtype" v-model="form.rule_type" class="rg-select"><option v-for="x in types" :key="x" :value="x">{{ t(`afin.type.${x}`) }}</option></select></div>
      <div v-if="form.rule_type !== 'exemption' && form.rule_type !== 'volume_tier'" class="rg-field"><label for="rcalc">{{ t('afin.calc') }}</label><select id="rcalc" v-model="form.calc" class="rg-select"><option value="percentage">{{ t('afin.calc.percentage') }}</option><option value="fixed">{{ t('afin.calc.fixed') }}</option></select></div>
      <div v-if="form.rule_type !== 'exemption' && form.rule_type !== 'volume_tier' && form.calc === 'percentage'" class="rg-field"><label for="rrate">{{ t('afin.rate') }}</label><input id="rrate" v-model="form.rate_pct" type="number" min="0" max="100" step="0.01" class="rg-input rg-num" required /></div>
      <div v-if="form.rule_type !== 'exemption' && form.rule_type !== 'volume_tier' && form.calc === 'fixed'" class="rg-field"><label for="rfixed">{{ t('afin.fixed') }}</label><input id="rfixed" v-model.number="form.fixed_iqd" type="number" min="0" class="rg-input rg-num" required /></div>
      <div v-if="form.rule_type === 'volume_tier'" class="rg-field"><label for="rtiers">{{ t('afin.tiers') }}</label><input id="rtiers" v-model="form.tiers" class="rg-input" dir="ltr" required /></div>
      <div v-if="form.rule_type === 'service'" class="rg-field"><label for="rsvc">{{ t('afin.service') }}</label><input id="rsvc" v-model="form.service_type" class="rg-input" dir="ltr" required /></div>
      <div v-if="form.rule_type !== 'service' && form.rule_type !== 'retailer'" class="rg-field"><label for="rorg">{{ t('afin.organization') }}</label>
        <select id="rorg" v-model="form.organization_id" class="rg-select" :required="form.rule_type === 'organization'"><option value="">{{ t('afin.all_orgs') }}</option><option v-for="o in orgs.data.value?.data" :key="o.organization.id" :value="o.organization.id">{{ o.organization.name }}</option></select></div>
      <div class="rg-field"><label for="rto">{{ t('afin.valid_to') }}</label><input id="rto" v-model="form.valid_to" type="date" class="rg-input" /></div>
    </div>
    <button class="rg-btn rg-btn-primary" type="submit" :disabled="action.busy.value">{{ t('afin.create_draft') }}</button>
  </form>
</template>
