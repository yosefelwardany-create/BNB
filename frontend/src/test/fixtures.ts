import type {
  AdjustmentOverview,
  AlterationRequest,
  Conversation,
  MeResponse,
  Message,
  Money,
  Payment,
  ReservationAdjustment,
  ReservationHistory,
} from '@/api/types'

/**
 * Response fixtures.
 *
 * Shaped exactly as the API resources shape them, because a fixture that has
 * drifted from the server is a test asserting against fiction. Where a field
 * is a flag this product treats as load-bearing — `is_simulated`,
 * `is_collected_by_us`, `delivery.simulated` — the default is the *honest* one
 * so a test has to opt in to the reassuring case.
 */

export function money(amount: number, currency = 'EUR'): Money {
  return {
    amount,
    currency,
    formatted: (amount / 100).toFixed(2),
  }
}

export function session(overrides: Partial<MeResponse> = {}): MeResponse {
  return {
    user: {
      id: 'usr_1',
      first_name: 'Ana',
      last_name: 'Ferreira',
      name: 'Ana Ferreira',
      email: 'ana@habitat.test',
      phone: null,
      timezone: 'Europe/Lisbon',
      locale: 'en',
      status: 'active',
      email_verified: true,
      mfa_enabled: false,
      last_login_at: null,
    },
    organization: {
      id: 'org_1',
      name: 'Demo Hospitality Group',
      slug: 'demo-hospitality-group',
      status: 'active',
      base_currency: 'EUR',
      timezone: 'Europe/Lisbon',
      locale: 'en',
      branding: null,
    },
    membership: {
      id: 'mem_1',
      job_title: 'Operations manager',
      default_portal: 'admin',
      restricted_to_properties: false,
      roles: [{ id: 'rol_1', slug: 'manager', name: 'Manager' }],
    },
    permissions: [],
    is_platform_admin: false,
    restricted_property_ids: null,
    organizations: [
      {
        id: 'org_1',
        name: 'Demo Hospitality Group',
        slug: 'demo-hospitality-group',
        status: 'active',
        base_currency: 'EUR',
        timezone: 'Europe/Lisbon',
        default_portal: 'admin',
      },
    ],
    ...overrides,
  }
}

export function payment(overrides: Partial<Payment> = {}): Payment {
  return {
    id: 'pay_1',
    reference: 'PAY-0001',
    kind: 'charge',
    kind_label: 'Charge',
    status: 'captured',
    status_label: 'Captured',
    status_colour: 'emerald',
    amount: money(45000),
    captured_amount: money(45000),
    refunded_amount: money(0),
    refundable_amount: money(45000),
    capturable_amount: money(0),
    currency: 'EUR',
    method: 'card',
    provider: 'mock',
    is_simulated: true,
    is_collected_by_us: true,
    instrument_brand: 'Visa',
    instrument_last4: '4242',
    reservation_id: 'res_1',
    created_at: '2025-06-01T10:00:00+00:00',
    ...overrides,
  }
}

export function message(overrides: Partial<Message> = {}): Message {
  return {
    id: 'msg_1',
    conversation_id: 'con_1',
    body: 'Your keys are in the lockbox by the door.',
    body_html: null,
    preview: 'Your keys are in the lockbox…',
    direction: 'outbound',
    author_type: 'user',
    author_name: 'Ana Ferreira',
    transport: 'email',
    channel: null,
    status: 'sent',
    is_internal_note: false,
    is_ai_generated: false,
    template_id: null,
    automation_rule_id: null,
    sent_at: '2025-06-01T10:05:00+00:00',
    delivered_at: null,
    failed_at: null,
    failure_reason: null,
    delivery: {
      transport: 'log',
      simulated: true,
      reason: 'No mail transport is configured; the message was written to the log.',
      fallback_from: null,
    },
    created_at: '2025-06-01T10:05:00+00:00',
    ...overrides,
  }
}

export function conversation(overrides: Partial<Conversation> = {}): Conversation {
  return {
    id: 'con_1',
    subject: 'Arrival on Friday',
    title: 'Marta Silva — Arrival on Friday',
    status: 'open',
    priority: null,
    channel: 'direct',
    participant_type: 'guest',
    guest_id: 'gst_1',
    reservation_id: 'res_1',
    property_id: 'prp_1',
    assigned_to_id: null,
    assignee: null,
    last_message_at: '2025-06-01T10:05:00+00:00',
    last_message_preview: 'Your keys are in the lockbox…',
    last_message_direction: 'outbound',
    unread_count: 0,
    messages_count: 1,
    is_awaiting_reply: false,
    minutes_waiting: null,
    first_response_minutes: 12,
    ...overrides,
  }
}

/**
 * A booking's adjustment screen: an Airbnb booking through Channex, four
 * nights at €150.00, €600.00 in all, of which Airbnb pays out €510.00. The
 * guest and the code are made up.
 */
export function adjustmentOverview(overrides: Partial<AdjustmentOverview> = {}): AdjustmentOverview {
  return {
    reservation: {
      id: 'res_1',
      reference: 'HMFAKE7Q2X',
      status: 'confirmed',
      check_in: '2027-03-01',
      check_out: '2027-03-05',
      guests: 2,
      guest_name: 'Rowan Testperson',
      can_adjust: true,
    },
    booked: {
      currency: 'EUR',
      exponent: 2,
      nights: 4,
      total: money(60000),
      accommodation: money(60000),
      cleaning: money(0),
      other_fees: money(0),
      taxes: money(0),
      extras: money(0),
      nightly_rate: money(15000),
      basis: 'nights',
      formula: '600.00 ÷ 4 nights = 150.00',
      payout: money(51000),
      payout_basis: 'Airbnb payout from the latest Channex revision: its total less the OTA commission.',
    },
    channel: {
      source: 'channex',
      booking_channel: 'airbnb',
      supported: true,
      notice: 'Airbnb sends the change request to the guest; Habitat cannot place it for you.',
      airbnb_url: 'https://www.airbnb.com/hosting/reservations/details/HMFAKE7Q2X',
      airbnb_url_missing: null,
      can_message_guest: true,
      message_unsupported_reason: null,
      can_resolve_alterations: true,
      conversation_id: 'con_1',
    },
    adjustments: [],
    alteration_requests: [],
    ...overrides,
  }
}

export function reservationAdjustment(overrides: Partial<ReservationAdjustment> = {}): ReservationAdjustment {
  return {
    id: 'adj_1',
    reservation_id: 'res_1',
    status: 'proposed',
    status_label: 'Proposed',
    is_open: true,
    before: { check_in: '2027-03-01', check_out: '2027-03-05', nights: 4, guests: 2, total: money(60000), nightly_rate: money(15000) },
    proposed: { check_in: '2027-03-01', check_out: '2027-03-06', nights: 5, guests: 2, total: money(75000), nightly_rate: money(15000) },
    difference: money(15000),
    extras: money(0),
    price_basis: 'kept_rate',
    formula: '150.00 × 5 nights = 750.00',
    note: null,
    created_by: 'Ana Ferreira',
    notified_at: null,
    notified_by: null,
    message_id: null,
    conversation_id: null,
    resolved_at: null,
    resolved_by: null,
    applied_by_revision: null,
    last_error: null,
    courtesy_message: 'Hello Rowan,\n\nWe are sending you a change request through Airbnb for your stay.',
    copy_text: 'Reservation: HMFAKE7Q2X\nCheck-in: 2027-03-01\nCheck-out: 2027-03-06\nNights: 5\nNew total: 750.00 EUR',
    created_at: '2027-02-01T10:00:00+00:00',
    ...overrides,
  }
}

/** A guest asking for two more nights and a third guest. */
export function alterationRequest(overrides: Partial<AlterationRequest> = {}): AlterationRequest {
  return {
    id: 'alt_1',
    reservation_id: 'res_1',
    conversation_id: 'con_1',
    status: 'pending',
    status_label: 'Waiting for an answer',
    is_pending: true,
    is_history: false,
    received_at: '2027-02-02T09:30:00+00:00',
    current: { check_in: '2027-03-01', check_out: '2027-03-05', nights: 4, guests: 2, total: money(60000), nightly_rate: null },
    requested: { check_in: '2027-03-01', check_out: '2027-03-07', nights: 6, guests: 3, total: money(90000), nightly_rate: money(15000) },
    difference: money(30000),
    can_resolve: true,
    cannot_resolve_reason: null,
    resolved_at: null,
    resolved_by: null,
    resolution_source: null,
    last_error: null,
    // An Airbnb extension through Channex, with Airbnb's own figures.
    origin: 'channex',
    summary: {
      kind: 'extension',
      kind_label: 'Extension',
      origin: 'channex',
      currency: 'EUR',
      timezone: 'Europe/Lisbon',
      current: { check_in: '2027-03-01', check_out: '2027-03-05', check_in_time: '15:00', check_out_time: '11:00', nights: 4, guests: 2 },
      requested: { check_in: '2027-03-01', check_out: '2027-03-07', check_in_time: '15:00', check_out_time: '11:00', nights: 6, guests: 3 },
      nights_change: 2,
      guests_change: 1,
      total: {
        current: money(60000),
        requested: money(90000),
        delta: money(30000),
        direction: 'adds',
        source: 'channel',
        basis: "Airbnb's own figures, from the change request.",
      },
      payout: {
        current: null,
        requested: money(81000),
        delta: null,
        direction: null,
        source: 'channel',
        basis: "Airbnb's payout for the changed booking: its total less the commission.",
      },
      guest_note: null,
    },
    decision: {
      route: 'channex',
      channel: 'Airbnb',
      can_accept: true,
      can_decline: true,
      can_mark_handled: false,
      accept_label: 'Accept on Airbnb',
      explanation: 'Answering here answers the guest on Airbnb, through Channex. Airbnb changes the booking and Habitat picks up the updated booking.',
      unsupported: null,
      airbnb_url: null,
    },
    conflicts: {
      timezone: 'Europe/Lisbon',
      arrival_at: '2027-03-01T15:00:00+00:00',
      departure_at: '2027-03-07T11:00:00+00:00',
      arrival_moved: false,
      departure_moved: true,
      blocking: [],
      warnings: [],
      turnover: null,
      turnover_before: null,
    },
    outcome: { state: 'pending', text: 'Waiting for an answer.', turnover: null },
    created_by: null,
    applied_at: null,
    channel_answer: null,
    ...overrides,
  }
}

export function reservationHistory(overrides: Partial<ReservationHistory> = {}): ReservationHistory {
  return {
    data: [
      {
        id: 'rev_1',
        type: 'revision',
        kind: 'booked',
        label: 'Booked',
        source: 'channex',
        changed_at: '2027-01-10T08:00:00+00:00',
        changed_by: 'Booked on Airbnb, through Channex',
        old: null,
        new: { check_in: '2027-03-01', check_out: '2027-03-05', nights: 4, guests: 2, total: money(60000), nightly_rate: money(15000) },
        nightly_basis: 'The nightly prices Channex sent, added up and divided by the nights.',
        payout: money(51000),
        adjustment_id: null,
        alteration_request_id: null,
      },
    ],
    meta: { backfill: { status: 'read', message: null, added: 1 } },
    ...overrides,
  }
}
