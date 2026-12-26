import { describe, expect, it } from 'vitest'
import { formatDate, formatIQD, formatTime, localized, toArabicIndic } from './format'
import { toApiError } from './api'

describe('formatIQD', () => {
  it('formats Arabic with Western digits by default', () => expect(formatIQD(25000, 'ar')).toBe('25,000 د.ع'))
  it('formats Arabic-Indic digits on request', () => expect(formatIQD(1250000, 'ar', true)).toBe('١٬٢٥٠٬٠٠٠ د.ع'))
  it('formats English', () => expect(formatIQD(500, 'en')).toBe('IQD 500'))
  it('rejects non-integers (no floats for money)', () => expect(() => formatIQD(10.5, 'en')).toThrow())
})

describe('Baghdad day and time', () => {
  it('shows the local clock and the local day', () => {
    expect(formatTime('2026-12-22T21:30:00Z', 'en')).toBe('00:30')
    expect(formatDate('2026-12-22T21:30:00Z', 'en')).toMatch(/^Wednesday,? 23 December$/)
    expect(formatTime(null, 'ar')).toBe('—')
  })
})

describe('helpers', () => {
  it('converts digits', () => expect(toArabicIndic('2026')).toBe('٢٠٢٦'))
  it('picks translation with fallback', () => {
    expect(localized({ ar: 'سوق', en: 'Market' }, 'en')).toBe('Market')
    expect(localized({ ar: 'سوق' }, 'ku')).toBe('سوق')
  })
  it('maps problem+json to ApiError', () => {
    const e = toApiError(409, { code: 'retail.duplicate', message: 'dup', existing: { id: 'X' }, status: 409 })
    expect(e.code).toBe('retail.duplicate')
    expect(e.extra.existing).toEqual({ id: 'X' })
  })
})
