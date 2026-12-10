<script setup lang="ts">
import { StatePanel, del, get, useAction, useI18n, useResource } from '@rafgo/web-core'
import type { WorkerPublic } from './types'

const props = defineProps<{ org: string }>()
const { t } = useI18n()
const list = useResource(() => get<{ data: WorkerPublic[] }>(`/organizations/${props.org}/favorites`))
const action = useAction()
async function remove(w: WorkerPublic) {
  if (await action.run(() => del(`/organizations/${props.org}/favorites/${w.id}`))) list.reload()
}
</script>

<template>
  <h1>{{ t('nav.favorites') }}</h1>
  <p class="rg-muted">{{ t('favorites.hint') }}</p>
  <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('common.name') }}</th><th>{{ t('task.rating') }}</th><th>{{ t('favorites.completed') }}</th><th>{{ t('common.actions') }}</th></tr></thead>
      <tbody>
        <tr v-for="w in list.data.value?.data" :key="w.id">
          <td :data-label="t('common.name')">{{ w.name }}</td>
          <td :data-label="t('task.rating')" class="rg-num">{{ w.rating_avg ?? '—' }} ({{ w.rating_count }})</td>
          <td :data-label="t('favorites.completed')" class="rg-num">{{ w.completed_slots }}</td>
          <td :data-label="t('common.actions')"><button class="rg-btn rg-btn-secondary" @click="remove(w)">{{ t('member.remove') }}</button></td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
</template>
