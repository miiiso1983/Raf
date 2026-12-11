import { reactive, computed } from 'vue'
import { configureApi, get, post } from './api'
import { useI18n } from './i18n'

export interface Context {
  key: string
  type: 'worker' | 'organization'
  organization_id?: string
  organization_type?: string
  name: Record<string, string> | string | null
  verification_status?: string
  roles?: { role: string; scope_type: string }[]
  permissions?: string[]
}

export interface Me {
  id: string
  phone: string
  full_name_ar: string | null
  full_name_en: string | null
  locale: string
  username?: string | null
  email?: string | null
  email_verified?: boolean
  has_password?: boolean
  mfa_enabled: boolean
  is_platform_staff: boolean
  contexts: Context[]
}

// Token kept in sessionStorage (cleared when the tab closes). ADR-015: move to Sanctum SPA cookies before pilot.
const state = reactive({
  token: sessionStorage.getItem('rg.token') as string | null,
  context: sessionStorage.getItem('rg.context') as string | null,
  me: null as Me | null,
})

export function initSession(baseUrl: string, onLogout: () => void): void {
  const { locale } = useI18n()
  configureApi({
    baseUrl,
    getToken: () => state.token,
    getContext: () => state.context,
    getLocale: () => locale.value,
    onUnauthenticated: () => {
      clearSession()
      onLogout()
    },
  })
}

export function setToken(token: string): void {
  state.token = token
  sessionStorage.setItem('rg.token', token)
}

export function clearSession(): void {
  state.token = null
  state.me = null
  state.context = null
  sessionStorage.removeItem('rg.token')
  sessionStorage.removeItem('rg.context')
  sessionStorage.removeItem('rg.admin')
}

export async function loadMe(): Promise<Me> {
  state.me = await get<Me>('/me')
  if (state.context && !state.me.contexts.some((c) => c.key === state.context)) switchContext(null)
  return state.me
}

export function switchContext(key: string | null): void {
  state.context = key
  if (key) sessionStorage.setItem('rg.context', key)
  else sessionStorage.removeItem('rg.context')
}

export async function logout(): Promise<void> {
  try {
    await post('/auth/logout')
  } finally {
    clearSession()
  }
}

export function useSession() {
  const activeContext = computed(() => state.me?.contexts.find((c) => c.key === state.context) ?? null)
  const can = (permission: string) => !!activeContext.value?.permissions?.includes(permission)
  return { state, activeContext, can, setToken, loadMe, switchContext, logout }
}

/** Device id for this browser (not a secret; groups tokens per device server-side). */
export function deviceUid(): string {
  let id = localStorage.getItem('rg.device')
  if (!id) {
    id = crypto.randomUUID()
    localStorage.setItem('rg.device', id)
  }
  return id
}
