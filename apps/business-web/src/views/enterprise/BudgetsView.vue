<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { StatePanel, StatusChip, fieldError, formatIQD, get, localized, post, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'
import type { Budget } from './types'

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const base = `/organizations/${props.org}/budgets`
const list = useResource(() => get<{ data: Budget[]; totals: Record<string, number> }>(base))
const branches = useResource(() => get<{ data: { id: string; name: Record<string, string> }[] }>(`/organizations/${props.org}/branches`))
const brands = useResource(() => get<{ data: { id: string; name: string }[] }>(`/organizations/${props.org}/brands`))
const campaigns = useResource(() => get<{ data: { id: string; name: string }[] }>(`/organizations/${props.org}/campaigns`))
const today = new Date().toISOString().slice(0, 10)
const form = reactive({ name: '', scope_type: 'organization', scope_id: '', period_start: today.slice(0, 8) + '01', period_end: '', allocated_iqd: 1000000, enforcement: 'block' })
const open = ref(false)
const action = useAction()
const scopeOptions = computed(() => {
  if (form.scope_type === 'branch') return (branches.data.value?.data ?? []).map((b) => ({ id: b.id, name: localized(b.name, locale.value) }))
  if (form.scope_type === 'brand') return brands.data.value?.data ?? []
  if (form.scope_type === 'campaign') return campaigns.data.value?.data ?? []
  return []
})
async function create() {
  const r = await action.run(() => post<Budget>(base, { ...form, scope_id: form.scope_type === 'organization' ? null : form.scope_id }), t('common.saved'))
  if (r) {
    open.value = false
    list.reload()
  }
}
const pct = (b: Budget, v: number) => (b.allocated_iqd > 0 ? Math.min(100, Math.round((100 * v) / b.allocated_iqd)) : 0)
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.budgets') }}</h1>
    <button v-if="can('budgets.manage')" class="rg-btn rg-btn-primary" data-testid="new-budget" @click="open = !open">{{ t('bud.new') }}</button>
  </div>
  <p class="rg-muted">{{ t('bud.hint') }}</p>
  <div v-if="list.data.value" class="rg-grid rg-section">
    <div v-for="k in ['allocated_iqd', 'reserved_iqd', 'approved_iqd', 'paid_iqd', 'available_iqd']" :key="k" class="rg-card">
      <div class="rg-muted">{{ t(`bud.${k}`) }}</div><div class="rg-kpi rg-num" :data-testid="`total-${k}`">{{ formatIQD(list.data.value.totals[k] ?? 0, locale) }}</div>
    </div>
  </div>
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
  <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
  <form v-if="open" class="rg-card rg-stack rg-section" @submit.prevent="create">
    <div class="rg-row">
      <div class="rg-field"><label for="bname">{{ t('bud.name') }}</label><input id="bname" v-model="form.name" class="rg-input" required maxlength="150" /></div>
      <div class="rg-field"><label for="bscope">{{ t('bud.scope') }}</label>
        <select id="bscope" v-model="form.scope_type" class="rg-select"><option v-for="s in ['organization', 'branch', 'brand', 'campaign']" :key="s" :value="s">{{ t(`bud.scope.${s}`) }}</option></select></div>
      <div v-if="form.scope_type !== 'organization'" class="rg-field"><label for="bsid">{{ t(`bud.scope.${form.scope_type}`) }}</label>
        <select id="bsid" v-model="form.scope_id" class="rg-select" required><option value="" disabled>—</option><option v-for="o in scopeOptions" :key="o.id" :value="o.id">{{ o.name }}</option></select></div>
    </div>
    <div class="rg-row">
      <div class="rg-field"><label for="bfrom">{{ t('bud.period_start') }}</label><input id="bfrom" v-model="form.period_start" type="date" class="rg-input" required /></div>
      <div class="rg-field"><label for="bto">{{ t('bud.period_end') }}</label><input id="bto" v-model="form.period_end" type="date" class="rg-input" required /><span class="rg-error">{{ fieldError(action.error.value, 'period_end') }}</span></div>
      <div class="rg-field"><label for="balloc">{{ t('bud.allocated_iqd') }}</label><input id="balloc" v-model.number="form.allocated_iqd" type="number" min="0" step="1" class="rg-input rg-num" required /></div>
      <div class="rg-field"><label for="benf">{{ t('bud.enforcement') }}</label><select id="benf" v-model="form.enforcement" class="rg-select"><option value="block">{{ t('bud.enforcement.block') }}</option><option value="warn">{{ t('bud.enforcement.warn') }}</option></select></div>
    </div>
    <div class="rg-row"><button class="rg-btn rg-btn-primary" type="submit" :disabled="action.busy.value" data-testid="save-budget">{{ t('common.save') }}</button></div>
  </form>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" :empty-text="t('bud.none')" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('bud.name') }}</th><th>{{ t('bud.scope') }}</th><th>{{ t('bud.period') }}</th><th>{{ t('bud.allocated_iqd') }}</th><th>{{ t('bud.used') }}</th><th>{{ t('bud.available_iqd') }}</th><th>{{ t('common.status') }}</th><th></th></tr></thead>
      <tbody>
        <tr v-for="b in list.data.value?.data" :key="b.id">
          <td :data-label="t('bud.name')">{{ b.name }}</td>
          <td :data-label="t('bud.scope')">{{ t(`bud.scope.${b.scope_type}`) }}<template v-if="b.scope">: {{ b.scope }}</template></td>
          <td :data-label="t('bud.period')">{{ b.period_start }} → {{ b.period_end }}</td>
          <td :data-label="t('bud.allocated_iqd')" class="rg-num">{{ formatIQD(b.allocated_iqd, locale) }}</td>
          <td :data-label="t('bud.used')">
            <div class="rg-meter" role="img" :aria-label="t('bud.used_pct', { n: pct(b, b.committed_iqd) })">
              <span class="paid" :style="{ width: pct(b, b.paid_iqd) + '%' }" /><span class="approved" :style="{ width: pct(b, b.approved_iqd) + '%' }" /><span class="reserved" :style="{ width: pct(b, b.reserved_iqd) + '%' }" />
            </div>
            <span class="rg-muted">{{ pct(b, b.committed_iqd) }}%</span>
          </td>
          <td :data-label="t('bud.available_iqd')" class="rg-num" :class="{ 'rg-error': b.available_iqd < 0 }">{{ formatIQD(b.available_iqd, locale) }}</td>
          <td :data-label="t('common.status')"><StatusChip :status="b.status" /> <span v-if="b.enforcement === 'warn'" class="rg-chip rg-chip-info">{{ t('bud.enforcement.warn') }}</span></td>
          <td><RouterLink class="rg-btn rg-btn-secondary" :to="{ name: 'budget', params: { org, budget: b.id } }">{{ t('fin.view') }}</RouterLink></td>
        </tr>
      </tbody>
    </table>
    <p class="rg-muted rg-row"><span class="rg-legend paid" />{{ t('bud.paid_iqd') }} <span class="rg-legend approved" />{{ t('bud.approved_iqd') }} <span class="rg-legend reserved" />{{ t('bud.reserved_iqd') }}</p>
  </StatePanel>
</template>
