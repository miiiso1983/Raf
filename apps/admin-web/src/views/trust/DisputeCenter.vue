<script setup lang="ts">
import { reactive } from 'vue'
import { DisputeStatus, StatePanel, formatDateTime, get, useI18n, useResource } from '@rafgo/web-core'

interface Row { id: string; type: string; status: string; outcome: string | null; organization: string | null; worker: string | null; assigned_to: string | null; appeal_of: string | null; created_at: string; task: { title: string } | null }
const { t, locale } = useI18n()
const TYPES = ['attendance', 'quality', 'payment', 'cancellation', 'overtime', 'rating_appeal', 'safety']
const f = reactive({ status: 'active', type: '', mine: false })
const list = useResource(() => get<{ data: Row[]; counts: Record<string, number> }>(`/admin/disputes?${new URLSearchParams({ status: f.status, type: f.type, mine: f.mine ? '1' : '' })}`))
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.dispute_center') }}</h1>
    <div class="rg-row">
      <span v-for="(n, s) in list.data.value?.counts" :key="s" class="rg-chip rg-chip-warning">{{ t(`dispute.status.${s}`) }} · <span class="rg-num">{{ n }}</span></span>
    </div>
  </div>
  <div class="rg-row rg-card" style="margin-block-end: 16px">
    <select v-model="f.status" class="rg-select" :aria-label="t('dispute.title')" @change="list.reload()">
      <option value="active">{{ t('adm.active') }}</option><option value="resolved">{{ t('dispute.status.resolved') }}</option><option value="closed">{{ t('dispute.status.closed') }}</option><option value="">{{ t('adm.all') }}</option>
    </select>
    <select v-model="f.type" class="rg-select" :aria-label="t('dispute.type')" @change="list.reload()">
      <option value="">{{ t('dispute.type') }}: {{ t('adm.all') }}</option><option v-for="k in TYPES" :key="k" :value="k">{{ t(`dispute.type.${k}`) }}</option>
    </select>
    <label class="rg-row" style="gap: 6px"><input v-model="f.mine" type="checkbox" @change="list.reload()" />{{ t('adm.mine') }}</label>
  </div>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('dispute.type') }}</th><th>{{ t('adm.parties') }}</th><th>{{ t('dispute.assigned_to') }}</th><th>{{ t('dispute.title') }}</th><th>{{ t('common.date') }}</th></tr></thead>
      <tbody>
        <tr v-for="d in list.data.value?.data" :key="d.id">
          <td :data-label="t('dispute.type')"><RouterLink :to="{ name: 'dispute', params: { id: d.id } }">{{ t(`dispute.type.${d.type}`) }}</RouterLink><span v-if="d.appeal_of" class="rg-chip rg-chip-info" style="margin-inline-start: 6px">{{ t('dispute.appeal') }}</span></td>
          <td :data-label="t('adm.parties')">{{ d.organization ?? '—' }} · {{ d.worker ?? '—' }}</td>
          <td :data-label="t('dispute.assigned_to')">{{ d.assigned_to ?? '—' }}</td>
          <td :data-label="t('dispute.title')"><DisputeStatus :status="d.status" :outcome="d.outcome" /></td>
          <td :data-label="t('common.date')">{{ formatDateTime(d.created_at, locale) }}</td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
</template>
