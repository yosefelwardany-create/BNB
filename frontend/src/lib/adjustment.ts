import type { BookedRate, Money, StaySnapshot } from '@/api/types'
import { formatDay } from '@/lib/datetime'
import { formatMoney } from '@/lib/format'

/**
 * A change to a booking's price, worked out as staff type.
 *
 * The same arithmetic as the server's `BookedRate::preview`, so the numbers
 * on screen move with every keystroke; the server works them out again when
 * the adjustment is saved, and what it says is what is kept. Amounts are
 * integer minor units throughout, rounded half away from zero.
 *
 * - Only new dates or guests: the booked nightly rate is kept.
 * - A new total: the nightly rate is what is left of it per night.
 * - A new nightly rate: the total follows.
 *
 * Cleaning, fees and taxes are carried over unchanged in every case.
 */

export type PriceMode = 'kept_rate' | 'total' | 'nightly_rate'

export interface PriceChange {
  checkIn: string
  checkOut: string
  mode: PriceMode
  /** The amount typed, in whole units ("640" or "640.00"). */
  amount?: string
}

export type WorkedPrice =
  | {
      ok: true
      nights: number
      total: Money
      accommodation: Money
      extras: Money
      nightlyRate: Money
      difference: Money
      basis: PriceMode
      formula: string
    }
  | { ok: false; error: string }

const DAY = /^\d{4}-\d{2}-\d{2}$/

/** Nights between two days, read as calendar days so no zone moves them. */
export function nightsBetween(checkIn: string, checkOut: string): number | null {
  if (!DAY.test(checkIn) || !DAY.test(checkOut)) return null
  const from = Date.parse(`${checkIn}T00:00:00Z`)
  const to = Date.parse(`${checkOut}T00:00:00Z`)
  if (Number.isNaN(from) || Number.isNaN(to)) return null

  return Math.round((to - from) / 86_400_000)
}

/** "640" or "640.5" in minor units of a currency with `exponent` decimals, or null. */
export function toMinor(value: string, exponent: number): number | null {
  const text = value.trim().replace(/,/g, '')
  if (!/^\d{1,9}(\.\d+)?$/.test(text)) return null

  const [whole, fraction = ''] = text.split('.')
  const padded = fraction.padEnd(exponent + 1, '0')
  const kept = padded.slice(0, exponent)
  const roundUp = Number(padded[exponent] ?? '0') >= 5

  return Number(whole) * 10 ** exponent + (kept === '' ? 0 : Number(kept)) + (roundUp ? 1 : 0)
}

/** An amount divided by a count, rounded half away from zero. */
export function divide(amount: number, by: number): number {
  return Math.sign(amount) * Math.round(Math.abs(amount) / by)
}

/** "1,240.00": how the server writes an amount in a formula. */
export function formatAmount(minor: number, exponent: number): string {
  const sign = minor < 0 ? '-' : ''
  const absolute = Math.abs(minor)
  const unit = 10 ** exponent
  const whole = Math.floor(absolute / unit)
  const fraction = exponent > 0 ? `.${String(absolute % unit).padStart(exponent, '0')}` : ''

  return `${sign}${whole.toLocaleString('en-US')}${fraction}`
}

/** An amount as the API sends money, so it is shown by the same helper. */
export function asMoney(minor: number, currency: string, exponent: number): Money {
  return { amount: minor, currency, formatted: formatAmount(minor, exponent).replace(/,/g, '') }
}

function nightsText(nights: number): string {
  return nights === 1 ? '1 night' : `${nights} nights`
}

export function workOutPrice(booked: BookedRate, change: PriceChange): WorkedPrice {
  const nights = nightsBetween(change.checkIn, change.checkOut)
  if (nights === null) return { ok: false, error: 'Choose a check-in and a check-out.' }
  if (nights < 1) return { ok: false, error: 'Check-out must be after check-in.' }

  const { currency, exponent } = booked
  const extras = booked.extras?.amount ?? 0
  const bookedTotal = booked.total?.amount ?? 0
  const format = (minor: number) => formatAmount(minor, exponent)
  const money = (minor: number) => asMoney(minor, currency, exponent)

  let total: number
  let accommodation: number
  let rate: number
  let formula: string

  if (change.mode === 'total') {
    const typed = toMinor(change.amount ?? '', exponent)
    if (typed === null) return { ok: false, error: 'Enter the new total as a number, such as 1240.00.' }

    total = typed
    accommodation = total - extras
    if (accommodation < 0) {
      return { ok: false, error: `The new total is less than the cleaning, fees and taxes carried over (${format(extras)}).` }
    }

    rate = divide(accommodation, nights)
    formula = `${extras === 0 ? format(total) : `(${format(total)} − ${format(extras)} cleaning, fees and taxes)`} ÷ ${nightsText(nights)} = ${format(rate)}`
  } else {
    let chosen: number | null = booked.nightly_rate?.amount ?? null

    if (change.mode === 'nightly_rate') {
      chosen = toMinor(change.amount ?? '', exponent)
      if (chosen === null) return { ok: false, error: 'Enter the new nightly rate as a number, such as 155.00.' }
    }

    if (chosen === null) {
      return { ok: false, error: 'This booking has no nightly rate to keep. Enter a new total or a nightly rate.' }
    }

    rate = chosen
    accommodation = rate * nights
    total = accommodation + extras
    const carried = extras === 0 ? '' : ` + ${format(extras)} cleaning, fees and taxes`
    formula = `${format(rate)} × ${nightsText(nights)}${carried} = ${format(total)}`
  }

  return {
    ok: true,
    nights,
    total: money(total),
    accommodation: money(accommodation),
    extras: money(extras),
    nightlyRate: money(rate),
    difference: money(total - bookedTotal),
    basis: change.mode,
    formula,
  }
}

/** "+€150.00", "−€40.00" or "No change". */
export function signedDifference(difference: Money, format: (money: Money) => string): string {
  if (difference.amount === 0) return 'No change'
  const absolute = { ...difference, amount: Math.abs(difference.amount), formatted: difference.formatted.replace(/^-/, '') }

  return `${difference.amount > 0 ? '+' : '−'}${format(absolute)}`
}

/** "1 Mar 2027 – 5 Mar 2027 · 4 nights · 2 guests · €600.00", as far as known. */
export function stayText(stay: StaySnapshot): string {
  return [
    stay.check_in !== null && stay.check_out !== null ? `${formatDay(stay.check_in)} – ${formatDay(stay.check_out)}` : null,
    stay.nights !== null ? (stay.nights === 1 ? '1 night' : `${stay.nights} nights`) : null,
    stay.guests !== null ? (stay.guests === 1 ? '1 guest' : `${stay.guests} guests`) : null,
    stay.total !== null ? formatMoney(stay.total) : null,
  ]
    .filter((part): part is string => part !== null)
    .join(' · ')
}
