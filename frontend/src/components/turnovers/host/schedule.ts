import type { ScheduleRow } from '@/api/turnoverSchedule'
import { addCalendarDays } from '@/lib/format'

/**
 * The calendar arithmetic behind the host's schedule. Every date here is a
 * bare calendar day ("2026-12-14"): each turnover already sits on its
 * property's own day, so nothing is converted between zones.
 */

export type ScheduleView = 'month' | 'week' | 'agenda'

export const VIEWS: { value: ScheduleView; label: string }[] = [
  { value: 'month', label: 'Month' },
  { value: 'week', label: 'Week' },
  { value: 'agenda', label: 'Agenda' },
]

/** The longest range the server answers. */
export const MAX_DAYS = 62

const DAY = /^\d{4}-\d{2}-\d{2}$/

export function isDay(value: string | null | undefined): value is string {
  return typeof value === 'string' && DAY.test(value) && !Number.isNaN(new Date(`${value}T12:00:00Z`).getTime())
}

/** 0 is Monday. */
function weekdayIndex(day: string): number {
  return (new Date(`${day}T12:00:00Z`).getUTCDay() + 6) % 7
}

export function startOfWeek(day: string): string {
  return addCalendarDays(day, -weekdayIndex(day))
}

export function startOfMonth(day: string): string {
  return `${day.slice(0, 7)}-01`
}

export function endOfMonth(day: string): string {
  const [year, month] = day.split('-').map(Number) as [number, number]
  const last = new Date(Date.UTC(year, month, 0, 12))

  return last.toISOString().slice(0, 10)
}

export function addMonths(day: string, months: number): string {
  const [year, month] = day.split('-').map(Number) as [number, number]
  const first = new Date(Date.UTC(year, month - 1 + months, 1, 12))

  return first.toISOString().slice(0, 10)
}

export function daysBetween(from: string, to: string): number {
  return Math.round((new Date(`${to}T12:00:00Z`).getTime() - new Date(`${from}T12:00:00Z`).getTime()) / 86_400_000)
}

/** Every day from `from` to `to`, both included. */
export function eachDay(from: string, to: string): string[] {
  const days: string[] = []
  for (let day = from; day <= to && days.length <= MAX_DAYS * 2; day = addCalendarDays(day, 1)) days.push(day)

  return days
}

/** The days the month grid draws: whole weeks, Monday first, around the month. */
export function monthGrid(anchor: string): { from: string; to: string } {
  const from = startOfWeek(startOfMonth(anchor))
  const last = endOfMonth(anchor)
  const to = addCalendarDays(startOfWeek(last), 6)

  return { from, to }
}

/**
 * The range a view asks for. Agenda keeps its own from/to (the host picks
 * it); month and week follow the anchor day.
 */
export function rangeFor(view: ScheduleView, anchor: string, agenda: { from: string; to: string }): { from: string; to: string } {
  if (view === 'month') return monthGrid(anchor)
  if (view === 'week') {
    const from = startOfWeek(anchor)
    return { from, to: addCalendarDays(from, 6) }
  }

  return agenda
}

/** "4 h 30 min", "45 min", "2 days 3 h". */
export function formatWindow(minutes: number | null): string {
  if (minutes === null) return 'No next arrival'
  if (minutes < 0) return 'Overlaps'
  const days = Math.floor(minutes / 1440)
  const hours = Math.floor((minutes % 1440) / 60)
  const mins = minutes % 60
  const parts: string[] = []
  if (days > 0) parts.push(`${days} ${days === 1 ? 'day' : 'days'}`)
  if (hours > 0) parts.push(`${hours} h`)
  if (days === 0 && (mins > 0 || hours === 0)) parts.push(`${mins} min`)

  return parts.join(' ')
}

/** Where the chosen view is remembered, per person, on this device. */
export function viewKey(userId: string | undefined): string {
  return `habitat.turnovers.view.${userId ?? 'anyone'}`
}

export function readView(userId: string | undefined): ScheduleView | null {
  try {
    const stored = window.localStorage.getItem(viewKey(userId))
    return stored === 'month' || stored === 'week' || stored === 'agenda' ? stored : null
  } catch {
    return null
  }
}

export function storeView(userId: string | undefined, view: ScheduleView): void {
  try {
    window.localStorage.setItem(viewKey(userId), view)
  } catch {
    // A private window or blocked storage: the choice lasts this visit only.
  }
}

/** Where it is: the property, and the unit when there is one. */
export function placeOf(row: ScheduleRow): string {
  return row.unit === null ? row.property.name : `${row.property.name} · ${row.unit.name}`
}

/** One line a screen reader reads for a turnover button. */
export function describe(row: ScheduleRow): string {
  const who = row.assignee?.name ?? row.team?.name ?? row.vendor?.name ?? 'nobody assigned'
  const bits = [placeOf(row), row.state_label, who]
  if (row.same_day) bits.push('same-day')
  if (row.tight) bits.push('tight')

  return bits.join(', ')
}
