<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { StatePanel, formatDateTime, get, post, useAction, useI18n, useResource } from '@rafgo/web-core'

export interface Signal { id: number; kind: string; severity: string; status: string; subject: { type: string; name: string | null; id: string | null; task?: string | null }; data: Record<string, unknown> | null; case_id: string | null; created_at: string }
interface Case { id: string; title: string; severity: string; status: string; outcome: string | null; subject: { type: string; name: string | null }; assigned_to: string | null; restricted_until: string | null; signals_count: number; created_at: string }
const { t, locale } = useI18n()
const router = useRouter()
const tab = ref<'signals' | 'cases'>('signals')
const f = reactive({ kind: '', severity: '' })
const signals = useResource(() => get<{ data: Signal[]; counts: Record<string, number>; kinds: string[] }>(`/admin/risk/signals?${new URLSearchParams({ kind: f.kind, severity: f.severity })}`))
const cases = useResource(() => get<{ data: Case[] }>('/admin/risk/cases'))
const picked = ref<number[]>([])
const c = reactive({ title: '', severity: 'medium' })
const action = useAction()
const tone = (s: string) => ({ high: 'danger', medium: 'warning', low: 'info' }[s] ?? 'info')
const pickedSubjects = computed(() => new Set((signals.data.value?.data ?? []).filter((s) => picked.value.includes(s.id)).map((s) => `${s.subject.type}:${s.subject.id}`)).size)

async function scan() {
  const r = await action.run(() => post<{ created: number }>('/admin/risk/scan'), (x) => t('risk.scanned', { n: x.created }))
  if (r) signals.reload()
}
const dismissing = ref<number | null>(null)
const dismissReason = ref('')
async function dismiss(s: Signal) {
  if (await action.run(() => post(`/admin/risk/signals/${s.id}/dismiss`, { reason: dismissReason.value }))) {
    dismissing.value = null
    dismissReason.value = ''
    signals.reload()
  }
}
async function openCase() {
  const r = await action.run(() => post<Case>('/admin/risk/cases', { signal_ids: picked.value, title: c.title, severity: c.severity }))
  if (r) router.push({ name: 'risk-case', params: { id: r.id } })
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.risk_center') }}</h1>
    <div class="rg-row">
      <button class="rg-btn" :class="tab === 'signals' ? 'rg-btn-primary' : 'rg-btn-secondary'" @click="tab = 'signals'">{{ t('risk.signals') }}</button>
      <button class="rg-btn" :class="tab === 'cases' ? 'rg-btn-primary' : 'rg-btn-secondary'" @click="tab = 'cases'">{{ t('risk.cases') }}</button>
      <button class="rg-btn rg-btn-secondary" data-testid="risk-scan" :disabled="action.busy.value" @click="scan">{{ t('risk.scan') }}</button>
    </div>
  </div>
  <p class="rg-banner rg-banner-warning">{{ t('risk.no_auto') }}</p>
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
  <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>

  <template v-if="tab === 'signals'">
    <div class="rg-row rg-card" style="margin-block-end: 16px">
      <select v-model="f.kind" class="rg-select" :aria-label="t('risk.kind')" @change="signals.reload()">
        <option value="">{{ t('risk.kind') }}: {{ t('adm.all') }}</option>
        <option v-for="k in signals.data.value?.kinds" :key="k" :value="k">{{ t(`risk.kind.${k}`) }} ({{ signals.data.value?.counts[k] ?? 0 }})</option>
      </select>
      <select v-model="f.severity" class="rg-select" :aria-label="t('risk.severity')" @change="signals.reload()">
        <option value="">{{ t('risk.severity') }}: {{ t('adm.all') }}</option><option v-for="k in ['high', 'medium', 'low']" :key="k" :value="k">{{ t(`risk.sev.${k}`) }}</option>
      </select>
    </div>
    <form v-if="picked.length" class="rg-card rg-row" style="margin-block-end: 16px" @submit.prevent="openCase">
      <input v-model="c.title" class="rg-input" :placeholder="t('risk.case_title')" :aria-label="t('risk.case_title')" required style="flex: 1; width: auto" />
      <select v-model="c.severity" class="rg-select" :aria-label="t('risk.severity')"><option v-for="k in ['high', 'medium', 'low']" :key="k" :value="k">{{ t(`risk.sev.${k}`) }}</option></select>
      <button class="rg-btn rg-btn-primary" :disabled="pickedSubjects !== 1 || action.busy.value">{{ t('risk.open_case') }} ({{ picked.length }})</button>
    </form>
    <StatePanel :loading="signals.loading.value" :error="signals.error.value" :empty="!signals.data.value?.data.length" @retry="signals.reload">
      <table class="rg-table">
        <thead><tr><th><span class="rg-sr-only">✓</span></th><th>{{ t('risk.kind') }}</th><th>{{ t('risk.severity') }}</th><th>{{ t('risk.subject') }}</th><th>{{ t('common.date') }}</th><th></th></tr></thead>
        <tbody>
          <tr v-for="s in signals.data.value?.data" :key="s.id">
            <td><input v-model="picked" type="checkbox" :value="s.id" :aria-label="t(`risk.kind.${s.kind}`)" /></td>
            <td :data-label="t('risk.kind')">{{ t(`risk.kind.${s.kind}`) }}</td>
            <td :data-label="t('risk.severity')"><span :class="['rg-chip', `rg-chip-${tone(s.severity)}`]">{{ t(`risk.sev.${s.severity}`) }}</span></td>
            <td :data-label="t('risk.subject')">{{ s.subject.name ?? '—' }}<span v-if="s.subject.task" class="rg-muted"> · {{ s.subject.task }}</span></td>
            <td :data-label="t('common.date')">{{ formatDateTime(s.created_at, locale) }}</td>
            <td>
              <form v-if="dismissing === s.id" class="rg-row" style="flex-wrap: nowrap" @submit.prevent="dismiss(s)">
                <input v-model="dismissReason" class="rg-input" :placeholder="t('risk.dismiss_reason')" :aria-label="t('risk.dismiss_reason')" required style="width: 180px" />
                <button class="rg-btn rg-btn-secondary" :disabled="!dismissReason">{{ t('common.confirm') }}</button>
              </form>
              <button v-else class="rg-btn rg-btn-ghost" @click="dismissing = s.id">{{ t('risk.dismiss') }}</button>
            </td>
          </tr>
        </tbody>
      </table>
    </StatePanel>
  </template>
  <StatePanel v-else :loading="cases.loading.value" :error="cases.error.value" :empty="!cases.data.value?.data.length" @retry="cases.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('risk.case_title') }}</th><th>{{ t('risk.subject') }}</th><th>{{ t('risk.severity') }}</th><th>{{ t('dispute.title') }}</th><th>{{ t('dispute.assigned_to') }}</th></tr></thead>
      <tbody>
        <tr v-for="x in cases.data.value?.data" :key="x.id">
          <td :data-label="t('risk.case_title')"><RouterLink :to="{ name: 'risk-case', params: { id: x.id } }">{{ x.title }}</RouterLink></td>
          <td :data-label="t('risk.subject')">{{ x.subject.name ?? '—' }}</td>
          <td :data-label="t('risk.severity')"><span :class="['rg-chip', `rg-chip-${tone(x.severity)}`]">{{ t(`risk.sev.${x.severity}`) }}</span></td>
          <td :data-label="t('dispute.title')">{{ t(`risk.status.${x.status}`) }}<template v-if="x.outcome"> · {{ t(`risk.outcome.${x.outcome}`) }}</template></td>
          <td :data-label="t('dispute.assigned_to')">{{ x.assigned_to ?? '—' }}</td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
</template>
