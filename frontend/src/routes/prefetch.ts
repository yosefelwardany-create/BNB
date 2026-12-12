import { useCallback } from 'react'
import { useQueryClient, type QueryClient } from '@tanstack/react-query'
import { currentAuth } from '@/api/client'
import { dashboardSummaryQuery } from '@/api/dashboard'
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
}

export function prefetchRouteData(path: string, client: QueryClient, context: PrefetchContext): void {
  const { can, timezone } = context
  const today = dateInTimezone(new Date(), timezone)
  const readsInbox = can('messages.view') || can('messages.send')

  switch (path.split(/[?#]/)[0]?.replace(/\/+$/, '') || '/') {
    case '/':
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
      if (withData && session?.organization != null) prefetchRouteData(path, client, { timezone, can })
    },
    [client, session, can, timezone],
  )
}

/*
 * What the start-up prefetch needs before the session has loaded: the account,
 * its time zone and what this person may see, as the last session said. Only
 * used when the account selected now is the one it describes; the session
 * check that runs alongside still decides what is drawn.
 */
const HINT_KEY = 'habitat.session-hint'

interface SessionHint {
  organizationId: string
  timezone: string
  /** Null for somebody who may see everything. */
  permissions: string[] | null
}

export function rememberSession(session: MeResponse | null): void {
  try {
    if (session === null || session.organization === null) {
      localStorage.removeItem(HINT_KEY)
      return
    }

    const unrestricted = session.is_platform_admin || session.permissions.includes('*')
    const hint: SessionHint = {
      organizationId: session.organization.id,
      timezone: session.organization.timezone,
      permissions: unrestricted ? null : session.permissions,
    }
    localStorage.setItem(HINT_KEY, JSON.stringify(hint))
  } catch {
    // A head start, nothing more.
  }
}

function readHint(): SessionHint | null {
  try {
    const raw = localStorage.getItem(HINT_KEY)
    return raw === null ? null : (JSON.parse(raw) as SessionHint)
  } catch {
    return null
  }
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

  const auth = currentAuth()
  const hint = readHint()
  if (!auth?.token || auth.organizationId === null || hint === null || hint.organizationId !== auth.organizationId) {
    return
  }

  const permissions = hint.permissions
  prefetchRouteData(path, client, {
    timezone: hint.timezone,
    can: (permission) => permissions === null || permissions.includes(permission),
  })
  void client.prefetchQuery(unreadNotificationsQuery())
  if (permissions === null || permissions.includes('messages.view') || permissions.includes('messages.send')) {
    void client.prefetchQuery(inboxSummaryQuery())
  }
}
