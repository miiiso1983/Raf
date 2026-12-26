import { ref, shallowRef } from 'vue'
import { get, post } from './api'
import { t } from './i18n'

/** One row of the in-app Notification Center (REQ-NTF-001). Text is rendered from `type` + locale. */
export interface AppNotification {
  id: string
  category: string
  type: string
  data: Record<string, unknown>
  read_at: string | null
  created_at: string
}

interface Feed { data: AppNotification[]; meta: { unread: number } }

const POLL_MS = 60_000
const OPT_IN = 'rg.browser_alerts'

const items = shallowRef<AppNotification[]>([])
const unread = ref(0)
const browserState = ref<'unsupported' | 'default' | 'granted' | 'denied' | 'off'>('default')
let seen: Set<string> | null = null
let timer: ReturnType<typeof setInterval> | null = null
let users = 0

function supported(): boolean {
  return typeof window !== 'undefined' && 'Notification' in window
}

function readBrowserState(): void {
  if (!supported()) {
    browserState.value = 'unsupported'
    return
  }
  const p = Notification.permission
  browserState.value = p === 'granted' && localStorage.getItem(OPT_IN) === '0' ? 'off' : p
}

/** Readable line for a notification, falling back to a generic line for types newer than this build. */
export function notificationText(n: Pick<AppNotification, 'type' | 'data'>): string {
  const key = `notification.${n.type}`
  const text = t(key)
  const base = text === key ? t('notification.generic') : text
  const name = n.data?.name
  return typeof name === 'string' && name ? `${base} — ${name}` : base
}

async function refresh(): Promise<void> {
  let feed: Feed
  try {
    feed = await get<Feed>('/me/notifications?limit=10')
  } catch {
    return
  }
  items.value = feed.data
  unread.value = feed.meta.unread
  const fresh = feed.data.filter((n) => !n.read_at && seen && !seen.has(n.id))
  seen = new Set([...(seen ?? []), ...feed.data.map((n) => n.id)])
  if (browserState.value === 'granted' && document.visibilityState !== 'visible') {
    for (const n of fresh.slice(0, 3)) {
      try {
        const note = new Notification(t('push.app_name'), { body: notificationText(n), tag: n.id, lang: document.documentElement.lang })
        note.onclick = () => { window.focus(); listeners.forEach((fn) => fn(n)); note.close() }
      } catch {
        /* some browsers only allow notifications from a service worker */
      }
    }
  }
}

const listeners = new Set<(n: AppNotification) => void>()

function onVisible(): void {
  if (document.visibilityState === 'visible') void refresh()
}

/**
 * Shared notification feed for the web shells: unread count for the bell, the latest items for its menu,
 * a refresh every minute (and when the tab comes back), and optional browser alerts while the tab is in the background.
 */
export function useNotifications(onOpen?: (n: AppNotification) => void) {
  return {
    items,
    unread,
    browserState,
    refresh,
    start() {
      readBrowserState()
      if (onOpen) listeners.add(onOpen)
      users++
      if (users === 1) {
        seen = null
        void refresh()
        timer = setInterval(() => void refresh(), POLL_MS)
        document.addEventListener('visibilitychange', onVisible)
      }
    },
    stop() {
      if (onOpen) listeners.delete(onOpen)
      users = Math.max(0, users - 1)
      if (users === 0) {
        if (timer) clearInterval(timer)
        timer = null
        document.removeEventListener('visibilitychange', onVisible)
      }
    },
    async markRead(n: AppNotification) {
      if (n.read_at) return
      await post(`/me/notifications/${n.id}/read`)
      await refresh()
    },
    async markAllRead() {
      await post('/me/notifications/read-all')
      await refresh()
    },
    async enableBrowser() {
      if (!supported()) return
      localStorage.setItem(OPT_IN, '1')
      if (Notification.permission === 'default') await Notification.requestPermission()
      readBrowserState()
    },
    disableBrowser() {
      localStorage.setItem(OPT_IN, '0')
      readBrowserState()
    },
  }
}
