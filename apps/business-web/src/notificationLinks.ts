import type { RouteLocationRaw } from 'vue-router'
import type { AppNotification } from '@rafgo/web-core'

const WORK = new Set(['work.submitted', 'work.on_the_way', 'work.arrived', 'work.awaiting_site_approval', 'work.no_show', 'extension.proposed', 'extension.accepted'])

/** The page a notification is about, inside the current organization; null when there is none. */
export function notificationLink(org: string, n: AppNotification): RouteLocationRaw | null {
  const d = n.data ?? {}
  const s = (k: string) => (typeof d[k] === 'string' && d[k] ? (d[k] as string) : null)
  const task = s('task_id')
  if (WORK.has(n.type) && task && s('assignment_id')) return { name: 'work', params: { org, task, assignment: s('assignment_id')! } }
  if (s('request_id')) return { name: 'approval', params: { org, approval: s('request_id')! } }
  if (s('receivable_id')) return { name: 'receivable', params: { org, receivable: s('receivable_id')! } }
  if (s('dispute_id')) return { name: 'dispute', params: { org, dispute: s('dispute_id')! } }
  if (s('conversation_id')) return { name: 'messages', params: { org } }
  if (task) return { name: 'task', params: { org, task } }
  if (n.type.startsWith('verification.')) return { name: 'overview', params: { org } }
  return null
}
