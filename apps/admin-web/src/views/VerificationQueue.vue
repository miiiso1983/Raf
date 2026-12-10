<script setup lang="ts">
import { ref } from 'vue'
import { StatePanel, StatusChip, formatDateTime, get, useI18n, useResource } from '@rafgo/web-core'

interface Case { id: string; subject_type: string; status: string; submitted_at: string; sla_due_at: string; overdue: boolean }
const { t, locale } = useI18n()
const status = ref('open')
const type = ref('')
const list = useResource(() => get<{ data: Case[] }>(`/admin/verification/cases?status=${status.value}${type.value ? `&subject_type=${type.value}` : ''}`))
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('ver.queue') }}</h1>
    <div class="rg-row">
      <select v-model="status" class="rg-select" :aria-label="t('common.status')" @change="list.reload">
        <option value="open">{{ t('ver.filter.open') }}</option>
        <option v-for="s in ['verified', 'rejected']" :key="s" :value="s">{{ t(`status.${s}`) }}</option>
      </select>
      <select v-model="type" class="rg-select" :aria-label="t('ver.subject')" @change="list.reload">
        <option value="">—</option>
        <option value="worker_profile">{{ t('ver.subject.worker_profile') }}</option>
        <option value="organization">{{ t('ver.subject.organization') }}</option>
      </select>
    </div>
  </div>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('ver.subject') }}</th><th>{{ t('common.status') }}</th><th>{{ t('ver.submitted') }}</th><th>{{ t('ver.sla') }}</th><th></th></tr></thead>
      <tbody>
        <tr v-for="c in list.data.value?.data" :key="c.id">
          <td :data-label="t('ver.subject')">{{ t(`ver.subject.${c.subject_type}`) }}</td>
          <td :data-label="t('common.status')"><StatusChip :status="c.status" /></td>
          <td :data-label="t('ver.submitted')">{{ formatDateTime(c.submitted_at, locale) }}</td>
          <td :data-label="t('ver.sla')">
            {{ formatDateTime(c.sla_due_at, locale) }}
            <span v-if="c.overdue" class="rg-chip rg-chip-danger">{{ t('ver.overdue') }}</span>
          </td>
          <td><RouterLink :to="{ name: 'case', params: { id: c.id } }">{{ t('ver.case') }} ←</RouterLink></td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
</template>
