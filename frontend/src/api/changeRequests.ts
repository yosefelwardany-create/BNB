import type { AlterationRequest, HeldDraft, Money } from '@/api/types'

/**
 * Change requests on a booking (round 8): what the server works out once for
 * the thread's card, the booking's list and the notification drawer.
 *
 * Every amount is money in the booking's own currency; nothing on screen adds
 * or converts amounts. Times are the property's clock ("13:00"), shown with
 * the property's zone named.
 */

export type ChangeKind =
  | 'date_change'
  | 'extension'
  | 'shorter_stay'
  | 'early_check_in'
  | 'late_check_out'
  | 'guest_count'
  | 'price'

export const CHANGE_KINDS: { value: ChangeKind; label: string }[] = [
  { value: 'extension', label: 'Extension' },
  { value: 'shorter_stay', label: 'Shorter stay' },
  { value: 'date_change', label: 'Date change' },
  { value: 'early_check_in', label: 'Early check-in' },
  { value: 'late_check_out', label: 'Late check-out' },
  { value: 'guest_count', label: 'Guest count' },
  { value: 'price', label: 'Price change' },
]

export interface ChangeStay {
  check_in: string | null
  check_out: string | null
  /** "15:00", on the property's clock. */
  check_in_time: string | null
  check_out_time: string | null
  nights: number | null
  guests: number | null
}

/** Where a figure came from: the channel's own, typed by a person, estimated here, or as booked. */
export type FigureSource = 'channel' | 'staff' | 'estimated' | 'unchanged'

export interface ChangeFigures {
  current: Money | null
  requested: Money | null
  delta: Money | null
  direction: 'adds' | 'takes_off' | 'none' | null
  source: FigureSource | null
  basis: string | null
}

export interface ChangeSummary {
  kind: ChangeKind
  kind_label: string
  origin: 'channex' | 'staff'
  currency: string
  timezone: string | null
  current: ChangeStay
  requested: ChangeStay
  nights_change: number | null
  guests_change: number | null
  total: ChangeFigures
  payout: ChangeFigures
  guest_note: string | null
}

/** Who may decide it, and how: on Airbnb through Channex, here, or on the channel by hand. */
export interface ChangeDecision {
  route: 'channex' | 'habitat' | 'manual' | 'none'
  channel: string
  can_accept: boolean
  can_decline: boolean
  can_mark_handled: boolean
  accept_label: string | null
  explanation: string
  /** Said plainly where Habitat cannot change the booking. */
  unsupported: string | null
  airbnb_url: string | null
}

export interface ChangeConflict {
  type: 'arrival' | 'stay' | 'block' | 'late_check_out' | 'early_check_in' | 'same_day_departure' | 'same_day_arrival'
  guest: string | null
  reservation_id: string | null
  date: string
  at?: string
  gap_minutes?: number
  needed_minutes?: number
  too_short?: boolean
  message: string
}

export interface TurnoverTask {
  id: string
  reference: string | null
  title: string
  status: string
  status_label: string
  priority: string
  assignee: string | null
  assigned: boolean
  started: boolean
  scheduled_start: string | null
  scheduled_end: string | null
  due_at: string | null
  estimated_minutes: number | null
}

export interface ChangeConflicts {
  timezone: string
  arrival_at: string
  departure_at: string
  arrival_moved: boolean
  departure_moved: boolean
  blocking: ChangeConflict[]
  warnings: ChangeConflict[]
  turnover: TurnoverTask | null
  turnover_before: TurnoverTask | null
}

export interface ChangeOutcome {
  state: 'pending' | 'applied' | 'waiting_for_channel' | 'declined' | 'handled' | 'closed'
  text: string
  turnover: {
    rescheduled?: string[]
    flagged?: { task_id: string; reference: string | null; too_short: boolean; window_minutes: number; needed_minutes: number; priority: string; told: number }[]
    error?: string
  } | null
}

/** A change request with everything its card needs. */
export type ChangeRequest = AlterationRequest

/** What the notification drawer can do about one notification, as things stand now. */
export type NotificationAction =
  | { kind: 'none' }
  | { kind: 'gone' | 'unavailable'; message: string }
  | {
      kind: 'change_request'
      reservation_id: string
      conversation_id: string | null
      can_answer: boolean
      request: ChangeRequest
    }
  | {
      kind: 'held_draft'
      conversation_id: string
      guest: string | null
      timezone: string | null
      can_send: boolean
      note_id: string | null
      draft: HeldDraft | null
      message: string | null
    }
