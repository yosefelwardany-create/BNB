import { QueryClient } from '@tanstack/react-query'
import { StaleOrganizationError } from '@/api/client'

/**
 * The query client's defaults, in one place.
 *
 * Built by a function rather than held in a module variable because the
 * application now owns one client *per selected account*: switching accounts
 * throws the old cache away and starts a new one, so nothing fetched for one
 * client can ever be read under another.
 */
export function createQueryClient(): QueryClient {
  return new QueryClient({
    defaultOptions: {
      queries: {
        // A minute unless a query says otherwise (see api/queries for the
        // kinds of data and what each uses). Every request costs the server a
        // second or more, so a screen opened again within the minute is drawn
        // from what is here, and anything older is drawn from it too while it
        // is asked for again in the background.
        staleTime: 60_000,

        // Kept for half an hour after the last screen using it closes, so
        // going back to a screen shows its rows at once rather than a
        // skeleton, then refreshes them.
        gcTime: 30 * 60_000,

        // Not on every return to the window: with a dozen queries mounted,
        // switching back to the tab sent a dozen slow requests at once. The
        // queries whose data changes behind the person's back (the inbox,
        // arrivals, the calendar) opt in where they are defined.
        refetchOnWindowFocus: false,
        retry: (failureCount, error) => {
          // A response that belongs to a previously selected account is
          // discarded, and asking again under the new one is the remount's
          // job, not a retry's.
          if (error instanceof StaleOrganizationError) return false

          // A permission or validation failure will not succeed on retry.
          const status = (error as { status?: number }).status
          if (status !== undefined && status >= 400 && status < 500) return false
          return failureCount < 2
        },
      },
    },
  })
}
