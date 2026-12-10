<script setup lang="ts">
import { StatePanel, StatusChip, get, post, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'

interface Schedule { id: string; status: string; weekdays: number[]; start_time: string; end_time: string; start_date: string; end_date: string; auto_publish: boolean; occurrences: number; template: { title: string } }

const props = defineProps<{ org: string }>()
const { t } = useI18n()
const { can } = useSession()
const list = useResource(() => get<{ data: Schedule[] }>(`/organizations/${props.org}/recurring-schedules`))
const action = useAction()
async function stop(s: Schedule) {
  if (!confirm(t('recurring.stop_confirm'))) return
  if (await action.run(() => post(`/organizations/${props.org}/recurring-schedules/${s.id}/stop`), t('recurring.stopped'))) list.reload()
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.recurring') }}</h1>
    <RouterLink v-if="can('tasks.create_draft')" class="rg-btn rg-btn-primary" :to="{ name: 'task-new', params: { org } }">{{ t('task.new') }}</RouterLink>
  </div>
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
  <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('task.title') }}</th><th>{{ t('task.weekdays') }}</th><th>{{ t('task.when') }}</th><th>{{ t('recurring.occurrences') }}</th><th>{{ t('common.status') }}</th><th>{{ t('common.actions') }}</th></tr></thead>
      <tbody>
        <tr v-for="s in list.data.value?.data" :key="s.id">
          <td :data-label="t('task.title')">{{ s.template.title }}</td>
          <td :data-label="t('task.weekdays')">{{ s.weekdays.map((d) => t(`weekday.${d}`)).join('، ') }}</td>
          <td :data-label="t('task.when')"><bdi dir="ltr">{{ s.start_time }}–{{ s.end_time }}</bdi> · <bdi dir="ltr">{{ s.start_date }} → {{ s.end_date }}</bdi></td>
          <td :data-label="t('recurring.occurrences')" class="rg-num">{{ s.occurrences }}</td>
          <td :data-label="t('common.status')"><StatusChip :status="s.status" /></td>
          <td :data-label="t('common.actions')"><button v-if="s.status === 'active' && can('tasks.cancel')" class="rg-btn rg-btn-secondary" @click="stop(s)">{{ t('recurring.stop') }}</button></td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
</template>
