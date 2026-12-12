import { addCalendarDays } from '@/lib/format'

/**
 * How far the calendar reaches, and the month arithmetic both of its views
 * share.
 *
 * Twelve months back and twelve months ahead of today, today being the
 * organization's (the server measures from the same day, with a day's slack
 * for clocks either side of midnight, and refuses anything further with a
 * 422). Every date here is a bare calendar day ("2026-12-12"): a night, not an
 * instant, so nothing is ever shifted by a timezone.
 */

export const REACH_MONTHS = 12

/**
 * The day a week starts on, 0 being Sunday. Habitat has no setting for it
 * (Settings > Display covers date style and clock only), so the month view
 * starts on Sunday, as the reference does.
 */
export const WEEK_STARTS_ON = 0

export interface Reach {
  today: string
  /** The first night the calendar shows. */
  earliest: string
  /** The last night the calendar shows. */
  latest: string
}

function parts(date: string): [number, number, number] {
  const [year, month, day] = date.split('-').map(Number)

  return [year ?? 1970, month ?? 1, day ?? 1]
}

function pad(value: number): string {
  return String(value).padStart(2, '0')
}

export function daysInMonth(year: number, month: number): number {
  return new Date(Date.UTC(year, month, 0)).getUTCDate()
}

/**
 * A date some months away, kept inside the month it lands in: 31 March less
 * one month is 28 (or 29) February, never 3 March. The server counts the same
 * way.
 */
export function addMonths(date: string, months: number): string {
  const [year, month, day] = parts(date)
  const index = year * 12 + (month - 1) + months
  const targetYear = Math.floor(index / 12)
  const targetMonth = (index % 12) + 1

  return `${targetYear}-${pad(targetMonth)}-${pad(Math.min(day, daysInMonth(targetYear, targetMonth)))}`
}

export function calendarReach(today: string): Reach {
  return { today, earliest: addMonths(today, -REACH_MONTHS), latest: addMonths(today, REACH_MONTHS) }
}

export function clampDate(date: string, reach: Reach): string {
  if (date < reach.earliest) return reach.earliest
  if (date > reach.latest) return reach.latest

  return date
}

export function inReach(date: string, reach: Reach): boolean {
  return date >= reach.earliest && date <= reach.latest
}

/** The first of the date's month: "2026-12-01". */
export function monthOf(date: string): string {
  return `${date.slice(0, 7)}-01`
}

/** Every month the calendar reaches into, first to last. */
export function monthsInReach(reach: Reach): string[] {
  const months: string[] = []
  const last = monthOf(reach.latest)

  for (let month = monthOf(reach.earliest); month <= last; month = addMonths(month, 1)) {
    months.push(month)
  }

  return months
}

/**
 * The nights of a month the calendar may ask the server for, as the request
 * takes them: `from` the first, `to` the day after the last. The months at
 * either end of the reach are cut at its edge.
 */
export function monthWindow(month: string, reach: Reach): { from: string; to: string } {
  const next = addMonths(month, 1)
  const from = month < reach.earliest ? reach.earliest : month
  const to = next > addCalendarDays(reach.latest, 1) ? addCalendarDays(reach.latest, 1) : next

  return { from, to }
}

/**
 * A month as week rows, each seven days long starting on `weekStart`, with
 * null for the days that belong to the month before or after.
 */
export function monthWeeks(month: string, weekStart = WEEK_STARTS_ON): (string | null)[][] {
  const [year, monthNumber] = parts(month)
  const first = new Date(Date.UTC(year, monthNumber - 1, 1, 12)).getUTCDay()
  const lead = (first - weekStart + 7) % 7
  const total = daysInMonth(year, monthNumber)
  const cells: (string | null)[] = Array.from({ length: lead }, () => null)

  for (let day = 1; day <= total; day++) cells.push(`${year}-${pad(monthNumber)}-${pad(day)}`)
  while (cells.length % 7 !== 0) cells.push(null)

  const weeks: (string | null)[][] = []
  for (let index = 0; index < cells.length; index += 7) weeks.push(cells.slice(index, index + 7))

  return weeks
}

/** Nights between two days: 3 from the 1st to the 4th. */
export function nightsBetween(from: string, to: string): number {
  return Math.round((Date.parse(`${to}T12:00:00Z`) - Date.parse(`${from}T12:00:00Z`)) / 86_400_000)
}
