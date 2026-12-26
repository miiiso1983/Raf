<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'
import { StatePanel, StatusChip, formatDateTime, formatIQD, get, useI18n, useResource } from '@rafgo/web-core'
import type { Receivable } from './types'

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const filter = ref<'open' | 'overdue' | 'paid' | 'all'>(useRoute().query.filter === 'overdue' ? 'overdue' : 'open')
const query = computed(() => ({ open: '?status=open', overdue: '?overdue=1', paid: '?status=paid', all: '' }[filter.value]))
const list = useResource(() => get<{ data: Receivable[]; totals: { open_count: number; open_iqd: number; overdue_iqd: number } }>(`/organizations/${props.org}/receivables${query.value}`))
function show(f: typeof filter.value) {
  filter.value = f
  list.reload()
}
</script>

<template>
  <div class="rg-toolbar"><h1>{{ t('nav.receivables') }}</h1></div>
  <p class="rg-muted">{{ t('fin.direct_note') }}</p>
  <div v-if="list.data.value" class="rg-grid rg-section">
    <div class="rg-card"><div class="rg-muted">{{ t('fin.open_total') }}</div><div class="rg-kpi rg-num" data-testid="open-total">{{ formatIQD(list.data.value.totals.open_iqd, locale) }}</div><div class="rg-muted">{{ t('fin.open_count', { n: list.data.value.totals.open_count }) }}</div></div>
    <div class="rg-card"><div class="rg-muted">{{ t('fin.overdue_total') }}</div><div class="rg-kpi rg-num">{{ formatIQD(list.data.value.totals.overdue_iqd, locale) }}</div></div>
  </div>
  <div class="rg-row" role="tablist">
    <button v-for="f in (['open', 'overdue', 'paid', 'all'] as const)" :key="f" role="tab" :aria-selected="filter === f" :class="['rg-btn', filter === f ? 'rg-btn-primary' : 'rg-btn-secondary']" @click="show(f)">{{ t(`fin.filter.${f}`) }}</button>
  </div>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" :empty-text="t('fin.none')" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('fin.worker') }}</th><th>{{ t('task.title') }}</th><th>{{ t('fin.total') }}</th><th>{{ t('fin.outstanding') }}</th><th>{{ t('fin.due') }}</th><th>{{ t('common.status') }}</th><th></th></tr></thead>
      <tbody>
        <tr v-for="r in list.data.value?.data" :key="r.id">
          <td :data-label="t('fin.worker')">{{ r.worker?.name }}</td>
          <td :data-label="t('task.title')">{{ r.task?.title }}</td>
          <td :data-label="t('fin.total')" class="rg-num">{{ formatIQD(r.total_iqd, locale) }}</td>
          <td :data-label="t('fin.outstanding')" class="rg-num">{{ formatIQD(r.outstanding_iqd, locale) }}</td>
          <td :data-label="t('fin.due')">{{ formatDateTime(r.due_at, locale) }}</td>
          <td :data-label="t('common.status')">
            <StatusChip :status="r.status" />
            <span v-if="r.overdue" class="rg-chip rg-chip-danger">{{ t('fin.overdue') }}</span>
            <span v-if="r.dispute_open" class="rg-chip rg-chip-danger">{{ t('fin.disputed') }}</span>
          </td>
          <td><RouterLink class="rg-btn rg-btn-secondary" :to="{ name: 'receivable', params: { org, receivable: r.id } }">{{ t('fin.view') }}</RouterLink></td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
</template>
