<script setup lang="ts">
import { onBeforeUnmount, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { StatePanel, formatDateTime, get, notificationText, put, useI18n, useNotifications, useResource, type AppNotification } from '@rafgo/web-core'
import { notificationLink } from '../notificationLinks'

interface Pref { category: string; mandatory: boolean; push: boolean }

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const router = useRouter()
const feed = useNotifications()
const list = useResource(() => get<{ data: AppNotification[]; meta: { unread: number } }>('/me/notifications?limit=50'))
const prefs = useResource(() => get<{ data: Pref[] }>('/me/notification-preferences'))

onMounted(() => feed.start())
onBeforeUnmount(() => feed.stop())

async function readAll() {
  await feed.markAllRead()
  list.reload()
}
async function open(n: AppNotification) {
  await feed.markRead(n).catch(() => undefined)
  const to = notificationLink(props.org, n)
  if (to) router.push(to)
  else list.reload()
}
async function toggle(p: Pref) {
  const res = await put<{ data: Pref[] }>('/me/notification-preferences', { preferences: [{ category: p.category, push: !p.push }] })
  prefs.data.value = res
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.notifications') }} <span v-if="list.data.value?.meta.unread" class="rg-chip rg-chip-warning rg-num">{{ list.data.value.meta.unread }}</span></h1>
    <button class="rg-btn rg-btn-secondary" :disabled="!list.data.value?.meta.unread" @click="readAll">{{ t('notifications.read_all') }}</button>
  </div>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <ul class="rg-list">
      <li v-for="n in list.data.value?.data" :key="n.id" :style="{ fontWeight: n.read_at ? 400 : 700, cursor: 'pointer' }" @click="open(n)">
        {{ notificationText(n) }} · <span class="rg-muted">{{ formatDateTime(n.created_at, locale) }}</span>
      </li>
    </ul>
  </StatePanel>

  <section class="rg-card" style="margin-block-start: var(--rg-space-4)">
    <h2>{{ t('notif.browser.title') }}</h2>
    <p v-if="feed.browserState.value === 'granted'">
      {{ t('notif.browser.on') }}
      <button class="rg-btn rg-btn-ghost" type="button" @click="feed.disableBrowser()">{{ t('notif.browser.off') }}</button>
    </p>
    <p v-else-if="feed.browserState.value === 'denied'" class="rg-muted">{{ t('notif.browser.blocked') }}</p>
    <p v-else-if="feed.browserState.value === 'unsupported'" class="rg-muted">{{ t('notif.browser.unsupported') }}</p>
    <button v-else class="rg-btn rg-btn-primary" type="button" @click="feed.enableBrowser()">{{ t('notif.browser.enable') }}</button>
  </section>

  <section class="rg-card" style="margin-block-start: var(--rg-space-4)">
    <h2>{{ t('notif.prefs.title') }}</h2>
    <p class="rg-muted">{{ t('notif.prefs.hint') }}</p>
    <StatePanel :loading="prefs.loading.value" :error="prefs.error.value" :empty="false" @retry="prefs.reload">
      <ul class="rg-list">
        <li v-for="p in prefs.data.value?.data" :key="p.category">
          <label style="display: flex; align-items: center; gap: var(--rg-space-2)">
            <input type="checkbox" :checked="p.push" :disabled="p.mandatory" @change="toggle(p)" />
            {{ t(`notif.category.${p.category}`) }}
            <span v-if="p.mandatory" class="rg-chip rg-chip-info">{{ t('notif.prefs.mandatory') }}</span>
          </label>
        </li>
      </ul>
    </StatePanel>
  </section>
</template>
