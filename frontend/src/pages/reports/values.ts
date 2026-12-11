import type { Money, ReportColumn } from '@/api/types'
import { formatDate, formatMoney, formatNumber, formatPercent } from '@/lib/format'

/**
 * Reading and formatting report values.
 *
 * Every figure on the Reports screen arrives from the server already computed:
 * money as integer minor units with its currency, rates as percentages. What
 * happens here is formatting and subtraction for the comparison deltas —
 * never a second calculation of a figure the report already gave.
 */

export function isNumeric(column: ReportColumn): boolean {
  return ['integer', 'money', 'percentage'].includes(column.type)
}

export function isMoney(value: unknown): value is Money {
  return (
    typeof value === 'object' &&
    value !== null &&
    'amount' in value &&
    'currency' in value &&
    'formatted' in value
  )
}

/** A value as a plain number for drawing and subtracting, or null when it is not one. */
export function numberOf(value: unknown): number | null {
  if (typeof value === 'number' && Number.isFinite(value)) return value
  if (isMoney(value)) return value.amount

  return null
}

/** How many minor units a currency has, read off a value the server formatted. */
function decimalsOf(money: Money): number {
  return (money.formatted.split('.')[1] ?? '').length
}

/**
 * Money for a number of minor units, in the currency of another amount.
 *
 * For a difference between two amounts, or a step the report did not name:
 * the server's own amounts set the currency and its number of decimals.
 */
export function moneyLike(amount: number, like: Money): Money {
  const decimals = decimalsOf(like)

  return {
    amount,
    currency: like.currency,
    formatted: (amount / 10 ** decimals).toFixed(decimals),
  }
}

/**
 * One cell, formatted the way its column says it should be.
 *
 * A value the column type does not fit is printed as it arrived rather than
 * coerced: showing a raw string is honest, and showing "NaN" or "£0.00" for a
 * value that was never a number is not.
 */
export function renderCell(value: unknown, column: ReportColumn): string {
  if (value === null || value === undefined || value === '') return '—'

  switch (column.type) {
    case 'money':
      return isMoney(value) ? formatMoney(value) : asText(value)

    case 'percentage':
      return typeof value === 'number' ? formatPercent(value) : asText(value)

    case 'integer':
      return typeof value === 'number' ? formatNumber(value) : asText(value)

    case 'date':
      return typeof value === 'string' ? formatDate(value) : asText(value)

    case 'boolean':
      return typeof value === 'boolean' ? (value ? 'Yes' : 'No') : asText(value)

    default:
      return asText(value)
  }
}

/**
 * The fallback, for a value whose column type did not fit it.
 *
 * Objects are serialised rather than coerced. `String({})` is
 * "[object Object]", which tells a reader nothing and hides that the report
 * returned a structure where a scalar was declared — a difference somebody
 * needs to see in order to fix the report definition.
 */
export function asText(value: unknown): string {
  if (typeof value === 'string') return value

  if (typeof value === 'number' || typeof value === 'boolean' || typeof value === 'bigint') {
    return value.toString()
  }

  return JSON.stringify(value) ?? ''
}

/** A short figure for an axis: "€12K", "64%", "1,200". */
export function formatAxis(value: number, type: string, like: Money | null): string {
  if (type === 'percentage') return `${Math.round(value)}%`

  if (type === 'money' && like !== null) {
    const major = value / 10 ** decimalsOf(like)

    return new Intl.NumberFormat('en-GB', {
      style: 'currency',
      currency: like.currency,
      notation: Math.abs(major) >= 10_000 ? 'compact' : 'standard',
      maximumFractionDigits: Math.abs(major) >= 100 ? 0 : 2,
    }).format(major)
  }

  return new Intl.NumberFormat('en-GB', {
    notation: Math.abs(value) >= 10_000 ? 'compact' : 'standard',
    maximumFractionDigits: 1,
  }).format(value)
}

export type Tone = 'good' | 'bad' | 'neutral'

export interface Delta {
  /** The change, formatted and signed: "+€340.00", "−3", "+2.5 pts". */
  absolute: string
  /** The change as a share of the comparison figure, or a word when there is none to divide by. */
  relative: string
  direction: 'up' | 'down' | 'flat'
  tone: Tone
  /** The whole thing in words, for a screen reader. */
  label: string
}

const MINUS = '−'

function signed(text: string, change: number): string {
  if (change > 0) return `+${text}`
  if (change < 0) return `${MINUS}${text.replace(/^-/, '')}`

  return text
}

/**
 * The difference between this period's figure and the comparison's.
 *
 * Absolute and relative, because each misleads alone: +200% on a property
 * that went from one night to three is less news than +4% across the
 * portfolio. A rate's absolute change is in percentage points, which is what
 * "occupancy is up four points" means. Coloured by whether the change is
 * good for that column — more processor fees is not — and never by colour
 * alone: the arrow and the sign say it too.
 */
export function deltaOf(
  current: unknown,
  previous: unknown,
  column: ReportColumn,
  better: 'up' | 'down' | undefined,
): Delta | null {
  const now = numberOf(current)
  const then = numberOf(previous)

  if (now === null || then === null) return null

  const change = now - then
  const direction = change > 0 ? 'up' : change < 0 ? 'down' : 'flat'

  let absolute: string
  if (column.type === 'money' && isMoney(current)) {
    absolute = signed(formatMoney(moneyLike(Math.abs(change), current)), change)
  } else if (column.type === 'percentage') {
    absolute = signed(`${formatNumber(Math.round(Math.abs(change) * 10) / 10)} pts`, change)
  } else {
    absolute = signed(formatNumber(Math.abs(change)), change)
  }

  let relative: string
  if (change === 0) {
    relative = 'no change'
  } else if (then === 0) {
    relative = 'new'
  } else {
    const share = (change / Math.abs(then)) * 100
    relative = signed(`${formatNumber(Math.round(Math.abs(share) * 10) / 10)}%`, change)
  }

  const tone: Tone =
    direction === 'flat' || better === undefined
      ? 'neutral'
      : (direction === 'up') === (better === 'up')
        ? 'good'
        : 'bad'

  const unsigned = (text: string) => text.replace(MINUS, '').replace('+', '')
  const verdict = tone === 'good' ? ', an improvement' : tone === 'bad' ? ', a deterioration' : ''
  const share = relative === 'new' ? '' : ` (${unsigned(relative)})`

  return {
    absolute,
    relative,
    direction,
    tone,
    label:
      direction === 'flat'
        ? 'unchanged on the comparison period'
        : `${direction} ${unsigned(absolute)}${share} on the comparison period${verdict}`,
  }
}

/** The text that identifies a row across two periods, from the fields the report names. */
export function rowIdentity(row: Record<string, unknown>, key: string[]): string {
  return JSON.stringify(key.map((field) => row[field] ?? null))
}

/**
 * The comparison period's rows, by identity, for matching to this period's.
 * Empty when the report's rows are dated or single stays: then only totals
 * compare.
 */
export function matchRows(
  rows: Record<string, unknown>[] | null | undefined,
  key: string[] | undefined,
): Map<string, Record<string, unknown>> {
  const matched = new Map<string, Record<string, unknown>>()

  if (!rows || !key || key.length === 0) return matched

  for (const row of rows) matched.set(rowIdentity(row, key), row)

  return matched
}

/** "3 Dec", "3–9 Dec", "Dec 2026": a bucket's name, by its size. */
export function bucketLabel(start: string, end: string, bucket: 'day' | 'week' | 'month', short = false): string {
  const day = (value: string, options: Intl.DateTimeFormatOptions) =>
    new Intl.DateTimeFormat('en-GB', { ...options, timeZone: 'UTC' }).format(new Date(`${value}T12:00:00Z`))

  if (bucket === 'month') return day(start, short ? { month: 'short' } : { month: 'long', year: 'numeric' })
  if (bucket === 'day' || short || start === end) return day(start, { day: 'numeric', month: 'short' })

  return `${day(start, { day: 'numeric', month: 'short' })} – ${day(end, { day: 'numeric', month: 'short' })}`
}

/**
 * A round top for the axis and four or five clean steps up to it. Counts
 * (`whole`) step by whole numbers: half an arrival is not a tick.
 */
export function niceScale(peak: number, whole = false): [number, number[]] {
  if (peak <= 0) return [1, [0]]

  const rough = peak / 4
  const magnitude = 10 ** Math.floor(Math.log10(rough))
  const nice = ([1, 2, 2.5, 5, 10].find((factor) => factor * magnitude >= rough) ?? 10) * magnitude
  const step = whole ? Math.max(1, Math.ceil(nice)) : nice
  const top = Math.ceil(peak / step) * step

  const ticks: number[] = []
  for (let tick = 0; tick <= top + step / 2; tick += step) ticks.push(Math.round(tick * 1000) / 1000)

  return [top, ticks]
}
