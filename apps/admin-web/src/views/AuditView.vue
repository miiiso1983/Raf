<script setup lang="ts">
import { ref } from 'vue'
import { StatePanel, formatDateTime, get, useI18n, useResource } from '@rafgo/web-core'

interface AuditRow { ulid: string; occurred_at: string; actor_type: string; action: string; entity_type: string | null; request_id: string | null }
const { t, locale } = useI18n()
const action = ref('')
const list = useResource(() => get<{ data: AuditRow[] }>(`/admin/audit?limit=100${action.value ? `&action=${encodeURIComponent(action.value)}` : ''}`))
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('audit.title') }}</h1>
    <form class="rg-row" role="search" @submit.prevent="list.reload">
      <input v-model="action" class="rg-input" dir="ltr" placeholder="settings.updated" :aria-label="t('audit.filter')" />
      <button class="rg-btn rg-btn-secondary">{{ t('common.search') }}</button>
    </form>
  </div>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('audit.time') }}</th><th>{{ t('audit.action') }}</th><th>{{ t('audit.actor') }}</th><th>{{ t('audit.entity') }}</th></tr></thead>
      <tbody>
        <tr v-for="r in list.data.value?.data" :key="r.ulid">
          <td :data-label="t('audit.time')">{{ formatDateTime(r.occurred_at, locale) }}</td>
          <td :data-label="t('audit.action')" dir="ltr">{{ r.action }}</td>
          <td :data-label="t('audit.actor')">{{ r.actor_type }}</td>
          <td :data-label="t('audit.entity')" dir="ltr">{{ r.entity_type ?? '—' }}</td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
</template>
