import { useCallback, useState } from 'react'
import type { Money } from '@/api/types'
import { formatDay } from '@/lib/datetime'
import { formatMoney } from '@/lib/format'

/**
 * Settings > Currencies, and showing the calendar's prices in another one.
 *
 * Display only, everywhere in this file. A listing is priced, saved and sent
 * to channels in its own currency; what is converted here is drawn on the
 * screen with "≈", the rate and the rate's date, and never sent anywhere.
 */

export interface AccountCurrency {
  id: string
  code: string
  name: string
  symbol: string
  /** The account's base currency, which its books are kept in. */
  is_base: boolean
  /** How many listings and properties are priced in it. */
  listings: number
  properties: number
}

export type RateSourceKey = 'bank_of_canada' | 'ecb' | 'manual'

export interface CurrencySettings {
  rate_source: RateSourceKey
  rate_source_label: string
  is_live: boolean
  last_attempted_at: string | null
  /** When a fetch last recorded rates. */
  last_fetched_at: string | null
  last_error: string | null
  last_error_at: string | null
}

/** The rate one currency converts to another at, for display, and where it came from. */
export interface DisplayRate {
  from: string
  to: string
  known: boolean
  /** A decimal string, so the stored precision is not lost on the way. */
  rate: string | null
  /** The day the rate applies to: the source's publication day, or the day a manual rate was set. */
  rate_date: string | null
  source: string | null
  source_label: string | null
  /** Typed by staff; wins over a fetched rate until cleared. */
  manual: boolean
  override_id: string | null
}

export interface RateOverride {
  id: string
  base_currency: string
  quote_currency: string
  rate: string
  set_at: string
  set_by: string | null
}

export interface CurrenciesResponse {
  data: AccountCurrency[]
  meta: {
    base_currency: string
    settings: CurrencySettings
    rate_sources: { value: RateSourceKey; label: string; is_live: boolean }[]
    rates: DisplayRate[]
    overrides: RateOverride[]
    catalogue: { code: string; name: string }[]
  }
}

export interface CurrenciesChanged extends CurrenciesResponse {
  message: string
  outcome?: { summary: string; recorded: unknown[]; kept: string[]; errors: string[]; skipped: string | null }
}

export const CURRENCIES_KEY = ['currencies'] as const

/** How many minor-unit digits a currency has, as the browser formats it: 2 for CAD, 0 for JPY. */
export function currencyExponent(currency: string): number {
  try {
    return new Intl.NumberFormat('en-GB', { style: 'currency', currency }).resolvedOptions().maximumFractionDigits ?? 2
  } catch {
    return 2
  }
}

/** An amount in minor units in the shape `formatMoney` takes. */
export function moneyFromMinor(minor: number, currency: string): Money {
  const exponent = currencyExponent(currency)

  return { amount: minor, currency, formatted: (minor / 10 ** exponent).toFixed(exponent) }
}

/** The symbol the browser writes a currency with ("US$", "€"), to suggest one. */
export function suggestedSymbol(code: string): string {
  try {
    const part = new Intl.NumberFormat('en-GB', { style: 'currency', currency: code })
      .formatToParts(0)
      .find((piece) => piece.type === 'currency')

    return part?.value ?? code
  } catch {
    return code
  }
}

export function findRate(rates: DisplayRate[], from: string, to: string): DisplayRate | undefined {
  return rates.find((rate) => rate.from === from && rate.to === to)
}

export interface Converted {
  minor: number
  currency: string
  rate: DisplayRate
}

/**
 * An amount shown in another currency, or null when there is nothing to
 * convert (the same currency) or no rate to convert at — in which case the
 * screen keeps the listing's own figure rather than guessing.
 */
export function convertMinor(minor: number, from: string, to: string, rates: DisplayRate[]): Converted | null {
  if (from === to) return null

  const rate = findRate(rates, from, to)
  if (rate === undefined || !rate.known || rate.rate === null) return null

  const factor = Number(rate.rate)
  if (!Number.isFinite(factor) || factor <= 0) return null

  const major = (minor / 10 ** currencyExponent(from)) * factor

  return { minor: Math.round(major * 10 ** currencyExponent(to)), currency: to, rate }
}

/** "0.7312": four places, which is how rates are quoted. */
export function formatRate(rate: string | null): string {
  const value = Number(rate)

  return Number.isFinite(value) ? value.toFixed(4) : '—'
}

/** What a converted figure rests on: "at 0.7312 (8 Dec 2026)", or "(manual, 8 Dec 2026)". */
export function rateBasis(rate: DisplayRate): string {
  const when = rate.rate_date !== null ? formatDay(rate.rate_date) : 'undated'

  return `at ${formatRate(rate.rate)} (${rate.manual ? 'manual, ' : ''}${when})`
}

/** "In USD: US$91.40 at 0.7312 (8 Dec 2026)": the exact figure, for a tooltip. */
export function approxLabel(converted: Converted): string {
  return `In ${converted.currency}: ${formatMoney(moneyFromMinor(converted.minor, converted.currency))} ${rateBasis(converted.rate)}`
}

/**
 * A converted figure as a calendar cell shows it: whole units, "91", with no
 * prefix. The page and the row say the figures are converted, and the tooltip
 * carries the exact amount and the rate, so the cell only has to be readable.
 */
export function approxShort(converted: Converted): string {
  const units = converted.minor / 10 ** currencyExponent(converted.currency)

  return String(Math.round(units))
}

const PREFERENCE_KEY = 'habitat.calendar.display-currency'

function preferenceKey(userId: string | undefined): string {
  return `${PREFERENCE_KEY}:${userId ?? 'signed-out'}`
}

/**
 * The currency a person chose to see the calendar's prices in, or null for
 * each listing's own (the default, so nothing changes until somebody picks).
 *
 * Kept in this browser per person: a view preference, like a folded sidebar.
 */
export function useDisplayCurrency(userId: string | undefined): [string | null, (code: string | null) => void] {
  const key = preferenceKey(userId)
  const [stored, setStored] = useState<{ key: string; code: string | null }>(() => ({ key, code: read(key) }))
  // Another person signing in on this browser has their own choice.
  const code = stored.key === key ? stored.code : read(key)

  const choose = useCallback(
    (next: string | null) => {
      try {
        if (next === null) localStorage.removeItem(key)
        else localStorage.setItem(key, next)
      } catch {
        // Private mode: the choice lasts as long as the page does.
      }
      setStored({ key, code: next })
    },
    [key],
  )

  return [code, choose]
}

function read(key: string): string | null {
  try {
    const value = localStorage.getItem(key)

    return value !== null && /^[A-Z]{3}$/.test(value) ? value : null
  } catch {
    return null
  }
}
