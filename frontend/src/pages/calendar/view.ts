import { useCallback } from 'react'
import { useSearchParams } from 'react-router-dom'

/**
 * Which of the calendar's two views is showing: the timeline (every listing,
 * one row each) or the months (one listing, month by month).
 *
 * Kept in the address, so a link or a reload opens the same view, and in this
 * browser, so coming back to the Calendar from elsewhere does too. The
 * address wins when it says; the timeline is the default, so nothing changes
 * for anybody until they pick.
 */
export type CalendarView = 'timeline' | 'months'

const VIEW_KEY = 'habitat.calendar.view'

function stored(): CalendarView {
  try {
    return localStorage.getItem(VIEW_KEY) === 'months' ? 'months' : 'timeline'
  } catch {
    return 'timeline'
  }
}

export function useCalendarView(): [CalendarView, (view: CalendarView) => void] {
  const [params, setParams] = useSearchParams()
  const asked = params.get('view')
  const view: CalendarView = asked === 'months' || asked === 'timeline' ? asked : stored()

  const choose = useCallback(
    (next: CalendarView) => {
      try {
        localStorage.setItem(VIEW_KEY, next)
      } catch {
        // Private mode: the address still carries it.
      }
      setParams(
        (current) => {
          const updated = new URLSearchParams(current)
          updated.set('view', next)
          if (next === 'timeline') updated.delete('listing')

          return updated
        },
        { replace: true },
      )
    },
    [setParams],
  )

  return [view, choose]
}

/** The listing the month view shows, kept in the address beside the view. */
export function useMonthsListing(): [string | null, (listingId: string) => void] {
  const [params, setParams] = useSearchParams()

  const choose = useCallback(
    (listingId: string) =>
      setParams(
        (current) => {
          const updated = new URLSearchParams(current)
          updated.set('listing', listingId)

          return updated
        },
        { replace: true },
      ),
    [setParams],
  )

  return [params.get('listing'), choose]
}
