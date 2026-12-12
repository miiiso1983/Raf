// Calendar days and opening hours in Baghdad time (UTC+3 all year), whatever the computer's own zone is.

const DAY = 86_400_000
const BAGHDAD = 3 * 3_600_000

/** One open day: ISO weekday (1 = Monday … 7 = Sunday). `close` at or before `open` means after midnight; equal means all day. */
export interface OpenDay { day: number; open: string; close: string }

/** The Iraqi week starts on Saturday. */
export const WEEK = [6, 7, 1, 2, 3, 4, 5]

const utc = (day: string) => Date.parse(`${day}T00:00:00Z`)
const iso = (ms: number) => new Date(ms).toISOString().slice(0, 10)

/** Baghdad calendar day (YYYY-MM-DD) of a moment. */
export const baghdadDay = (at: string | number | Date): string => iso(new Date(at).getTime() + BAGHDAD)

export const addDays = (day: string, n: number): string => iso(utc(day) + n * DAY)

export const isoWeekday = (day: string): number => new Date(utc(day)).getUTCDay() || 7

/** Whole weeks, Saturday first, that cover a month given as YYYY-MM. */
export function monthDays(month: string): string[] {
  const first = `${month}-01`
  const start = addDays(first, -WEEK.indexOf(isoWeekday(first)))
  const days: string[] = []
  for (let d = start; days.length % 7 !== 0 || d.slice(0, 7) <= month; d = addDays(d, 1)) days.push(d)
  return days
}

export function addMonths(month: string, n: number): string {
  const [y, m] = month.split('-').map(Number)
  return new Date(Date.UTC(y, m - 1 + n, 1)).toISOString().slice(0, 7)
}

/** Every Baghdad day a period touches; a shift that ends exactly at midnight does not touch the next day. */
export function daysTouched(startsAt: string, endsAt: string): string[] {
  const last = baghdadDay(Math.max(Date.parse(startsAt), Date.parse(endsAt) - 1))
  const days: string[] = []
  for (let d = baghdadDay(startsAt); d <= last; d = addDays(d, 1)) days.push(d)
  return days
}

const minutes = (hm: string) => Number(hm.slice(0, 2)) * 60 + Number(hm.slice(3, 5))

/** Whether a period lies fully inside the opening hours, counting hours that run past midnight. */
export function withinHours(hours: OpenDay[], startsAt: string, endsAt: string): boolean {
  const end = Date.parse(endsAt)
  let covered = Date.parse(startsAt)
  for (let d = addDays(baghdadDay(startsAt), -1); d <= baghdadDay(endsAt); d = addDays(d, 1)) {
    const h = hours.find((x) => x.day === isoWeekday(d))
    if (!h) continue
    const midnight = utc(d) - BAGHDAD
    const from = midnight + minutes(h.open) * 60_000
    const to = midnight + (minutes(h.close) + (h.close <= h.open ? 1440 : 0)) * 60_000
    if (from <= covered && to > covered) covered = to
  }
  return covered >= end
}

/** Neighbouring days with the same hours, Saturday first, for a short summary. Closed days have `open: null`. */
export function groupHours(hours: OpenDay[]): { from: number; to: number; open: string | null; close: string | null }[] {
  const groups: { from: number; to: number; open: string | null; close: string | null }[] = []
  for (const day of WEEK) {
    const h = hours.find((x) => x.day === day)
    const last = groups[groups.length - 1]
    if (last && last.open === (h?.open ?? null) && last.close === (h?.close ?? null)) last.to = day
    else groups.push({ from: day, to: day, open: h?.open ?? null, close: h?.close ?? null })
  }
  return groups
}
