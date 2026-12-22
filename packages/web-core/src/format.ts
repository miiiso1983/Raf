// Locale-aware formatting. IQD has no decimals in practice; money uses tabular numerals in CSS (.rg-num).

const ARABIC_INDIC = '٠١٢٣٤٥٦٧٨٩'

export function toArabicIndic(s: string): string {
  return s.replace(/[0-9]/g, (d) => ARABIC_INDIC[Number(d)])
}

/** formatIQD(25000, 'ar') → "25,000 د.ع" (Western digits by default, OD-17). */
export function formatIQD(amount: number, locale: string, arabicDigits = false): string {
  if (!Number.isSafeInteger(amount)) throw new Error('IQD amounts must be safe integers')
  const grouped = Math.abs(amount).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',')
  const sign = amount < 0 ? '-' : ''
  if (locale === 'en') return `IQD ${sign}${grouped}`
  const s = `${sign}${grouped} د.ع`
  return arabicDigits ? toArabicIndic(s).replace(/,/g, '٬') : s
}

export function formatDateTime(iso: string | null | undefined, locale: string): string {
  if (!iso) return '—'
  return new Intl.DateTimeFormat(locale === 'en' ? 'en-GB' : 'ar-IQ-u-nu-latn', {
    dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Baghdad',
  }).format(new Date(iso))
}

/** Time of day in Baghdad, e.g. "09:30". */
export function formatTime(iso: string | null | undefined, locale: string): string {
  if (!iso) return '—'
  return new Intl.DateTimeFormat(locale === 'en' ? 'en-GB' : 'ar-IQ-u-nu-latn', { timeStyle: 'short', timeZone: 'Asia/Baghdad' }).format(new Date(iso))
}

/** Weekday and date in Baghdad, e.g. "Tuesday 22 December". */
export function formatDate(iso: string | null | undefined, locale: string): string {
  if (!iso) return '—'
  return new Intl.DateTimeFormat(locale === 'en' ? 'en-GB' : 'ar-IQ-u-nu-latn', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'Asia/Baghdad' }).format(new Date(iso))
}

/** Pick the best translation from a {ar, en, ku} object. */
export function localized(value: Record<string, string | null | undefined> | null | undefined, locale: string): string {
  if (!value) return ''
  return value[locale] || value.ar || value.en || Object.values(value).find(Boolean) || ''
}
