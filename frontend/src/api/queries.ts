import { infiniteQueryOptions, keepPreviousData, queryOptions } from '@tanstack/react-query'
import { api } from '@/api/client'
import type {
  AppNotification,
  AttentionItem,
  CalendarResponse,
  Conversation,
  Guest,
  InboxSummary,
  Paginated,
  Reservation,
} from '@/api/types'
import { addCalendarDays } from '@/lib/format'
import { markReadLocally, restore } from '@/lib/inboxCache'

/**
 * The queries more than one place asks for, defined once.
 *
 * Two reasons. The same data must sit under the same key everywhere, or it is
 * fetched twice and polled by every component that shows it: the inbox counts
 * were asked for by the sidebar, the dashboard card and the inbox page, each on
 * its own minute timer. And a screen's first request can be started before
 * the screen exists (on hover, or alongside the session check) only if the
 * prefetch builds exactly the key and request the screen will.
 *
 * Freshness is chosen per kind of data rather than once for everything:
 *
 *  - LIVE: what guests and channels change behind your back (threads, counts,
 *    arrivals). Short, and refreshed when the window regains focus.
 *  - LIST: operational lists, changed mostly by the person looking at them, who
 *    invalidates them by saving.
 *  - REFERENCE: properties, listings, currencies: changed rarely, wanted by
 *    every form on the screen.
 */
export const FRESH = {
  live: 30_000,
  list: 60_000,
  reference: 10 * 60_000,
} as const

/** How often the inbox counts are polled, by one component: AppLayout. */
export const INBOX_POLL_MS = 60_000

// ---------------------------------------------------------------------------
// The inbox

/**
 * The counts behind the Inbox badge, the inbox filters and the dashboard's
 * attention card. Polled once, by the layout; everything else only reads it.
 */
export const inboxSummaryQuery = (channel?: InboxChannel) =>
  queryOptions({
    // Round 11: the WhatsApp Inbox's counts under a key of their own.
    queryKey: channel === undefined ? (['conversations', 'summary'] as const) : (['conversations', 'summary', channel] as const),
    queryFn: () => api.get<{ data: InboxSummary }>('conversations/summary', channel === undefined ? undefined : { channel }),
    staleTime: FRESH.live,
    refetchOnWindowFocus: true,
    retry: false,
  })

export const attentionQuery = () =>
  queryOptions({
    queryKey: ['conversations', 'attention'] as const,
    queryFn: () => api.get<{ data: AttentionItem[] }>('conversations/attention'),
    staleTime: FRESH.live,
    refetchOnWindowFocus: true,
  })

export const INBOX_SORTS = [
  { value: 'recent', label: 'Newest' },
  { value: 'oldest', label: 'Oldest' },
  { value: 'waiting', label: 'Waiting longest' },
  { value: 'unread', label: 'Unread first' },
] as const

export type InboxSort = (typeof INBOX_SORTS)[number]['value']

export const INBOX_SORT_KEY = 'habitat.inbox.sort'

/** The sort chosen last time, for an inbox opened without one in its address. */
export function rememberedInboxSort(): InboxSort {
  try {
    const stored = localStorage.getItem(INBOX_SORT_KEY)
    return INBOX_SORTS.some((option) => option.value === stored) ? (stored as InboxSort) : 'recent'
  } catch {
    return 'recent'
  }
}

export interface InboxView {
  filter: string
  sort: InboxSort
  property: string
  from: string
  to: string
  search: string
  /** "Currently hosting": only guests staying right now. Combines with every filter. */
  hosting: boolean
  /** Round 11: WhatsApp's threads alone. Without it the server leaves them out. */
  channel?: InboxChannel
}

/**
 * The one channel with an inbox of its own (round 11). The conversation
 * endpoints leave its threads out unless asked for them by name.
 */
export type InboxChannel = 'whatsapp'

export const INBOX_PAGE_SIZE = 30

/** The inbox as it opens from the sidebar: every chat, the remembered sort. */
export function defaultInboxView(): InboxView {
  return { filter: 'all', sort: rememberedInboxSort(), property: '', from: '', to: '', search: '', hosting: false }
}

/** A page at a time: the whole history of every chat is not one request. */
export const conversationsQuery = (view: InboxView) =>
  infiniteQueryOptions({
    queryKey: ['conversations', view] as const,
    queryFn: ({ pageParam }) =>
      api.get<Paginated<Conversation>>('conversations', {
        filter: view.filter,
        sort: view.sort,
        per_page: INBOX_PAGE_SIZE,
        page: pageParam,
        ...(view.search !== '' ? { search: view.search } : {}),
        ...(view.property !== '' ? { property_id: view.property } : {}),
        ...(view.from !== '' ? { from: view.from } : {}),
        ...(view.to !== '' ? { to: view.to } : {}),
        ...(view.hosting ? { hosting: 1 } : {}),
        ...(view.channel !== undefined ? { channel: view.channel } : {}),
      }),
    initialPageParam: 1,
    getNextPageParam: (last) =>
      last.meta.current_page < last.meta.last_page ? last.meta.current_page + 1 : undefined,
    // A new filter or search keeps the last list on screen until the next
    // arrives, instead of flashing empty.
    placeholderData: keepPreviousData,
    staleTime: FRESH.live,
    refetchOnWindowFocus: true,
  })

/**
 * One thread with its messages. Opening it marks it read on the server, so
 * the list and the counts are shown read as the request leaves, and put back
 * if it fails.
 */
export const conversationQuery = (id: string) =>
  queryOptions({
    queryKey: ['conversation', id] as const,
    queryFn: async ({ client }) => {
      const snapshot = markReadLocally(client, id)

      try {
        return await api.get<{ data: Conversation }>(`conversations/${id}`)
      } catch (error) {
        restore(client, snapshot)
        throw error
      }
    },
    staleTime: FRESH.live,
    refetchOnWindowFocus: true,
  })

// ---------------------------------------------------------------------------
// Reservations, the dashboard and the calendar

export interface ReservationsView {
  search: string
  status: string
  page: number
  /** Only stays that start, or end, on this day (YYYY-MM-DD). */
  arriving_on?: string
  departing_on?: string
}

export const reservationsQuery = (view: ReservationsView) =>
  queryOptions({
    queryKey: ['reservations', view] as const,
    queryFn: () =>
      api.get<Paginated<Reservation>>('reservations', {
        search: view.search || undefined,
        status: view.status || undefined,
        arriving_on: view.arriving_on,
        departing_on: view.departing_on,
        page: view.page,
        per_page: 25,
        sort: 'check_in_date',
      }),
    // Keeping the previous page visible while the next loads avoids the table
    // collapsing to a skeleton on every search or page.
    placeholderData: keepPreviousData,
    staleTime: FRESH.list,
    refetchOnWindowFocus: true,
  })

/** The next seven days of arrivals and departures, from the dashboard. */
export const arrivalsQuery = (today: string) =>
  queryOptions({
    queryKey: ['reservations', 'arrivals', today] as const,
    queryFn: () =>
      api.get<Paginated<Reservation>>('reservations', {
        from: today,
        to: addCalendarDays(today, 6),
        status: 'confirmed,checked_in',
        sort: 'check_in_date',
        per_page: 50,
      }),
    staleTime: FRESH.live,
    refetchOnWindowFocus: true,
  })

export const unpaidQuery = () =>
  queryOptions({
    queryKey: ['reservations', 'unpaid'] as const,
    queryFn: () =>
      api.get<Paginated<Reservation>>('reservations', {
        unpaid_only: true,
        status: 'confirmed,checked_in,checked_out',
        sort: 'check_in_date',
        per_page: 20,
      }),
    staleTime: FRESH.list,
    refetchOnWindowFocus: true,
  })

/** The calendar opens on today, a month wide. */
export const CALENDAR_DEFAULT_SPAN = 30

export const calendarQuery = (start: string, end: string) =>
  queryOptions({
    queryKey: ['calendar', start, end] as const,
    queryFn: () => api.get<CalendarResponse>('calendar', { from: start, to: end }),
    // No placeholder from the previous range: its nights would be drawn under
    // the new range's dates and read as free.
    staleTime: FRESH.list,
    refetchOnWindowFocus: true,
  })

// ---------------------------------------------------------------------------
// Guests

export interface GuestsView {
  search: string
  page: number
}

export const guestsQuery = (view: GuestsView) =>
  queryOptions({
    queryKey: ['guests', view] as const,
    queryFn: () =>
      api.get<Paginated<Guest>>('guests', {
        search: view.search || undefined,
        page: view.page,
        per_page: 25,
      }),
    placeholderData: keepPreviousData,
    staleTime: FRESH.list,
  })

// ---------------------------------------------------------------------------
// Notifications

export const unreadNotificationsQuery = () =>
  queryOptions({
    queryKey: ['notifications', 'unread'] as const,
    queryFn: () => api.get<{ data: { unread: number } }>('notifications/unread-count'),
    staleTime: FRESH.live,
    refetchOnWindowFocus: true,
  })

export const notificationsQuery = () =>
  queryOptions({
    queryKey: ['notifications', 'list'] as const,
    queryFn: () => api.get<Paginated<AppNotification>>('notifications', { per_page: 15 }),
    staleTime: FRESH.live,
  })
