<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter, type RouteLocationRaw } from 'vue-router'
import { formatDateTime } from '../format'
import { useI18n } from '../i18n'
import { notificationText, useNotifications, type AppNotification } from '../notifications'
import NavIcon from './NavIcon.vue'

/**
 * Top-bar bell (REQ-NTF-001): unread badge, the latest notifications in a menu, a link to the full list,
 * and the switch for browser alerts. `resolve` maps a notification to the page it is about, if any.
 */
const props = defineProps<{ resolve?: (n: AppNotification) => RouteLocationRaw | null; allTo?: RouteLocationRaw }>()
const { t, locale } = useI18n()
const router = useRouter()
const route = useRoute()
const open = ref(false)
const root = ref<HTMLElement | null>(null)

async function go(n: AppNotification) {
  open.value = false
  await feed.markRead(n).catch(() => undefined)
  const to = props.resolve?.(n)
  if (to) router.push(to)
}
const feed = useNotifications((n) => void go(n))

function outside(e: MouseEvent) {
  if (open.value && root.value && !root.value.contains(e.target as Node)) open.value = false
}
watch(() => route.fullPath, () => { open.value = false })
onMounted(() => {
  feed.start()
  document.addEventListener('click', outside)
})
onBeforeUnmount(() => {
  feed.stop()
  document.removeEventListener('click', outside)
})
</script>

<template>
  <div ref="root" class="rg-bell">
    <button class="rg-iconbtn" type="button" :aria-expanded="open" :aria-label="t('notif.bell')" :title="t('notif.bell')" @click="open = !open">
      <NavIcon name="bell" />
      <span v-if="feed.unread.value" class="rg-badge rg-bell-count rg-num">{{ feed.unread.value > 99 ? '99+' : feed.unread.value }}</span>
    </button>
    <div v-if="open" class="rg-bell-menu" role="dialog" :aria-label="t('notif.bell')">
      <div class="rg-bell-head">
        <strong>{{ t('notif.bell') }}</strong>
        <button class="rg-btn rg-btn-ghost" type="button" :disabled="!feed.unread.value" @click="feed.markAllRead()">{{ t('notif.read_all') }}</button>
      </div>
      <ul v-if="feed.items.value.length" class="rg-bell-list">
        <li v-for="n in feed.items.value" :key="n.id">
          <button type="button" :class="{ 'is-unread': !n.read_at }" @click="go(n)">
            <span>{{ notificationText(n) }}</span>
            <small class="rg-muted">{{ formatDateTime(n.created_at, locale) }}</small>
          </button>
        </li>
      </ul>
      <p v-else class="rg-muted rg-bell-empty">{{ t('notif.empty') }}</p>
      <div class="rg-bell-foot">
        <RouterLink v-if="allTo" :to="allTo">{{ t('notif.see_all') }}</RouterLink>
        <button v-if="feed.browserState.value === 'default' || feed.browserState.value === 'off'" class="rg-btn rg-btn-secondary" type="button" @click="feed.enableBrowser()">{{ t('notif.browser.enable') }}</button>
        <small v-else-if="feed.browserState.value === 'denied'" class="rg-muted">{{ t('notif.browser.blocked') }}</small>
      </div>
    </div>
  </div>
</template>
