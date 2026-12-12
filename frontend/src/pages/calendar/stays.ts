import type { CalendarResponse } from '@/api/types'
import { currencyExponent } from '@/api/currencies'

export type CalendarStay = CalendarResponse['reservations'][number]

/**
 * One week row's piece of a stay's bar.
 *
 * A stay is drawn over the nights it holds, from its arrival up to the night
 * before departure. Across week rows it breaks into segments: square where it
 * carries on into the row before or after, rounded where it really starts or
 * ends. The guest's avatar and name go on its first segment in each month,
 * as the reference has them; the rest is the bar alone (each segment still
 * says who it is to a screen reader and on hover).
 */
export interface StaySegment {
  stay: CalendarStay
  /** Columns 0 to 6 of the week row, both included. */
  start: number
  end: number
  startsHere: boolean
  endsHere: boolean
  /** Bars that would overlap in a row (rooms of a type) stack in lanes. */
  lane: number
  labelled: boolean
}

/**
 * The segments of a month's stays, row by row. `weeks` is the month as
 * `monthWeeks` gives it (null for days of other months).
 */
export function staySegments(weeks: (string | null)[][], stays: CalendarStay[]): StaySegment[][] {
  const labelled = new Set<string>()
  const ordered = [...stays].sort((a, b) => a.check_in_date.localeCompare(b.check_in_date) || a.id.localeCompare(b.id))

  return weeks.map((week) => {
    const row: StaySegment[] = []

    for (const stay of ordered) {
      let start = -1
      let end = -1

      week.forEach((date, column) => {
        if (date !== null && date >= stay.check_in_date && date < stay.check_out_date) {
          if (start === -1) start = column
          end = column
        }
      })

      if (start === -1) continue

      const first = week[start]!
      const last = week[end]!
      const label = !labelled.has(stay.id)
      labelled.add(stay.id)

      row.push({
        stay,
        start,
        end,
        startsHere: first === stay.check_in_date,
        endsHere: last === lastNight(stay),
        lane: 0,
        labelled: label,
      })
    }

    // Greedy lanes: each bar takes the first lane free from its start.
    const lanesEnd: number[] = []
    for (const segment of row.sort((a, b) => a.start - b.start)) {
      let lane = lanesEnd.findIndex((until) => until < segment.start)
      if (lane === -1) lane = lanesEnd.length
      lanesEnd[lane] = segment.end
      segment.lane = lane
    }

    return row
  })
}

/** The last night of a stay: the day before departure. */
export function lastNight(stay: CalendarStay): string {
  const date = new Date(`${stay.check_out_date}T12:00:00Z`)
  date.setUTCDate(date.getUTCDate() - 1)

  return date.toISOString().slice(0, 10)
}

/** Who a stay is for, as a bar names it. */
export function stayName(stay: CalendarStay): string {
  return stay.guest_name ?? stay.display_reference ?? stay.confirmation_code
}

/**
 * A price as a month cell shows it: whole units with the currency's sign,
 * "€95". The exact figure is in the cell's label.
 */
export function wholePrice(minor: number, currency: string): string {
  const units = Math.round(minor / 10 ** currencyExponent(currency))

  try {
    return new Intl.NumberFormat('en-GB', {
      style: 'currency',
      currency,
      minimumFractionDigits: 0,
      maximumFractionDigits: 0,
    }).format(units)
  } catch {
    return `${units} ${currency}`
  }
}
