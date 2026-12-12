import { describe, expect, it } from 'vitest'
import { addMonths, baghdadDay, daysTouched, groupHours, isoWeekday, monthDays, withinHours } from './calendar'

describe('baghdad calendar', () => {
  it('takes the day from Baghdad time, not UTC', () => {
    expect(baghdadDay('2026-12-12T21:30:00Z')).toBe('2026-12-13')
    expect(baghdadDay('2026-12-12T20:59:00Z')).toBe('2026-12-12')
  })
  it('covers a month with whole weeks that start on Saturday', () => {
    const days = monthDays('2026-12')
    expect(days[0]).toBe('2026-11-28')
    expect(isoWeekday(days[0])).toBe(6)
    expect(days.length % 7).toBe(0)
    expect(days).toContain('2026-12-31')
    expect(monthDays('2026-08')[0]).toBe('2026-08-01')
    for (let m = '2026-01'; m < '2031-01'; m = addMonths(m, 1)) {
      const d = monthDays(m)
      expect(d.length <= 42 && d.length % 7 === 0 && d.filter((x) => x.startsWith(m)).length >= 28).toBe(true)
    }
  })
  it('moves between months over the year end', () => {
    expect(addMonths('2026-12', 1)).toBe('2027-01')
    expect(addMonths('2027-01', -1)).toBe('2026-12')
  })
  it('puts a night shift on both days and a shift ending at midnight on one', () => {
    expect(daysTouched('2026-12-12T22:00:00+03:00', '2026-12-13T02:00:00+03:00')).toEqual(['2026-12-12', '2026-12-13'])
    expect(daysTouched('2026-12-12T18:00:00+03:00', '2026-12-13T00:00:00+03:00')).toEqual(['2026-12-12'])
  })
})

describe('opening hours', () => {
  const sat = { day: 6, open: '09:00', close: '22:00' } // 2026-12-12 is a Saturday
  it('accepts a task inside the hours and refuses one outside or on a closed day', () => {
    expect(withinHours([sat], '2026-12-12T09:00:00+03:00', '2026-12-12T13:00:00+03:00')).toBe(true)
    expect(withinHours([sat], '2026-12-12T08:00:00+03:00', '2026-12-12T13:00:00+03:00')).toBe(false)
    expect(withinHours([sat], '2026-12-12T20:00:00+03:00', '2026-12-12T23:00:00+03:00')).toBe(false)
    expect(withinHours([sat], '2026-12-13T09:00:00+03:00', '2026-12-13T13:00:00+03:00')).toBe(false)
  })
  it('follows hours past midnight and round the clock', () => {
    expect(withinHours([{ day: 6, open: '16:00', close: '01:00' }], '2026-12-13T00:00:00+03:00', '2026-12-13T01:00:00+03:00')).toBe(true)
    const always = [6, 7].map((day) => ({ day, open: '00:00', close: '00:00' }))
    expect(withinHours(always, '2026-12-12T22:00:00+03:00', '2026-12-13T06:00:00+03:00')).toBe(true)
  })
  it('groups neighbouring days with the same hours, Saturday first', () => {
    const week = [6, 7, 1, 2, 3, 4].map((day) => ({ day, open: '09:00', close: '22:00' }))
    expect(groupHours(week)).toEqual([{ from: 6, to: 4, open: '09:00', close: '22:00' }, { from: 5, to: 5, open: null, close: null }])
  })
})
