import type { AlternativesResult, CancellationStanding, ConversationStay } from '@/api/inboxTools'
import type { ThreadTranslation } from '@/api/types'
import { money } from '@/test/fixtures'

/**
 * Inbox tools fixtures, shaped as `GET conversations/{id}/stay` and
 * `/alternatives` return them. Every name, code and link is made up.
 */
export function standing(overrides: Partial<CancellationStanding> = {}): CancellationStanding {
  return {
    status: 'known',
    evaluated_at: '2027-05-01T12:00:00+01:00',
    timezone: 'Europe/Lisbon',
    check_in_at: '2027-06-10T16:00:00+01:00',
    long_term: false,
    policy: { name: 'Firm', key: 'firm', source: 'channel', source_label: 'Sent by Airbnb with this booking', summary: null },
    estimate: true,
    estimate_note: 'Estimate — Airbnb decides the actual refund',
    message: null,
    stage: 'full',
    applies_now: true,
    refund: money(86000),
    refund_percent: 100,
    base: money(86000),
    tier: { label: 'Full refund up to 30 days before check-in', refund_percent: 100, days_before: null },
    next_change: { at: '2027-05-11T16:00:00+01:00', refund: money(46000), refund_percent: 53.5, tier_percent: 50 },
    paid: null,
    paid_note: null,
    explanation: null,
    days_before_arrival: 40,
    ...overrides,
  }
}

export function stayFixture(overrides: Partial<ConversationStay> = {}): ConversationStay {
  return {
    conversation_id: 'con_1',
    listing: { id: 'lst_1', name: 'Harbour House', title: 'Harbour House', property_id: 'prp_1', property_name: 'Harbour House' },
    booking_link: {
      listing_id: 'lst_1',
      url: 'https://www.airbnb.com/rooms/12345678',
      source: 'derived',
      custom_url: null,
      derived_url: 'https://www.airbnb.com/rooms/12345678',
      airbnb_listing_id: '12345678',
      derived_from: 'channel',
      with_dates_url: 'https://www.airbnb.com/rooms/12345678?check_in=2027-06-10&check_out=2027-06-14&adults=2',
      can_edit: true,
    },
    stay: { check_in: '2027-06-10', check_out: '2027-06-14', nights: 4, guests: 2, adults: 2 },
    reservation: {
      id: 'res_1',
      status: 'confirmed',
      status_label: 'Confirmed',
      is_enquiry: false,
      channel: 'airbnb',
      channel_label: 'Airbnb',
      confirmation_code: 'HMTEST1234',
      reference_label: 'Airbnb confirmation code',
      internal_code: 'T-TEST0001',
      timezone: 'Europe/Lisbon',
      check_in: { date: '2027-06-10', time: '16:00', at: '2027-06-10T16:00:00+01:00' },
      check_out: { date: '2027-06-14', time: '10:00', at: '2027-06-14T10:00:00+01:00' },
      nights: 4,
      guests: { adults: 2, children: 1, infants: 0, pets: 0, total: 3 },
      booked_at: '2027-04-01T09:30:00+00:00',
    },
    cancellation: standing(),
    requested: { checked: false, available: null, reasons: [], listing_id: 'lst_1' },
    ...overrides,
  }
}

export function threadTranslation(overrides: Partial<ThreadTranslation> = {}): ThreadTranslation {
  return {
    available: false,
    reason: null,
    target_language: null,
    target_language_name: null,
    guest_language: null,
    guest_language_name: null,
    pending: 0,
    enabled: false,
    account_enabled: false,
    chat_mode: null,
    model_available: true,
    model_reason: null,
    ...overrides,
  }
}

export function alternativesFixture(overrides: Partial<AlternativesResult> = {}): AlternativesResult {
  return {
    check_in: '2027-06-10',
    check_out: '2027-06-14',
    nights: 4,
    guests: 2,
    language: 'en',
    requested: { checked: true, available: false, reasons: ['The dates are not available.'], listing_id: 'lst_1' },
    alternatives: [
      {
        listing: { id: 'lst_2', name: 'Garden Loft', title: 'Garden Loft', max_occupancy: 4, bedrooms: 2 },
        property: { id: 'prp_2', name: 'Garden Loft', city: 'Porto' },
        same_property: false,
        photo_url: null,
        nights: 4,
        total: money(64000),
        nightly: money(15000),
        booking_link: {
          url: 'https://www.airbnb.com/rooms/87654321',
          source: 'custom',
          with_dates_url: 'https://www.airbnb.com/rooms/87654321?check_in=2027-06-10&check_out=2027-06-14&adults=2',
        },
        suggestion: {
          text: 'Garden Loft is available. The total for 4 nights comes to about EUR 640.',
          text_without_price: 'Garden Loft is available.',
        },
      },
    ],
    considered: 3,
    checked: 3,
    more_possible: false,
    price_note: 'Habitat’s price for these dates, with fees and taxes. Airbnb or another channel may show the guest a different total.',
    ...overrides,
  }
}
