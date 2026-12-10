import type { PricingMode } from '@/api/pricing'
import type { Money } from '@/api/types'
import { displayPreferences, formatDay } from '@/lib/datetime'
import { formatMoney } from '@/lib/format'

/**
 * Small helpers for Manage > Pricing: amounts typed in the property's
 * currency, money built from minor units, and the short labels the cards and
 * the preview use.
 */

export const MODE_LABELS: Record<PricingMode, string> = {
  off: 'Off',
  suggest: 'Suggest only',
  automatic: 'Automatic',
}

/** How many nights the live preview shows. */
export const PREVIEW_SPANS = [14, 30] as const
export type PreviewSpan = (typeof PREVIEW_SPANS)[number]

/** Currencies with no minor unit, or with three. Everything else has two. */
const MINOR_DIGITS: Record<string, number> = {
  JPY: 0, KRW: 0, CLP: 0, ISK: 0, VND: 0, PYG: 0, UGX: 0, XOF: 0, XAF: 0,
  BHD: 3, KWD: 3, OMR: 3, JOD: 3, TND: 3,
}

export function minorDigits(currency: string): number {
  return MINOR_DIGITS[currency.toUpperCase()] ?? 2
}

/** A typed amount as minor units, or null when empty. */
export function toMinorUnits(value: string, currency: string): number | null {
  if (value.trim() === '') return null
  const amount = Number(value)
  if (!Number.isFinite(amount) || amount < 0) return null

  return Math.round(amount * 10 ** minorDigits(currency))
}

export function toDecimalInput(money: Money | null): string {
  return money === null ? '' : money.formatted
}

/** Money from minor units, shaped like the API's. */
export function moneyOf(amount: number, currency: string): Money {
  const digits = minorDigits(currency)

  return { amount, currency, formatted: (amount / 10 ** digits).toFixed(digits) }
}

/**
 * A price for a card or a chart label: "€120", or "€120.50" when it has
 * cents. Tables keep {@link formatMoney}'s full form.
 */
export function formatPrice(money: Money | null | undefined): string {
  if (!money) return '—'

  const value = Number(money.formatted)
  if (Number.isNaN(value)) return formatMoney(money)

  return new Intl.NumberFormat('en-GB', {
    style: 'currency',
    currency: money.currency,
    minimumFractionDigits: Number.isInteger(value) ? 0 : undefined,
  }).format(value)
}

export function numberFrom(value: string): number {
  const number = Number(value)
  return Number.isFinite(number) ? number : 0
}

export function percent(basisPoints: number): string {
  const value = basisPoints / 100
  const text = Number.isInteger(value) ? String(value) : value.toFixed(1)
  return `${basisPoints > 0 ? '+' : ''}${text}%`
}

export function signedMoney(money: Money): string {
  const text = formatMoney(money)
  return money.amount > 0 ? `+${text}` : text
}

export function pluralNights(count: number): string {
  return count === 1 ? '1 night' : `${count} nights`
}

export const WEEKDAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']

/** The weekday of a calendar date, read in UTC so it never moves. */
export function weekday(date: string): string {
  return WEEKDAYS[new Date(`${date}T12:00:00Z`).getUTCDay()] ?? ''
}

/**
 * "Fri 11 Dec 2026", in the person's date style. The written-out style
 * already names the weekday, so it is not said twice.
 */
export function nightLabel(date: string): string {
  return displayPreferences().date_style === 'long' ? formatDay(date) : `${weekday(date)} ${formatDay(date)}`
}
