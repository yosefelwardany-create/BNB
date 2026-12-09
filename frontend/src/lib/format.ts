import type { Money, SourceMoney } from '@/api/types'
import { displayPreferences, formatDay, formatMoment } from '@/lib/datetime'

/**
 * Formatting helpers.
 *
 * Money is formatted from the integer minor units the API sends, using the
 * currency it names. Nothing here parses a preformatted string back into a
 * number.
 */

export function formatMoney(money: Money | null | undefined, locale = 'en-GB'): string {
  if (!money) return '—'

  // Currencies differ in how many minor units they have; the API's decimal
  // string already accounts for that, so it is the input to formatting.
  const value = Number(money.formatted)

  if (Number.isNaN(value)) return `${money.formatted} ${money.currency}`

  return new Intl.NumberFormat(locale, {
    style: 'currency',
    currency: money.currency,
  }).format(value)
}

export function formatSourceMoney(money: SourceMoney | null | undefined): string {
  if (!money) return 'Unavailable'
  if (!money.currency || money.amount === null) return `${money.formatted} (currency unavailable)`
  return `${formatMoney({ amount: money.amount, currency: money.currency, formatted: money.formatted })} ${money.currency}`
}

/**
 * A date in the person's chosen style (Settings > Display). Kept here, under
 * its old name, so every screen that already called it follows the choice.
 */
export function formatDate(value: string | null | undefined, _locale = 'en-GB'): string {
  return formatDay(value)
}

export function formatDateRange(from: string, to: string, _locale = 'en-GB'): string {
  if (displayPreferences().date_style !== 'medium') return `${formatDay(from)} – ${formatDay(to)}`

  // A bare day is a day, not an instant: read in UTC so a stay starting on
  // the 1st never shows as the 31st west of Greenwich.
  const zone = (value: string) => (/^\d{4}-\d{2}-\d{2}$/.test(value) ? 'UTC' : undefined)
  const start = /^\d{4}-\d{2}-\d{2}$/.test(from) ? new Date(`${from}T12:00:00Z`) : new Date(from)
  const end = /^\d{4}-\d{2}-\d{2}$/.test(to) ? new Date(`${to}T12:00:00Z`) : new Date(to)

  const sameMonth = start.getUTCMonth() === end.getUTCMonth() && start.getUTCFullYear() === end.getUTCFullYear()

  const startFormat = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: sameMonth ? undefined : 'short',
    timeZone: zone(from),
  }).format(start)

  const endFormat = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    timeZone: zone(to),
  }).format(end)

  return `${startFormat} – ${endFormat}`
}

export function formatNumber(value: number, locale = 'en-GB'): string {
  return new Intl.NumberFormat(locale).format(value)
}

export function formatPercent(value: number, locale = 'en-GB'): string {
  return new Intl.NumberFormat(locale, {
    style: 'percent',
    maximumFractionDigits: 1,
  }).format(value / 100)
}

/** "in 3 days", "2 days ago" — used on arrival and departure lists. */
export function relativeDays(days: number, locale = 'en-GB'): string {
  const formatter = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' })

  return formatter.format(days, 'day')
}

export function toDateInput(date: Date): string {
  return date.toISOString().slice(0, 10)
}

export function dateInTimezone(date: Date, timezone: string): string {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
  }).formatToParts(date)
  return ['year', 'month', 'day'].map((type) => parts.find((part) => part.type === type)?.value).join('-')
}

export function addCalendarDays(date: string, days: number): string {
  const next = new Date(`${date}T12:00:00Z`)
  next.setUTCDate(next.getUTCDate() + days)
  return toDateInput(next)
}

export function addDays(date: Date, days: number): Date {
  const next = new Date(date)
  next.setDate(next.getDate() + days)
  return next
}

/** Initials for the avatar: first letter of the first and last word. */
export function initials(name: string | undefined): string {
  const words = (name ?? '').trim().split(/\s+/).filter(Boolean)
  if (words.length === 0) return '?'
  const first = words[0]?.[0] ?? ''
  const last = words.length > 1 ? (words[words.length - 1]?.[0] ?? '') : ''
  return (first + last).toUpperCase()
}

/** A timestamp with its time, or a dash, in the person's chosen style. */
export function formatDateTime(value: string | null | undefined, _locale = 'en-GB'): string {
  return formatMoment(value)
}
