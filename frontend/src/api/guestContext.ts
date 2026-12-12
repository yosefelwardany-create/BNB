import { queryOptions } from '@tanstack/react-query'
import { api } from '@/api/client'
import type { AttentionReason, Money, StaySnapshot } from '@/api/types'

/**
 * The guest sidebar beside a thread, and offers for the guest's own stay.
 *
 * Kept apart from `types.ts`, like the other single-surface modules; the
 * server side is `routes/api/guest-context.php`. Nothing here sends anything
 * to a guest: an offer goes into the composer, where a person sends it.
 */

export type ArrivalState = 'sent' | 'scheduled' | 'withheld' | 'no_code' | 'not_sent' | 'ended' | 'no_booking'

/** Where a booking's arrival details stand. Never the code itself. */
export interface ArrivalStatus {
  state: ArrivalState
  /** When it went (sent) or is due to go (scheduled). */
  at: string | null
  /** Days from today to arrival on the property's clock; negative once arrived. */
  arrives_in_days: number | null
  withheld: 'not_confirmed' | 'balance_unpaid' | 'payment_unverified' | null
  reasons: string[]
  /** How "sent" is worked out, in a sentence. */
  rule: string
}

export interface GuestContext {
  conversation_id: string
  guest: {
    id: string
    name: string
    first_name: string | null
    initials: string
    language: string | null
    country_code: string | null
    /** The team's own notes; null when this person may not read guests. */
    notes: string | null
  } | null
  stay: {
    reservation_id: string
    status: string
    status_label: string
    property: { id: string; name: string } | null
    listing: { id: string; name: string } | null
    unit: { id: string; name: string } | null
    timezone: string
    check_in: { date: string; time: string; at: string }
    check_out: { date: string; time: string; at: string }
    nights: number
    guests: { adults: number | null; children: number | null; infants: number | null; pets: number | null; total: number | null }
    channel: string | null
    channel_label: string | null
    confirmation_code: string | null
    internal_code: string | null
  } | null
  /** Null without the permission to see bookings. */
  money: {
    currency: string | null
    total: Money | null
    payout: Money | null
    payout_basis: string | null
    balance_due: Money | null
  } | null
  change_requests: {
    pending: number
    latest: { id: string; received_at: string | null; current: StaySnapshot; requested: StaySnapshot } | null
  } | null
  arrival: ArrivalStatus | null
  attention: AttentionReason[]
  can: { view_bookings: boolean; view_guest: boolean; edit_notes: boolean }
}

export function guestContextQuery(conversationId: string | null, enabled = true) {
  return queryOptions({
    queryKey: ['guest-context', conversationId],
    queryFn: () => api.get<{ data: GuestContext }>(`conversations/${conversationId}/context`),
    enabled: enabled && conversationId !== null,
    retry: false,
    staleTime: 30_000,
  })
}

/** The guest's internal notes, through the guest record's own update. */
export function saveGuestNotes(guestId: string, notes: string) {
  return api.patch(`guests/${guestId}`, { notes: notes.trim() === '' ? null : notes })
}

export interface ExtraNightOffer {
  kind: 'extra_night'
  side: 'before' | 'after'
  dates: string[]
  nights: number
  new_check_in: string
  new_check_out: string
  usual: Money
  price: Money
  discount_percent: number
  discount_applied_percent: number
  floor_held: boolean
  needs_price: false
  text: string
  price_note: string
}

export interface TimeOffer {
  kind: 'late_checkout' | 'early_check_in'
  date: string
  usual_time: string
  price: Money | null
  product: { id: string; name: string } | null
  needs_price: boolean
  text: string
  price_note: string
}

export type StayOffer = ExtraNightOffer | TimeOffer

export interface StayUpsells {
  reservation_id: string | null
  language: string
  discount_percent: number
  offers: StayOffer[]
  none_because: string | null
  can_change_discount: boolean
  property_id: string | null
}

export function stayUpsellsQuery(conversationId: string | null, language: string, enabled = true) {
  return queryOptions({
    queryKey: ['stay-upsells', conversationId, language],
    queryFn: () =>
      api.get<{ data: StayUpsells }>(`conversations/${conversationId}/upsells?language=${encodeURIComponent(language)}`),
    enabled: enabled && conversationId !== null,
    retry: false,
    staleTime: 60_000,
  })
}

export function saveGapNightDiscount(propertyId: string, percent: number) {
  return api.patch<{ data: { gap_night_discount_percent: number } }>(`properties/${propertyId}/gap-night-discount`, {
    gap_night_discount_percent: percent,
  })
}
