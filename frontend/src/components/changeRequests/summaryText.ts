import type { ChangeFigures, ChangeStay, ChangeSummary } from '@/api/changeRequests'
import type { Money } from '@/api/types'
import { formatClock, formatDay } from '@/lib/datetime'
import { formatMoney } from '@/lib/format'

/**
 * A change request's summary in words. The numbers are the server's
 * ({@link ChangeSummary}); this only puts them into sentences, with money by
 * `formatMoney` in the booking's own currency and days and times in the
 * person's display style.
 */

/** "+2 nights", "−1 guest". */
export function signedCount(value: number, unit: string): string {
  const absolute = Math.abs(value)

  return `${value > 0 ? '+' : '−'}${absolute} ${absolute === 1 ? unit : `${unit}s`}`
}

/** A property-clock time ("13:00") in the person's clock style; the zone is said next to it. */
export function clockText(time: string | null | undefined): string | null {
  if (time == null || !/^\d{2}:\d{2}/.test(time)) return null

  return formatClock(`2000-01-01T${time.slice(0, 5)}:00Z`, { timeZone: 'UTC' })
}

/** "7 Mar 2027, 11:00", as far as known. */
export function dayAndTime(day: string | null, time: string | null): string {
  const parts = [day !== null ? formatDay(day) : null, clockText(time)].filter((part): part is string => part !== null)

  return parts.length === 0 ? '—' : parts.join(', ')
}

function absolute(money: Money): Money {
  return { ...money, amount: Math.abs(money.amount), formatted: money.formatted.replace(/^-/, '') }
}

/** "adds €300.00", "takes off €80.00", "no change in price", or null when not known. */
export function deltaText(figures: ChangeFigures): string | null {
  if (figures.delta === null || figures.direction === null) return null
  if (figures.direction === 'none') return 'no change in price'

  return `${figures.direction === 'adds' ? 'adds' : 'takes off'} ${formatMoney(absolute(figures.delta))}`
}

function timeMoved(current: ChangeStay, requested: ChangeStay, side: 'check_in' | 'check_out'): string | null {
  const key = side === 'check_in' ? 'check_in_time' : 'check_out_time'
  const sameDay = current[side] === requested[side]
  if (!sameDay || requested[key] === null || requested[key] === current[key]) return null

  return `${side === 'check_in' ? 'arrives' : 'leaves'} ${clockText(requested[key])}`
}

/**
 * The one line a folded card shows:
 * "Extension · +2 nights · adds €240.00 · new payout €1,180.00".
 */
export function summaryLine(summary: ChangeSummary): string {
  const parts: string[] = [summary.kind_label]

  if (summary.nights_change !== null && summary.nights_change !== 0) parts.push(signedCount(summary.nights_change, 'night'))
  const arrives = timeMoved(summary.current, summary.requested, 'check_in')
  const leaves = timeMoved(summary.current, summary.requested, 'check_out')
  if (arrives !== null) parts.push(arrives)
  if (leaves !== null) parts.push(leaves)
  if (summary.guests_change !== null && summary.guests_change !== 0) parts.push(signedCount(summary.guests_change, 'guest'))

  const delta = deltaText(summary.total)
  if (delta !== null && summary.total.direction !== 'none') {
    parts.push(summary.total.source === 'estimated' ? `${delta} (estimate)` : delta)
  }

  if (summary.payout.requested !== null) {
    parts.push(`new payout ${formatMoney(summary.payout.requested)}`)
  } else if (summary.total.requested !== null && summary.total.direction !== 'none') {
    parts.push(`new total ${formatMoney(summary.total.requested)}`)
  }

  return parts.join(' · ')
}

/** "6 Mar – 7 Mar 2027 · 6 nights · 3 guests", for a confirmation. */
export function requestedStayText(summary: ChangeSummary): string {
  const stay = summary.requested

  return [
    `${dayAndTime(stay.check_in, stay.check_in_time)} – ${dayAndTime(stay.check_out, stay.check_out_time)}`,
    stay.nights !== null ? (stay.nights === 1 ? '1 night' : `${stay.nights} nights`) : null,
    stay.guests !== null ? (stay.guests === 1 ? '1 guest' : `${stay.guests} guests`) : null,
    summary.total.requested !== null ? formatMoney(summary.total.requested) : null,
  ]
    .filter((part): part is string => part !== null)
    .join(' · ')
}

/** "2 h", "1 h 30 min", "45 min". */
export function minutesText(minutes: number): string {
  const hours = Math.floor(Math.abs(minutes) / 60)
  const rest = Math.abs(minutes) % 60
  const text = hours === 0 ? `${rest} min` : rest === 0 ? `${hours} h` : `${hours} h ${rest} min`

  return minutes < 0 ? `−${text}` : text
}
