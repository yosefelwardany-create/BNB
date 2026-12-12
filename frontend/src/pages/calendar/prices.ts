import type { CalendarDay, CalendarResponse } from '@/api/types'
import { cachePatch } from '../pricing/manualPrices'

/**
 * A night's manual price, changed on screen at once in every cached
 * calendar window (the timeline's and each month's): the same patch the
 * timeline makes, so whichever view the change came from, the other shows it.
 */
export const calendarPricePatch = cachePatch<CalendarResponse>(['calendar'], (cached, { target, amount }) => ({
  ...cached,
  listings: cached.listings.map((row) =>
    row.listing_id !== target.listingId
      ? row
      : {
          ...row,
          days: row.days.map((day): CalendarDay => {
            if (day.date !== target.date) return day

            return amount === null
              ? { ...day, rate_override: null, pending: 'clear' }
              : { ...day, rate_override: amount, rate: amount, pending: 'set' }
          }),
        },
  ),
}))
