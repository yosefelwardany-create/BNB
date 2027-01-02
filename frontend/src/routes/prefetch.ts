import { useCallback } from 'react'
import { useQueryClient, type QueryClient } from '@tanstack/react-query'
import { dashboardSummaryQuery } from '@/api/dashboard'
import { homeRoomQuery, homeTodayQuery } from '@/api/home'
import {
  arrivalsQuery,
  attentionQuery,
  CALENDAR_DEFAULT_SPAN,
  calendarQuery,
  conversationsQuery,
  defaultInboxView,
  guestsQuery,
  inboxSummaryQuery,
  reservationsQuery,
  unpaidQuery,
  unreadNotificationsQuery,
} from '@/api/queries'
import type { MeResponse } from '@/api/types'
import { useAuth } from '@/lib/auth'
import { addCalendarDays, dateInTimezone } from '@/lib/format'
import { listingOptionsQuery, propertyOptionsQuery } from '@/lib/options'
import { preloadRoute } from '@/routes/pages'
import { readHint, writeHint } from '@/routes/sessionHint'

/**
 * A screen's first requests, started before the screen is.
 *
 * Every request takes the server a second or more, so a screen that waits to
 * mount before asking keeps people waiting twice: once for its code, once for
 * its data. Here the data is asked for when the intent is clear (the pointer
 * rests on a nav link, or the link is focused) and, at start-up, alongside the
 * session check instead of after it.
 *
 * Each prefetch builds the very key and request its screen will, from
 * api/queries, so the screen finds the answer in the cache (or the request
 * still in flight) and does not ask again. Data that is already fresh is not
 * asked for at all.
 */

export interface PrefetchContext {
  /** The account's time zone, which decides what "today" is. */
  timezone: string
  can: (permission: string) => boolean
  /** Whether "/" is Habitat Home for this person. */
  home?: boolean
}

export function prefetchRouteData(path: string, client: QueryClient, context: PrefetchContext): void {
  const { can, timezone } = context
  const today = dateInTimezone(new Date(), timezone)
  const readsInbox = can('messages.view') || can('messages.send')
  const address = path.split(/[?#]/)[0]?.replace(/\/+$/, '') || '/'

  switch (address === '/' ? (context.home === true ? '/home' : '/dashboard') : address) {
    case '/home':
      void client.prefetchQuery(homeRoomQuery())
      void client.prefetchQuery(homeTodayQuery())
      break

    case '/dashboard':
      // The status cards: one answer, each card already sized to what this
      // person may see.
      void client.prefetchQuery(dashboardSummaryQuery())
      if (can('reservations.view')) {
        void client.prefetchQuery(arrivalsQuery(today))
        void client.prefetchQuery(unpaidQuery())
      }
      if (can('messages.view')) {
        void client.prefetchQuery(inboxSummaryQuery())
        void client.prefetchQuery(attentionQuery())
      }
      break

    case '/inbox':
      if (readsInbox) {
        void client.prefetchQuery(inboxSummaryQuery())
        void client.prefetchInfiniteQuery(conversationsQuery(defaultInboxView()))
        void client.prefetchQuery(propertyOptionsQuery())
      }
      break

    case '/calendar':
      if (can('calendar.view')) {
        void client.prefetchQuery(calendarQuery(today, addCalendarDays(today, CALENDAR_DEFAULT_SPAN)))
        void client.prefetchQuery(propertyOptionsQuery())
      }
      break

    case '/reservations':
      if (can('reservations.view')) {
        void client.prefetchQuery(reservationsQuery({ search: '', status: '', page: 1 }))
        void client.prefetchQuery(listingOptionsQuery())
      }
      break

    case '/guests':
      if (can('guests.view')) void client.prefetchQuery(guestsQuery({ search: '', page: 1 }))
      break
  }
}

/** Get a workspace screen ready: its code, and with `withData` its first requests. */
export function usePrefetchRoute() {
  const client = useQueryClient()
  const { session, can } = useAuth()
  const timezone = session?.organization?.timezone ?? 'UTC'

  return useCallback(
    (path: string, withData: boolean) => {
      preloadRoute(path)
      if (withData && session?.organization != null) prefetchRouteData(path, client, { timezone, can, home: session.home === 'on' })
    },
    [client, session, can, timezone],
  )
}

/** Remember what the next page load can start from: see routes/sessionHint. */
export function rememberSession(session: MeResponse | null): void {
  if (session === null || session.organization === null) {
    writeHint(null)
    return
  }

  const unrestricted = session.is_platform_admin || session.permissions.includes('*')
  writeHint({
    organizationId: session.organization.id,
    timezone: session.organization.timezone,
    permissions: unrestricted ? null : session.permissions,
    home: session.home === 'on',
  })
}

let startedUp = false

/**
 * At start-up, ask for the opening screen's data while the session is still
 * being checked. Once per page load, and only for the account the last session
 * was about: a stale guess costs a request, never a wrong screen, because the
 * cache is per account and the session check still decides what is drawn.
 */
export function prefetchAtStartup(path: string, client: QueryClient): void {
  if (startedUp) return
  startedUp = true

  const hint = readHint()
  if (hint === null) return

  const permissions = hint.permissions
  prefetchRouteData(path, client, {
    timezone: hint.timezone,
    can: (permission) => permissions === null || permissions.includes(permission),
    home: hint.home,
  })
  void client.prefetchQuery(unreadNotificationsQuery())
  if (permissions === null || permissions.includes('messages.view') || permissions.includes('messages.send')) {
    void client.prefetchQuery(inboxSummaryQuery())
  }
}
