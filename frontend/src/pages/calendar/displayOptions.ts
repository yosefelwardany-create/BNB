import { useCallback, useState } from 'react'

/**
 * What the calendar shows, as each person likes it: which details are drawn
 * on a row and its nights, how tall the rows are, whether weekends stand
 * out, and which of the account's currencies the "Show prices in" switch
 * offers.
 *
 * Kept in this browser per person, beside the chosen display currency
 * (`useDisplayCurrency`), because it is a way of looking at the calendar and
 * not a fact about the account: two people sharing a laptop each keep their
 * own. The defaults are what the calendar showed before there was a choice,
 * plus the row photo, so nothing anybody relied on disappears.
 *
 * A stored value is read field by field and anything unknown or malformed
 * falls back to its default, so a choice saved by an older version of the
 * screen never breaks a newer one.
 */

export type CalendarDensity = 'comfortable' | 'compact'

export interface CalendarDisplay {
  /** The property's photo beside each row's name. */
  photo: boolean
  /** Each night's price. */
  price: boolean
  /** A night's minimum stay, where one is set. */
  minStay: boolean
  /** The guest's name on a booked night, beside its channel. */
  guestName: boolean
  /** The channel's letter on a booked night. */
  channel: boolean
  /** The row's occupancy figure and bar. */
  occupancy: boolean
  density: CalendarDensity
  weekends: boolean
  /** Account currencies left out of the "Show prices in" switch. */
  hiddenCurrencies: string[]
}

export const DEFAULT_CALENDAR_DISPLAY: CalendarDisplay = {
  photo: true,
  price: true,
  minStay: false,
  guestName: false,
  channel: true,
  occupancy: true,
  density: 'comfortable',
  weekends: true,
  hiddenCurrencies: [],
}

const KEY = 'habitat.calendar.display'

function storageKey(userId: string | undefined): string {
  return `${KEY}:${userId ?? 'signed-out'}`
}

const FLAGS = ['photo', 'price', 'minStay', 'guestName', 'channel', 'occupancy', 'weekends'] as const

export function readCalendarDisplay(userId: string | undefined): CalendarDisplay {
  let raw: unknown = null

  try {
    const text = localStorage.getItem(storageKey(userId))
    raw = text === null ? null : JSON.parse(text)
  } catch {
    raw = null
  }

  if (raw === null || typeof raw !== 'object') return DEFAULT_CALENDAR_DISPLAY

  const stored = raw as Record<string, unknown>
  const display: CalendarDisplay = { ...DEFAULT_CALENDAR_DISPLAY }

  for (const flag of FLAGS) {
    if (typeof stored[flag] === 'boolean') display[flag] = stored[flag]
  }
  if (stored.density === 'compact' || stored.density === 'comfortable') display.density = stored.density
  if (Array.isArray(stored.hiddenCurrencies)) {
    display.hiddenCurrencies = stored.hiddenCurrencies.filter(
      (code): code is string => typeof code === 'string' && /^[A-Z]{3}$/.test(code),
    )
  }

  return display
}

export function useCalendarDisplay(
  userId: string | undefined,
): [CalendarDisplay, (change: Partial<CalendarDisplay>) => void, () => void] {
  const key = storageKey(userId)
  const [stored, setStored] = useState<{ key: string; display: CalendarDisplay }>(() => ({
    key,
    display: readCalendarDisplay(userId),
  }))
  // Another person signing in on this browser has their own choice.
  const display = stored.key === key ? stored.display : readCalendarDisplay(userId)

  const write = useCallback(
    (next: CalendarDisplay) => {
      try {
        if (JSON.stringify(next) === JSON.stringify(DEFAULT_CALENDAR_DISPLAY)) localStorage.removeItem(key)
        else localStorage.setItem(key, JSON.stringify(next))
      } catch {
        // Private mode: the choice lasts as long as the page does.
      }
      setStored({ key, display: next })
    },
    [key],
  )

  const change = useCallback(
    (update: Partial<CalendarDisplay>) => write({ ...display, ...update }),
    [display, write],
  )
  const reset = useCallback(() => write(DEFAULT_CALENDAR_DISPLAY), [write])

  return [display, change, reset]
}
