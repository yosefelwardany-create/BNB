import { MONEY_SETTINGS, type AssistantMessage, type BatchChange, type SuggestionChange, type SuggestionEffect, type SuggestionRun } from '@/api/pricingAssistant'
import { formatDay, formatDayShort } from '@/lib/datetime'
import { nightLabel } from '@/pages/pricing/format'

/**
 * How the pricing bot's figures read on screen.
 *
 * Its money arrives as plain numbers in the property's major units with the
 * currency beside them, so it is formatted here rather than through the
 * minor-unit `Money` helpers the rest of the page uses.
 */

/** An amount with its currency symbol (120 euros as the euro sign then "120"), cents only when there are any, and a "+" in front when signed. Never throws on an odd currency code. */
export function formatAmount(value: number, currency: string, { signed = false }: { signed?: boolean } = {}): string {
  const sign = signed && value > 0 ? '+' : ''

  try {
    return (
      sign +
      new Intl.NumberFormat('en-GB', {
        style: 'currency',
        currency,
        minimumFractionDigits: Number.isInteger(value) ? 0 : 2,
        maximumFractionDigits: 2,
      }).format(value)
    )
  } catch {
    return `${sign}${value.toFixed(2)} ${currency}`
  }
}

/** A number with at most one decimal: 12, 12.5. */
function short(value: number): string {
  const rounded = Math.round(value * 10) / 10

  return Number.isInteger(rounded) ? String(rounded) : rounded.toFixed(1)
}

/** "+12%" from 12. */
export function formatPercentChange(value: number): string {
  return `${value > 0 ? '+' : ''}${short(value)}%`
}

/** "+4 pts" from 4 percentage points. */
export function formatPoints(value: number): string {
  const text = `${value > 0 ? '+' : ''}${short(value)}`

  return Math.abs(value) === 1 ? `${text} pt` : `${text} pts`
}

/** "64%" from a share between 0 and 1. */
export function formatShare(value: number): string {
  return `${Math.round(value * 100)}%`
}

/** "+18%" from 0.18. */
export function formatSignedShare(value: number): string {
  return formatPercentChange(value * 100)
}

export function formatNights(value: number): string {
  return value === 1 ? '1 night' : `${short(value)} nights`
}

export function formatDays(value: number): string {
  return value === 1 ? '1 day' : `${short(value)} days`
}

const KIND_LABELS: Record<string, string> = {
  night_price: 'Nightly prices',
  weekend_adjustment: 'Weekends',
  last_minute_discount: 'Last minute',
  far_out_premium: 'Far ahead',
  min_stay: 'Minimum stay',
  gap_night: 'Gap nights',
  setting: 'Setting',
}

/** The kind's name, or a readable one made from a kind this screen does not know yet. */
export function kindLabel(kind: string): string {
  const known = KIND_LABELS[kind]
  if (known !== undefined) return known

  const words = kind.replace(/_/g, ' ').trim()

  return words === '' ? 'Suggestion' : words.charAt(0).toUpperCase() + words.slice(1)
}

export const CONFIDENCE_LABELS: Record<SuggestionEffect['confidence'], string> = {
  high: 'High confidence',
  medium: 'Medium confidence',
  low: 'Low confidence',
}

export const CONFIDENCE_COLOURS: Record<SuggestionEffect['confidence'], string> = {
  high: 'emerald',
  medium: 'sky',
  low: 'slate',
}

/** Whether an estimate says anything at all. */
export function hasEstimate(effect: SuggestionEffect | null): effect is SuggestionEffect {
  return (
    effect !== null &&
    (effect.price_change_pct !== null || effect.occupancy_change_pts !== null || effect.revenue_change !== null)
  )
}

/** "Fri 9 Jan 2027", or "Fri 9 Jan 2027 to Sat 10 Jan 2027" for a span. */
export function datesLabel(dates: { from: string; to: string } | null): string | null {
  if (dates === null) return null
  if (dates.from === dates.to) return nightLabel(dates.from)
  // The year once when both ends share it: "8 Jan to 9 Jan 2027".
  const from = dates.from.slice(0, 4) === dates.to.slice(0, 4) ? formatDayShort(dates.from) : formatDay(dates.from)

  return `${from} to ${formatDay(dates.to)}`
}

/** A setting's value as a person would say it. */
export function settingValue(value: unknown): string {
  if (value === null || value === undefined || value === '') return 'Not set'
  if (value === true) return 'On'
  if (value === false) return 'Off'
  if (typeof value === 'number') return short(value)
  if (typeof value === 'string') return value
  if (Array.isArray(value)) return value.length === 0 ? 'None' : value.map(settingValue).join(', ')

  const text = JSON.stringify(value)

  return text.length > 60 ? `${text.slice(0, 57)}...` : text
}

/** One change as "what" and "from" and "to", ready to lay out. */
export function describeChange(change: SuggestionChange, currency: string): { what: string; from: string; to: string } {
  switch (change.type) {
    case 'nightly_price':
      return {
        what: nightLabel(change.date),
        from: change.from === null ? 'No price set' : formatAmount(change.from, currency),
        to: formatAmount(change.to, currency),
      }
    case 'min_stay':
      return {
        what: `${nightLabel(change.date)}, minimum stay`,
        from: change.from === null ? 'None' : formatNights(change.from),
        to: formatNights(change.to),
      }
    case 'setting': {
      // The minimum nightly price is an amount, in the property's currency.
      const money = MONEY_SETTINGS.includes(change.key)
      const value = (side: unknown) => (money && typeof side === 'number' ? formatAmount(side, currency) : settingValue(side))

      return { what: change.label, from: value(change.from), to: value(change.to) }
    }
  }
}

/** One change of an accepted batch, with the property it was on. */
export function describeBatchChange(change: BatchChange): { what: string; from: string; to: string } {
  const currency = change.currency ?? ''
  const amount = (side: unknown, none: string) => (typeof side === 'number' ? formatAmount(side, currency) : side === null ? none : settingValue(side))
  const nights = (side: unknown) => (typeof side === 'number' ? formatNights(side) : side === null ? 'None' : settingValue(side))
  const night = change.date === null ? null : nightLabel(change.date)

  switch (change.type) {
    case 'nightly_price':
      return { what: [change.property_name, night].filter(Boolean).join(', '), from: amount(change.from, 'No price set'), to: amount(change.to, 'No price set') }
    case 'min_stay':
      return { what: [change.property_name, night, 'minimum stay'].filter(Boolean).join(', '), from: nights(change.from), to: nights(change.to) }
    default: {
      const setting = describeChange(
        { type: 'setting', key: change.key ?? '', label: change.label ?? change.key ?? 'Setting', from: change.from, to: change.to },
        currency,
      )

      return { ...setting, what: [change.property_name, setting.what].filter(Boolean).join(', ') }
    }
  }
}

/** A key for a change, unique within its suggestion. */
export function changeKey(change: SuggestionChange, index: number): string {
  return change.type === 'setting' ? `setting:${change.key}:${index}` : `${change.type}:${change.date}:${index}`
}

/**
 * The bot's plain text as blocks: paragraphs (their single line breaks kept)
 * and lists from lines that start with "- ", "* " or a number.
 */
export type TextBlock = { type: 'p'; lines: string[] } | { type: 'ul' | 'ol'; items: string[] }

const BULLET = /^\s*(?:[-*\u2022])\s+(.*)$/
const NUMBERED = /^\s*\d{1,3}[.)]\s+(.*)$/

export function textBlocks(content: string): TextBlock[] {
  const blocks: TextBlock[] = []
  // A blank line ends the block before it.
  let open = false

  for (const raw of content.replace(/\r\n?/g, '\n').split('\n')) {
    const line = raw.trim()

    if (line === '') {
      open = false
      continue
    }

    const last = open ? blocks[blocks.length - 1] : undefined
    const bullet = BULLET.exec(line)
    const numbered = bullet === null ? NUMBERED.exec(line) : null
    open = true

    if (bullet !== null || numbered !== null) {
      const type = bullet !== null ? 'ul' : 'ol'
      const item = (bullet ?? numbered)?.[1]?.trim() ?? ''

      if (last !== undefined && last.type !== 'p' && last.type === type) last.items.push(item)
      else blocks.push({ type, items: [item] })
      continue
    }

    if (last !== undefined && last.type === 'p') last.lines.push(line)
    else blocks.push({ type: 'p', lines: [line] })
  }

  return blocks
}

/** The suggestions a reply carries, as a run the list can show and Accept can apply. */
export function runOfMessage(message: AssistantMessage): SuggestionRun | null {
  if (message.run_id === null || message.suggestions === null || message.suggestions.length === 0) return null

  return {
    run_id: message.run_id,
    generated_at: message.created_at,
    expires_at: message.run_expires_at ?? null,
    expired: message.run_expired === true,
    suggestions: message.suggestions,
    notes: [],
  }
}
