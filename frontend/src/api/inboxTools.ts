import type { Money } from '@/api/types'
import { api } from '@/api/client'

/**
 * Inbox tools (round 7): each listing's Airbnb booking link, the stay beside
 * a thread with its cancellation standing, other listings to suggest when
 * the one asked about is taken, and translating one chat.
 *
 * Kept apart from `types.ts`, like the other single-surface modules here;
 * the server side is `routes/api/inbox-tools.php`. Nothing here sends
 * anything to a guest: links and suggestions go into the composer.
 */

/** A listing's Airbnb booking link: one saved by staff, or one worked out from Airbnb's id. */
export interface AirbnbBookingLink {
  listing_id: string
  url: string | null
  source: 'custom' | 'derived' | null
  custom_url: string | null
  derived_url: string | null
  airbnb_listing_id: string | null
  derived_from: 'channel' | 'booking' | null
  listing_name?: string
  /** The same link opening on the guest's dates, where Airbnb takes them. */
  with_dates_url?: string | null
  can_edit?: boolean
}

export interface StayMoment {
  date: string
  time: string
  /** The instant, to read on the property's clock. */
  at: string
}

export interface StayReservation {
  id: string
  status: string
  status_label: string
  is_enquiry: boolean
  channel: string
  channel_label: string
  confirmation_code: string | null
  reference_label: string
  internal_code: string | null
  timezone: string
  check_in: StayMoment
  check_out: StayMoment
  nights: number
  guests: { adults: number | null; children: number | null; infants: number | null; pets: number | null; total: number | null }
  booked_at: string | null
}

export interface CancellationStanding {
  status: 'known' | 'unknown' | 'name_only' | 'not_applicable'
  evaluated_at: string
  timezone: string
  check_in_at: string
  long_term: boolean
  policy: { name: string | null; key: string | null; source: string | null; source_label: string | null; summary: string | null } | null
  estimate: boolean
  estimate_note: string | null
  message: string | null
  stage: 'full' | 'partial' | 'none' | null
  applies_now: boolean
  refund: Money | null
  refund_percent: number | null
  base: Money | null
  tier: { label: string; refund_percent: number | null; days_before: number | null } | null
  next_change: { at: string; refund: Money | null; refund_percent: number | null; tier_percent: number | null } | null
  paid: Money | null
  paid_note: string | null
  explanation: string | null
  days_before_arrival: number | null
}

export interface RequestedStay {
  checked: boolean
  available: boolean | null
  reasons: string[]
  listing_id: string | null
}

export interface StayDefaults {
  check_in: string
  check_out: string
  nights: number
  guests: number
  adults: number
}

export interface ConversationStay {
  conversation_id: string
  listing: { id: string; name: string; title: string; property_id: string; property_name: string | null } | null
  booking_link: AirbnbBookingLink | null
  stay: StayDefaults | null
  reservation: StayReservation | null
  cancellation: CancellationStanding | null
  requested: RequestedStay
}

export interface AlternativeListing {
  listing: { id: string; name: string; title: string; max_occupancy: number; bedrooms: number | null }
  property: { id: string; name: string | null; city: string | null }
  same_property: boolean
  photo_url: string | null
  nights: number
  total: Money
  nightly: Money
  booking_link: { url: string | null; source: 'custom' | 'derived' | null; with_dates_url: string | null }
  suggestion: { text: string; text_without_price: string }
}

export interface AlternativesResult {
  check_in: string
  check_out: string
  nights: number
  guests: number
  language: string
  requested: RequestedStay
  alternatives: AlternativeListing[]
  considered: number
  checked: number
  more_possible: boolean
  price_note: string
}

export interface ChatTranslationResult {
  enabled: boolean
  chat_mode: 'on' | 'off' | null
  account_enabled: boolean
  target_language: string | null
  queued: number
  model_available: boolean
  model_reason: string | null
}

// ---------------------------------------------------------------------------
// Requests
// ---------------------------------------------------------------------------

export function conversationStayQuery(conversationId: string | null) {
  return {
    queryKey: ['conversation-stay', conversationId] as const,
    queryFn: () => api.get<{ data: ConversationStay }>(`conversations/${conversationId}/stay`),
    enabled: conversationId !== null,
    retry: false,
    staleTime: 60_000,
  }
}

export interface AlternativesSearch {
  check_in?: string
  check_out?: string
  guests?: number
}

export function alternativesQuery(conversationId: string, search: AlternativesSearch) {
  return {
    queryKey: ['conversation-alternatives', conversationId, search.check_in ?? null, search.check_out ?? null, search.guests ?? null] as const,
    queryFn: () =>
      api.get<{ data: AlternativesResult }>(`conversations/${conversationId}/alternatives`, {
        ...(search.check_in !== undefined ? { check_in: search.check_in } : {}),
        ...(search.check_out !== undefined ? { check_out: search.check_out } : {}),
        ...(search.guests !== undefined ? { guests: String(search.guests) } : {}),
      }),
    retry: false,
  }
}

export function airbnbLinksQuery(propertyId: string) {
  return {
    queryKey: ['airbnb-links', propertyId] as const,
    queryFn: () => api.get<{ data: AirbnbBookingLink[] }>(`properties/${propertyId}/airbnb-links`),
    retry: false,
  }
}

/** Save (or, with null, remove) a listing's own Airbnb booking link. */
export function saveAirbnbLink(listingId: string, url: string | null) {
  return api.patch<{ data: AirbnbBookingLink; message: string }>(`listings/${listingId}/airbnb-link`, {
    airbnb_booking_url: url,
  })
}

/** Translate this chat, or stop. Changes how it is read; sends nothing. */
export function setChatTranslation(conversationId: string, enabled: boolean) {
  return api.patch<{ data: ChatTranslationResult; message: string }>(`conversations/${conversationId}/translation`, {
    enabled,
  })
}
