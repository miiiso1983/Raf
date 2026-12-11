import { ref, computed } from 'vue'

export type Locale = 'ar' | 'en' | 'ku'
export type Messages = Record<string, Record<string, string>>

const locale = ref<Locale>(((typeof sessionStorage === 'undefined' ? null : sessionStorage.getItem('rg.locale')) as Locale) || 'ar')
let catalog: Messages = {}

export function registerMessages(m: Messages): void {
  for (const [lang, entries] of Object.entries(m)) catalog[lang] = { ...(catalog[lang] ?? {}), ...entries }
}

export function setLocale(l: Locale): void {
  locale.value = l
  sessionStorage.setItem('rg.locale', l)
  applyDocumentLocale()
}

export function applyDocumentLocale(): void {
  document.documentElement.lang = locale.value
  document.documentElement.dir = locale.value === 'en' ? 'ltr' : 'rtl'
}

export function t(key: string, params: Record<string, string | number> = {}): string {
  const msg = catalog[locale.value]?.[key] ?? catalog.ar?.[key] ?? key
  return msg.replace(/:(\w+)/g, (_, k) => String(params[k] ?? `:${k}`))
}

export function useI18n() {
  return { locale, t, setLocale, isRtl: computed(() => locale.value !== 'en') }
}
