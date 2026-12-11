<script setup lang="ts">
import { ref } from 'vue'
import { DisputeStatus, StatePanel, formatDateTime, get, useI18n, useResource } from '@rafgo/web-core'
import type { Dispute } from './types'

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const filter = ref('open')
const list = useResource(() => get<{ data: Dispute[] }>(`/organizations/${props.org}/disputes${filter.value ? `?status=${filter.value}` : ''}`))
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.disputes') }}</h1>
    <select v-model="filter" class="rg-select" :aria-label="t('dispute.filter.all')" @change="list.reload()">
      <option value="open">{{ t('dispute.filter.open') }}</option>
      <option value="">{{ t('dispute.filter.all') }}</option>
    </select>
  </div>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('dispute.type') }}</th><th>{{ t('task.title') }}</th><th>{{ t('dispute.worker') }}</th><th>{{ t('dispute.title') }}</th><th>{{ t('common.date') }}</th></tr></thead>
      <tbody>
        <tr v-for="d in list.data.value?.data" :key="d.id">
          <td :data-label="t('dispute.type')"><RouterLink :to="{ name: 'dispute', params: { org, dispute: d.id } }">{{ t(`dispute.type.${d.type}`) }}</RouterLink></td>
          <td :data-label="t('task.title')">{{ d.task?.title ?? '—' }}</td>
          <td :data-label="t('dispute.worker')">{{ d.worker ?? '—' }}</td>
          <td :data-label="t('dispute.title')"><DisputeStatus :status="d.status" :outcome="d.outcome" /></td>
          <td :data-label="t('common.date')">{{ formatDateTime(d.created_at, locale) }}</td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
</template>
