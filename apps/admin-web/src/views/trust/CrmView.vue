<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { StatePanel, get, post, useAction, useI18n, useResource } from '@rafgo/web-core'

export interface Lead { id: string; company_name: string; sector: string | null; source: string | null; stage: string; governorate: string | null; owner: string | null; expected_monthly_tasks: number | null; next_follow_up_on: string | null; follow_up_due: boolean; lock_version: number; lost_reason: string | null }
const { t } = useI18n()
const router = useRouter()
const stage = ref('')
const list = useResource(() => get<{ data: Lead[]; pipeline: { stages: Record<string, number>; conversion_rate: number | null; follow_ups_due: number } }>(`/admin/crm/leads${stage.value ? `?stage=${stage.value}` : ''}`))
const show = ref(false)
const f = reactive({ company_name: '', sector: '', source: 'outbound', expected_monthly_tasks: null as number | null, next_follow_up_on: '' })
const action = useAction()
async function create() {
  const r = await action.run(() => post<Lead>('/admin/crm/leads', { ...f, sector: f.sector || null, next_follow_up_on: f.next_follow_up_on || null }))
  if (r) router.push({ name: 'crm-lead', params: { id: r.id } })
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('crm.leads') }}</h1>
    <button class="rg-btn rg-btn-primary" data-testid="new-lead" @click="show = !show">{{ t('crm.new') }}</button>
  </div>
  <div v-if="list.data.value" class="rg-grid" style="margin-block-end: 16px">
    <button v-for="(n, s) in list.data.value.pipeline.stages" :key="s" type="button" class="rg-card rg-stat" :style="{ textAlign: 'start', cursor: 'pointer', outline: stage === s ? '2px solid var(--rg-accent-text)' : '' }" @click="stage = stage === s ? '' : String(s); list.reload()">
      <span class="rg-muted">{{ t(`crm.stage.${s}`) }}</span><b class="rg-num">{{ n }}</b>
    </button>
    <div class="rg-card rg-stat"><span class="rg-muted">{{ t('crm.conversion') }}</span><b class="rg-num">{{ list.data.value.pipeline.conversion_rate ?? '—' }}%</b><span class="rg-muted">{{ t('crm.due') }}: {{ list.data.value.pipeline.follow_ups_due }}</span></div>
  </div>
  <form v-if="show" class="rg-card rg-section" @submit.prevent="create">
    <div class="rg-grid">
      <div class="rg-field"><label for="lc">{{ t('crm.company') }}</label><input id="lc" v-model="f.company_name" class="rg-input" required /></div>
      <div class="rg-field"><label for="ls">{{ t('crm.sector') }}</label><input id="ls" v-model="f.sector" class="rg-input" /></div>
      <div class="rg-field"><label for="lsrc">{{ t('crm.source') }}</label><select id="lsrc" v-model="f.source" class="rg-select"><option v-for="s in ['referral', 'event', 'inbound', 'outbound', 'other']" :key="s" :value="s">{{ t(`crm.src.${s}`) }}</option></select></div>
      <div class="rg-field"><label for="le">{{ t('crm.expected') }}</label><input id="le" v-model.number="f.expected_monthly_tasks" type="number" min="0" class="rg-input rg-num" /></div>
      <div class="rg-field"><label for="lf">{{ t('crm.follow_up') }}</label><input id="lf" v-model="f.next_follow_up_on" type="date" class="rg-input" /></div>
    </div>
    <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
    <button class="rg-btn rg-btn-primary" :disabled="action.busy.value">{{ t('common.save') }}</button>
  </form>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('crm.company') }}</th><th>{{ t('crm.stage') }}</th><th>{{ t('crm.owner') }}</th><th>{{ t('crm.expected') }}</th><th>{{ t('crm.follow_up') }}</th></tr></thead>
      <tbody>
        <tr v-for="l in list.data.value?.data" :key="l.id">
          <td :data-label="t('crm.company')"><RouterLink :to="{ name: 'crm-lead', params: { id: l.id } }">{{ l.company_name }}</RouterLink></td>
          <td :data-label="t('crm.stage')"><span class="rg-chip rg-chip-info">{{ t(`crm.stage.${l.stage}`) }}</span></td>
          <td :data-label="t('crm.owner')">{{ l.owner ?? '—' }}</td>
          <td :data-label="t('crm.expected')" class="rg-num">{{ l.expected_monthly_tasks ?? '—' }}</td>
          <td :data-label="t('crm.follow_up')"><span :class="{ 'rg-chip rg-chip-warning': l.follow_up_due }">{{ l.next_follow_up_on ?? '—' }}</span></td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
</template>
