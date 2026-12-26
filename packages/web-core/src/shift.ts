// Task times are wall-clock Baghdad time; Iraq has no daylight saving, so it is always +03:00.
const OFFSET_MS = 3 * 3_600_000
const DAY_MS = 86_400_000

/** "2027-01-04" and "09:00" as a clock in Baghdad shows them. */
export function baghdadClock(at: string | number): { date: string; time: string } {
  const s = new Date(new Date(at).getTime() + OFFSET_MS).toISOString()
  return { date: s.slice(0, 10), time: s.slice(11, 16) }
}

export const plusDays = (date: string, n: number) => new Date(Date.parse(`${date}T00:00:00Z`) + n * DAY_MS).toISOString().slice(0, 10)

/** Start and end of a shift. An end at or before the start is on the next day (night shift), as in recurring schedules. */
export function shiftTimes(date: string, start: string, end: string): { starts_at: string; ends_at: string } {
  return { starts_at: `${date}T${start}:00+03:00`, ends_at: `${end <= start ? plusDays(date, 1) : date}T${end}:00+03:00` }
}

/** Day for a repeated task: the day after it, but never before tomorrow. */
export function repeatDate(lastStart: string, now: number = Date.now()): string {
  const tomorrow = plusDays(baghdadClock(now).date, 1)
  const next = plusDays(baghdadClock(lastStart).date, 1)
  return next > tomorrow ? next : tomorrow
}
