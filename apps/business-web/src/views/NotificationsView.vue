<script setup lang="ts">
import { StatePanel, formatDateTime, get, post, useI18n, useResource } from '@rafgo/web-core'

interface Note { id: string; category: string; type: string; data: Record<string, unknown>; read_at: string | null; created_at: string }

defineProps<{ org: string }>()
const { t, locale } = useI18n()
const list = useResource(() => get<{ data: Note[]; meta: { unread: number } }>('/me/notifications'))
async function readAll() {
  await post('/me/notifications/read-all')
  list.reload()
}
async function open(n: Note) {
  if (!n.read_at) await post(`/me/notifications/${n.id}/read`)
  list.reload()
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.notifications') }} <span v-if="list.data.value?.meta.unread" class="rg-chip rg-chip-warning rg-num">{{ list.data.value.meta.unread }}</span></h1>
    <button class="rg-btn rg-btn-secondary" :disabled="!list.data.value?.meta.unread" @click="readAll">{{ t('notifications.read_all') }}</button>
  </div>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <ul class="rg-list">
      <li v-for="n in list.data.value?.data" :key="n.id" :style="{ fontWeight: n.read_at ? 400 : 700 }" @click="open(n)">
        {{ t(`notification.${n.type}`) }} · <span class="rg-muted">{{ formatDateTime(n.created_at, locale) }}</span>
      </li>
    </ul>
  </StatePanel>
</template>
