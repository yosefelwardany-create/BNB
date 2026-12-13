import type { CleanerTurnover } from '@/api/cleaner'
import { formatDay } from '@/lib/datetime'
import { addCalendarDays } from '@/lib/format'

// Small words the cleaner portal's screens share.

/** "Good morning" by the hour where the work is. */
export function greeting(now: Date, timeZone: string): string {
  let hour = now.getHours()
  try {
    hour = Number(new Intl.DateTimeFormat('en-GB', { hour: '2-digit', hourCycle: 'h23', timeZone }).format(now))
  } catch {
    // The browser's own hour stands.
  }

  if (hour < 12) return 'Good morning'
  if (hour < 18) return 'Good afternoon'
  return 'Good evening'
}

/** "Today", "Tomorrow", or the day in the person's own date style. */
export function dayHeading(date: string, today: string): string {
  if (date === today) return `Today · ${formatDay(date)}`
  if (date === addCalendarDays(today, 1)) return `Tomorrow · ${formatDay(date)}`
  if (date === addCalendarDays(today, -1)) return `Yesterday · ${formatDay(date)}`
  return formatDay(date)
}

/** Turnovers grouped by their property's own day, in order. */
export function byDay(turnovers: CleanerTurnover[]): [string, CleanerTurnover[]][] {
  const days = new Map<string, CleanerTurnover[]>()
  for (const turnover of turnovers) days.set(turnover.date, [...(days.get(turnover.date) ?? []), turnover])
  return [...days.entries()].sort(([a], [b]) => a.localeCompare(b))
}

const STAGES: Record<string, string> = {
  before: 'Before',
  after: 'After',
  ready: 'Ready',
  damage: 'Damage',
  issue: 'Issue',
  supplies: 'Supplies',
  left_behind: 'Left behind',
}

export function stageLabel(stage: string): string {
  return STAGES[stage] ?? stage
}
