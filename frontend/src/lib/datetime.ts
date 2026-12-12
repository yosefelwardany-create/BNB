/**
 * Every date and time a person reads, written one way.
 *
 * Each person picks a date style and a clock in Settings > Display. Those
 * choices are kept on their account and applied here, so the inbox, the
 * calendar, the scheduler and the reviews agree. A screen never builds its
 * own Intl formatter for a date: it calls one of these.
 *
 * Times that belong to a place (a guest's message, a check-in, a scheduled
 * send) are written in that property's timezone, and the screen says which
 * zone it is with `zoneLabel`. A bare calendar date ("2026-11-19") is a day,
 * not an instant, and is never shifted by any timezone.
 */

export type DateStyle = 'medium' | 'long' | 'dmy' | 'mdy'
export type Clock = '24h' | '12h'

export interface DisplayPreferences {
  date_style: DateStyle
  clock: Clock
}

/** What everybody saw before there was a choice: "19 Nov 2026, 16:20". */
export const DEFAULT_DISPLAY: DisplayPreferences = { date_style: 'medium', clock: '24h' }

export const DATE_STYLE_OPTIONS: { value: DateStyle; label: string; example: string }[] = [
  { value: 'medium', label: 'Short month', example: '19 Nov 2026' },
  { value: 'long', label: 'Written out', example: 'Tuesday, November 19, 2026' },
  { value: 'dmy', label: 'Day first', example: '19/11/2026' },
  { value: 'mdy', label: 'Month first', example: '11/19/2026' },
]

export const CLOCK_OPTIONS: { value: Clock; label: string; example: string }[] = [
  { value: '24h', label: '24-hour', example: '16:20' },
  { value: '12h', label: '12-hour', example: '4:20 PM' },
]

let current: DisplayPreferences = DEFAULT_DISPLAY

/** Set from the signed-in account; anything unknown falls back to the default. */
export function setDisplayPreferences(preferences: Partial<DisplayPreferences> | null | undefined): void {
  const style = preferences?.date_style
  const clock = preferences?.clock
  current = {
    date_style: DATE_STYLE_OPTIONS.some((option) => option.value === style) ? (style as DateStyle) : DEFAULT_DISPLAY.date_style,
    clock: CLOCK_OPTIONS.some((option) => option.value === clock) ? (clock as Clock) : DEFAULT_DISPLAY.clock,
  }
}

export function displayPreferences(): DisplayPreferences {
  return current
}

export interface FormatOptions {
  /** IANA zone the time belongs to; the browser's own when absent. */
  timeZone?: string | null
  /** For a preview of a choice not yet saved. */
  preferences?: DisplayPreferences
}

type DateInput = string | Date | null | undefined

const DAY_ONLY = /^\d{4}-\d{2}-\d{2}$/

/** The instant and the zone to read it in. A bare day is read in UTC so it never moves. */
function resolve(value: Exclude<DateInput, null | undefined>, timeZone?: string | null): { date: Date; zone: string | undefined } | null {
  if (typeof value === 'string' && DAY_ONLY.test(value)) {
    return { date: new Date(`${value}T12:00:00Z`), zone: 'UTC' }
  }

  const date = value instanceof Date ? value : new Date(value)
  if (Number.isNaN(date.getTime())) return null

  return { date, zone: timeZone ?? undefined }
}

function safeZone(zone: string | undefined): string | undefined {
  if (zone === undefined) return undefined
  try {
    new Intl.DateTimeFormat('en-US', { timeZone: zone })
    return zone
  } catch {
    return undefined
  }
}

function dateText(date: Date, style: DateStyle, timeZone: string | undefined, withYear = true): string {
  switch (style) {
    case 'long':
      return new Intl.DateTimeFormat('en-US', {
        weekday: 'long',
        month: 'long',
        day: 'numeric',
        year: withYear ? 'numeric' : undefined,
        timeZone,
      }).format(date)
    case 'dmy':
    case 'mdy': {
      const parts = new Intl.DateTimeFormat('en-US', {
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        timeZone,
      }).formatToParts(date)
      const part = (type: string) => parts.find((p) => p.type === type)?.value ?? ''
      const dayMonth = style === 'dmy' ? `${part('day')}/${part('month')}` : `${part('month')}/${part('day')}`
      return withYear ? `${dayMonth}/${part('year')}` : dayMonth
    }
    default:
      return new Intl.DateTimeFormat('en-GB', {
        day: 'numeric',
        month: 'short',
        year: withYear ? 'numeric' : undefined,
        timeZone,
      }).format(date)
  }
}

function timeText(date: Date, clock: Clock, timeZone: string | undefined): string {
  if (clock === '12h') {
    return new Intl.DateTimeFormat('en-US', { hour: 'numeric', minute: '2-digit', hour12: true, timeZone }).format(date)
  }

  return new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone }).format(date)
}

/** "19 Nov 2026", "Tuesday, November 19, 2026", "19/11/2026" or "11/19/2026". */
export function formatDay(value: DateInput, options: FormatOptions = {}): string {
  if (!value) return '—'
  const resolved = resolve(value, options.timeZone)
  if (!resolved) return '—'
  const preferences = options.preferences ?? current

  return dateText(resolved.date, preferences.date_style, safeZone(resolved.zone))
}

/**
 * A month as a heading: "December 2026", or "December" with `withYear` off.
 * Takes any day of the month as a bare date ("2026-12-01"), read in UTC so
 * the month never moves.
 */
export function formatMonth(value: DateInput, { withYear = true }: { withYear?: boolean } = {}): string {
  if (!value) return '—'
  const resolved = resolve(value)
  if (!resolved) return '—'

  return new Intl.DateTimeFormat('en-GB', {
    month: 'long',
    year: withYear ? 'numeric' : undefined,
    timeZone: safeZone(resolved.zone),
  }).format(resolved.date)
}

/**
 * The names of the week's days for a calendar's header, starting from
 * `weekStart` (0 is Sunday): "Sun", "Mon", ... or, `long`, "Sunday".
 */
export function weekdayNames(weekStart = 0, width: 'short' | 'long' = 'short'): string[] {
  const format = new Intl.DateTimeFormat('en-GB', { weekday: width, timeZone: 'UTC' })

  // 4 January 1970 was a Sunday.
  return Array.from({ length: 7 }, (_, index) =>
    format.format(new Date(Date.UTC(1970, 0, 4 + ((weekStart + index) % 7), 12))),
  )
}

/**
 * The day without its year, in the person's style: "19 Nov", "Tuesday,
 * November 19", "19/11" or "11/19". For a place's own date beside its time,
 * where the year is noise.
 */
export function formatDayShort(value: DateInput, options: FormatOptions = {}): string {
  if (!value) return '—'
  const resolved = resolve(value, options.timeZone)
  if (!resolved) return '—'
  const preferences = options.preferences ?? current

  return dateText(resolved.date, preferences.date_style, safeZone(resolved.zone), false)
}

/** "16:20" or "4:20 PM". */
export function formatClock(value: DateInput, options: FormatOptions = {}): string {
  if (!value) return '—'
  const resolved = resolve(value, options.timeZone)
  if (!resolved) return '—'
  const preferences = options.preferences ?? current

  return timeText(resolved.date, preferences.clock, safeZone(resolved.zone))
}

/** "Tuesday, November 19, 2026, 4:20 PM" and its siblings. */
export function formatMoment(value: DateInput, options: FormatOptions = {}): string {
  if (!value) return '—'
  if (typeof value === 'string' && DAY_ONLY.test(value)) return formatDay(value, options)
  const resolved = resolve(value, options.timeZone)
  if (!resolved) return '—'
  const preferences = options.preferences ?? current
  const zone = safeZone(resolved.zone)

  return `${dateText(resolved.date, preferences.date_style, zone)}, ${timeText(resolved.date, preferences.clock, zone)}`
}

/**
 * For a busy list: the time alone for today, the date without its year for
 * this year, the whole date otherwise. Still in the person's style.
 */
export function formatCompact(value: DateInput, options: FormatOptions & { now?: Date } = {}): string {
  if (!value) return '—'
  const resolved = resolve(value, options.timeZone)
  if (!resolved) return '—'
  const preferences = options.preferences ?? current
  const zone = safeZone(resolved.zone)
  const now = options.now ?? new Date()
  const day = (date: Date) => dateText(date, 'dmy', zone)

  if (day(resolved.date) === day(now)) return timeText(resolved.date, preferences.clock, zone)

  const sameYear = dateText(resolved.date, 'dmy', zone).slice(-4) === dateText(now, 'dmy', zone).slice(-4)
  if (sameYear && preferences.date_style === 'long') {
    return new Intl.DateTimeFormat('en-US', { weekday: 'short', month: 'short', day: 'numeric', timeZone: zone }).format(resolved.date)
  }

  return dateText(resolved.date, preferences.date_style, zone, !sameYear)
}

/** The short name of a zone at a moment: "EST", "GMT+1". */
export function zoneAbbreviation(timeZone: string | null | undefined, at: Date = new Date()): string {
  const zone = safeZone(timeZone ?? undefined)
  const part = new Intl.DateTimeFormat('en-US', { timeZone: zone, timeZoneName: 'short' })
    .formatToParts(at)
    .find((p) => p.type === 'timeZoneName')

  return part?.value ?? (zone ?? 'local')
}

/**
 * Which clock a time is read on, for the line under a time: "Toronto time
 * (EST)", or "your time (GMT+1)" when no zone is named.
 */
export function zoneLabel(timeZone: string | null | undefined, at: Date = new Date()): string {
  const zone = safeZone(timeZone ?? undefined)
  if (!zone) return `your time (${zoneAbbreviation(undefined, at)})`
  const city = zone.split('/').pop()?.replace(/_/g, ' ') ?? zone

  return `${city} time (${zoneAbbreviation(zone, at)})`
}

/**
 * How long until something happens: "in 1 day 4 h", "in 3 h 5 min",
 * "in 2 min", "now". Something already past says how long ago.
 */
export function formatCountdown(target: DateInput, now: Date = new Date()): string {
  if (!target) return ''
  const resolved = resolve(target)
  if (!resolved) return ''
  const diff = resolved.date.getTime() - now.getTime()
  const minutes = Math.round(Math.abs(diff) / 60000)

  if (minutes < 1) return 'now'

  const days = Math.floor(minutes / 1440)
  const hours = Math.floor((minutes % 1440) / 60)
  const mins = minutes % 60
  const pieces: string[] = []

  if (days > 0) pieces.push(`${days} ${days === 1 ? 'day' : 'days'}`)
  if (hours > 0) pieces.push(`${hours} h`)
  if (days === 0 && mins > 0) pieces.push(`${mins} min`)

  return diff >= 0 ? `in ${pieces.join(' ')}` : `${pieces.join(' ')} ago`
}

/**
 * The wall-clock date and time in a zone, as a datetime-local input wants it
 * ("2026-11-19T16:20"), and back again. Pickers show the property's clock,
 * not the browser's.
 */
export function toZonedInput(value: Date, timeZone: string | null | undefined): string {
  const zone = safeZone(timeZone ?? undefined)
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: zone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(value)
  const part = (type: string) => parts.find((p) => p.type === type)?.value ?? '00'

  return `${part('year')}-${part('month')}-${part('day')}T${part('hour')}:${part('minute')}`
}

/** The instant a wall-clock time in a zone names. */
export function fromZonedInput(local: string, timeZone: string | null | undefined): Date {
  const zone = safeZone(timeZone ?? undefined)
  const asUtc = new Date(`${local}:00Z`)
  if (!zone) return new Date(local)

  // Two passes settle the offset even across a daylight-saving change.
  let guess = asUtc
  for (let i = 0; i < 2; i++) {
    const shown = toZonedInput(guess, zone)
    const drift = new Date(`${shown}:00Z`).getTime() - asUtc.getTime()
    guess = new Date(guess.getTime() - drift)
  }

  return guess
}

/** "3h", "2d": how long somebody has been waiting. */
export function formatWaiting(minutes: number | null): string {
  if (minutes === null) return ''
  if (minutes < 60) return `${Math.max(0, Math.round(minutes))}m`
  if (minutes < 60 * 24) return `${Math.round(minutes / 60)}h`
  return `${Math.round(minutes / (60 * 24))}d`
}
