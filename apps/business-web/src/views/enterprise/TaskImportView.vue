<script setup lang="ts">
import { formatDateTime, get, useI18n, useResource } from '@rafgo/web-core'
import { StatusChip } from '@rafgo/web-core'
import ImportPanel from './ImportPanel.vue'
import type { ImportResult } from './types'

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const history = useResource(() => get<{ data: ImportResult[] }>(`/organizations/${props.org}/imports`))
</script>

<template>
  <h1>{{ t('nav.import') }}</h1>
  <p class="rg-muted">{{ t('imp.tasks_hint') }}</p>
  <ImportPanel :org="org" kind="tasks" @imported="history.reload()" />
  <section class="rg-card rg-section">
    <h2>{{ t('imp.history') }}</h2>
    <ul class="rg-list">
      <li v-for="j in history.data.value?.data ?? []" :key="j.id" class="rg-list-item">
        <StatusChip :status="j.status" /> {{ t(`imp.kind.${j.kind}`) }} · {{ j.filename }} · {{ t('imp.rows', { n: j.total_rows }) }}<template v-if="j.dry_run"> · {{ t('imp.dry_run') }}</template> · {{ formatDateTime(j.created_at, locale) }}
      </li>
    </ul>
  </section>
  <p><RouterLink :to="{ name: 'tasks', params: { org } }">{{ t('imp.go_tasks') }}</RouterLink></p>
</template>
