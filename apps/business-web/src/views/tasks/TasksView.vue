<script setup lang="ts">
import { ref, watch } from 'vue'
import { StatePanel, StatusChip, formatDateTime, formatIQD, get, useI18n, useResource, useSession } from '@rafgo/web-core'
import { lastTask, type TaskCard } from './types'

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const status = ref('draft,published,filled,in_execution')
const list = useResource(() => get<{ data: TaskCard[] }>(`/organizations/${props.org}/tasks?status=${status.value}`))
const last = useResource(() => lastTask(props.org), can('tasks.create_draft'))
watch(status, () => list.reload())
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.tasks') }}</h1>
    <div class="rg-row">
      <label class="rg-sr-only" for="tstatus">{{ t('common.status') }}</label>
      <select id="tstatus" v-model="status" class="rg-select">
        <option value="draft,published,filled,in_execution">{{ t('task.filter.current') }}</option>
        <option value="draft">{{ t('status.draft') }}</option>
        <option value="published,filled">{{ t('task.filter.open') }}</option>
        <option value="completed,expired,cancelled">{{ t('task.filter.past') }}</option>
      </select>
      <RouterLink v-if="last.data.value" class="rg-btn rg-btn-secondary" :to="{ name: 'task-new', params: { org }, query: { repeat: last.data.value.id } }" data-testid="repeat-last">{{ t('task.repeat_last') }}</RouterLink>
      <RouterLink v-if="can('tasks.create_draft')" class="rg-btn rg-btn-primary" :to="{ name: 'task-new', params: { org } }">{{ t('task.new') }}</RouterLink>
    </div>
  </div>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead>
        <tr><th>{{ t('task.title') }}</th><th>{{ t('task.when') }}</th><th>{{ t('task.workers') }}</th><th>{{ t('task.pay') }}</th><th>{{ t('common.status') }}</th></tr>
      </thead>
      <tbody>
        <tr v-for="x in list.data.value?.data" :key="x.id">
          <td :data-label="t('task.title')">
            <RouterLink :to="{ name: 'task', params: { org, task: x.id } }">{{ x.title }}</RouterLink>
            <span v-if="x.is_urgent" class="rg-chip rg-chip-danger">{{ t('task.urgent') }}</span>
          </td>
          <td :data-label="t('task.when')">{{ formatDateTime(x.starts_at, locale) }}</td>
          <td :data-label="t('task.workers')" class="rg-num">{{ x.booked_count }} / {{ x.required_workers }}</td>
          <td :data-label="t('task.pay')">{{ formatIQD(x.pay_per_worker_iqd, locale) }}</td>
          <td :data-label="t('common.status')"><StatusChip :status="x.posting_status" /></td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
</template>
