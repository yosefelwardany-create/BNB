/**
 * Choosing when a message goes, and templates that go at a point of a stay.
 *
 * The server works every rule out on the property's clock; these types carry
 * its answer, so the picker shows the moment the scheduler will use.
 */

export type ScheduleAnchor = 'now' | 'check_in' | 'check_out' | 'absolute'

/** "Two days before check-in at 10:00". */
export interface ScheduleTimingRule {
  anchor: ScheduleAnchor
  offset_minutes: number
  time: string | null
  /** For a fixed date: a wall time on the property's clock, "2026-12-31 10:00". */
  at: string | null
}

export interface ScheduleOption {
  key: string
  label: string
  timing: ScheduleTimingRule
  description: string
  send_at: string | null
  /** Why it cannot be used for this thread, if it cannot. */
  unavailable: string | null
}

export interface ScheduleOptions {
  data: ScheduleOption[]
  meta: { timezone: string; check_in: string | null; check_out: string | null }
}

export interface SchedulePreview {
  send_at: string
  label: string | null
  timezone: string
}

/** What the composer sends with the message: a rule, or an exact moment. */
export type ScheduleChoice =
  | { kind: 'timing'; timing: ScheduleTimingRule; key?: string }
  | { kind: 'exact'; sendAt: string }

export interface ScheduledTemplateActivation {
  property: { id: string; name: string | null }
  activated_by: { id: string; name: string } | null
  activated_at: string | null
}

export interface ScheduledTemplate {
  id: string
  name: string
  body: string
  property: { id: string; name: string; timezone: string | null } | null
  timing: ScheduleTimingRule | null
  timing_label: string | null
  activations: ScheduledTemplateActivation[]
  /** Messages it queued that have not gone yet. */
  waiting: number
  updated_at: string | null
}

export interface ScheduledTemplatePreview {
  will_queue: number
  skipped: { already_queued: number; history: number; time_passed: number; no_conversation: number }
  timing_label: string | null
  sample: {
    reservation_id: string
    conversation_id: string
    guest_first_name: string | null
    property_name: string | null
    check_in: string | null
    check_out: string | null
    send_at: string | null
    timezone: string | null
    body: string
  }[]
}

/** The payload a scheduled message is created or moved with. */
export function choicePayload(choice: ScheduleChoice): { timing: ScheduleTimingRule } | { send_at: string } {
  return choice.kind === 'timing' ? { timing: choice.timing } : { send_at: choice.sendAt }
}
