import type { ChangeRequest } from '@/api/changeRequests'
import { alterationRequest, money } from '@/test/fixtures'

/**
 * Change requests as the server sends them (round 8). Every name is made up.
 * The default `alterationRequest()` is an Airbnb extension through Channex;
 * these are the other two ways a request is answered.
 */

/** A late check-out on a booking Habitat owns: accepted here, at once. */
export function habitatLateCheckOut(overrides: Partial<ChangeRequest> = {}): ChangeRequest {
  const base = alterationRequest()

  return alterationRequest({
    id: 'alt_2',
    origin: 'staff',
    received_at: '2027-02-28T09:00:00+00:00',
    created_by: 'Sam Staffer',
    current: { check_in: '2027-03-01', check_out: '2027-03-05', nights: 4, guests: 2, total: money(45000), nightly_rate: money(10000) },
    requested: { check_in: '2027-03-01', check_out: '2027-03-05', nights: 4, guests: 2, total: money(45000), nightly_rate: money(10000) },
    difference: money(0),
    can_resolve: false,
    summary: {
      ...base.summary,
      kind: 'late_check_out',
      kind_label: 'Late check-out',
      origin: 'staff',
      requested: { ...base.summary.current, check_out_time: '13:00' },
      nights_change: 0,
      guests_change: 0,
      total: {
        current: money(45000),
        requested: money(45000),
        delta: money(0),
        direction: 'none',
        source: 'unchanged',
        basis: 'The price stays as booked.',
      },
      payout: { current: null, requested: null, delta: null, direction: null, source: null, basis: 'No payout is stored for this booking.' },
      guest_note: 'Our flight leaves late; could we keep the flat until one?',
    },
    decision: {
      route: 'habitat',
      channel: 'Habitat',
      can_accept: true,
      can_decline: true,
      can_mark_handled: false,
      accept_label: 'Accept & apply',
      explanation: "This booking is Habitat's own: accepting changes it here, at once. Nothing is sent to the guest.",
      unsupported: null,
      airbnb_url: null,
    },
    conflicts: {
      ...base.conflicts!,
      departure_at: '2027-03-05T13:00:00+00:00',
      departure_moved: true,
      warnings: [
        {
          type: 'same_day_departure',
          guest: 'Jordan',
          reservation_id: 'res_9',
          date: '2027-03-05',
          at: '2027-03-05T14:00:00+00:00',
          gap_minutes: 60,
          needed_minutes: 120,
          too_short: true,
          message: 'Jordan arrives at 14:00 the same day, 1 h after the new departure.',
        },
      ],
      turnover: {
        id: 'task_1',
        reference: 'T-0042',
        title: 'Turnover clean',
        status: 'assigned',
        status_label: 'Assigned',
        priority: 'normal',
        assignee: 'Robin Cleaner',
        assigned: true,
        started: false,
        scheduled_start: '2027-03-05T11:00:00+00:00',
        scheduled_end: '2027-03-05T13:00:00+00:00',
        due_at: '2027-03-05T14:00:00+00:00',
        estimated_minutes: 120,
      },
    },
    ...overrides,
  })
}

/** One more guest on a Hostex booking: only Hostex can change it. */
export function hostexGuestCount(overrides: Partial<ChangeRequest> = {}): ChangeRequest {
  const base = alterationRequest()
  const unsupported =
    'Habitat cannot change this booking on Booking.com (through Hostex). Change it on Booking.com (through Hostex); Habitat picks up the updated booking. Then mark this request as handled.'

  return alterationRequest({
    id: 'alt_3',
    origin: 'staff',
    can_resolve: false,
    cannot_resolve_reason: unsupported,
    summary: {
      ...base.summary,
      kind: 'guest_count',
      kind_label: 'Guest count',
      origin: 'staff',
      requested: { ...base.summary.current, guests: 3 },
      nights_change: 0,
      guests_change: 1,
      total: { current: money(60000), requested: money(60000), delta: money(0), direction: 'none', source: 'unchanged', basis: 'The price stays as booked.' },
      payout: { current: null, requested: null, delta: null, direction: null, source: null, basis: null },
    },
    decision: {
      route: 'manual',
      channel: 'Booking.com (through Hostex)',
      can_accept: false,
      can_decline: true,
      can_mark_handled: true,
      accept_label: null,
      explanation: 'Marking it as handled records the decision. It changes nothing on the channel.',
      unsupported,
      airbnb_url: null,
    },
    conflicts: { ...base.conflicts!, departure_moved: false },
    ...overrides,
  })
}
