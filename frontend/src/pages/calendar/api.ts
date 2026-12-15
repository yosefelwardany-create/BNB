import { queryOptions } from '@tanstack/react-query'
import { api } from '@/api/client'
import { FRESH } from '@/api/queries'
import type { CalendarResponse } from '@/api/types'

/** The month view's reads: its rail of listings, a month of one listing, and that listing's sidebar. */

export interface CalendarRailListing {
  listing_id: string
  listing_name: string
  listing_status: string
  property_id: string
  property_name: string | null
  currency: string
  timezone: string | null
  /** The property's cover, else its next usable photo, else the listing's own; null: the rail then shows initials. */
  photo_url: string | null
}

export interface CalendarRailResponse {
  data: CalendarRailListing[]
  meta: { bounds: { earliest: string; latest: string; today: string } }
}

/** A discount Habitat itself applies: a length-of-stay pricing rule or an automatic promotion. */
export interface SummaryDiscount {
  source: 'rule' | 'promotion'
  name: string
  minimum_nights: number | null
  percent: number | null
  /** Minor units: per night for a rule, off the stay for a promotion. */
  amount: number | null
  amount_currency?: string | null
  free_nights?: number | null
  stay_from: string | null
  stay_to: string | null
}

/** A discount the channel holds, as last imported. */
export interface ChannelDiscount {
  kind: 'length_of_stay' | 'early_booking' | 'last_minute'
  percent: number
  /** Nights for a length-of-stay discount, days before arrival otherwise. */
  threshold: number
}

export interface CalendarListingSummary {
  listing_id: string
  property_id: string
  currency: string
  availability: {
    minimum_nights: number | null
    maximum_nights: number | null
    advance_notice_hours: number | null
    booking_window_days: number | null
  }
  discounts: SummaryDiscount[]
  cancellation: { name: string; description: string | null; free_cancellation_days: number | null } | null
  /** The channel's own rules, imported through the channel manager. Read-only here. */
  channel: {
    name: string
    synced_at: string | null
    minimum_nights: number | null
    maximum_nights: number | null
    advance_notice_hours: number | null
    booking_window_days: number | null
    cancellation_policy: string | null
    long_term_cancellation_policy: string | null
    discounts: ChannelDiscount[]
  } | null
}

export const calendarRailQuery = () =>
  queryOptions({
    queryKey: ['calendar-rail'] as const,
    queryFn: () => api.get<CalendarRailResponse>('calendar/listings'),
    staleTime: FRESH.reference,
  })

/**
 * One month of one listing. Under the calendar's own key, so a manual price
 * changed on it is patched and asked for again like the timeline's nights.
 */
export const calendarMonthQuery = (listingId: string, from: string, to: string) =>
  queryOptions({
    queryKey: ['calendar', from, to, { listing: listingId }] as const,
    queryFn: () => api.get<CalendarResponse>('calendar', { from, to, 'listing_ids[0]': listingId }),
    staleTime: FRESH.list,
  })

export const calendarSummaryQuery = (listingId: string) =>
  queryOptions({
    queryKey: ['calendar-summary', listingId] as const,
    queryFn: () => api.get<{ data: CalendarListingSummary }>(`calendar/listings/${listingId}/summary`),
    staleTime: FRESH.reference,
  })

/** "Harbour Loft — Whole flat", or the one name where the two are the same. */
export function railName(listing: CalendarRailListing): string {
  return listing.property_name !== null && listing.property_name !== listing.listing_name
    ? `${listing.property_name} — ${listing.listing_name}`
    : listing.listing_name
}
