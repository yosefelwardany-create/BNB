import type { AttentionReason } from '@/api/types'
import { formatMoment } from '@/lib/datetime'
import { TOPIC_COLOURS } from './topics'

/**
 * Why a thread is in the "Needs attention" queue, as pills: "Needs help",
 * "Complaint", "Change request", "Arrives today · no code sent", and how
 * long a guest has waited ("Waiting 42 min", red past an hour).
 *
 * Drawn from the reasons the server worked out with the list (or with the
 * thread's context), in the queue's own order of urgency.
 */
export function AttentionPills({
  reasons,
  timeZone,
  className,
}: {
  reasons: AttentionReason[] | null | undefined
  timeZone?: string | null
  className?: string
}) {
  if (reasons == null || reasons.length === 0) return null

  return (
    <span className={['attention-pills', className].filter(Boolean).join(' ')} role="group" aria-label="Why it needs attention">
      {sorted(reasons).map((reason) => (
        <span
          key={reason.key}
          className={`chip chip--${colourOf(reason)} attention-pill attention-pill--${reason.key}`}
          title={titleOf(reason, timeZone)}
        >
          {labelOf(reason)}
        </span>
      ))}
    </span>
  )
}

/** The queue's order: a person needed, then a change, an arrival, a wait. */
const ORDER: AttentionReason['key'][] = ['needs_help', 'complaint', 'money_claim', 'review_risk', 'pending_change', 'arrival', 'waiting']

function sorted(reasons: AttentionReason[]): AttentionReason[] {
  return [...reasons].sort((a, b) => ORDER.indexOf(a.key) - ORDER.indexOf(b.key))
}

/** Past an hour a wait is late: red. */
const LATE_AFTER_MINUTES = 60

function labelOf(reason: AttentionReason): string {
  if (reason.key === 'waiting') {
    return reason.minutes === undefined ? 'Waiting' : `Waiting ${waited(reason.minutes)}`
  }

  return reason.label
}

function colourOf(reason: AttentionReason): string {
  switch (reason.key) {
    case 'needs_help':
      return 'rose'
    case 'complaint':
    case 'money_claim':
    case 'review_risk':
      return TOPIC_COLOURS[reason.key] ?? 'rose'
    case 'pending_change':
      return 'sky'
    case 'arrival':
      return 'amber'
    case 'waiting':
      return (reason.minutes ?? 0) > LATE_AFTER_MINUTES ? 'rose' : 'amber'
    default:
      return 'slate'
  }
}

function titleOf(reason: AttentionReason, timeZone: string | null | undefined): string {
  const since = reason.since === undefined ? '' : ` since ${formatMoment(reason.since, { timeZone: timeZone ?? undefined })}`

  switch (reason.key) {
    case 'waiting':
      return `The guest has waited for a reply${since}.`
    case 'needs_help':
      return `The agent handed this to a person${since}.`
    case 'pending_change':
      return 'The guest asked to change the booking and nobody has answered yet.'
    case 'arrival':
      return 'The guest arrives today and no message with the door code or arrival instructions has gone to them.'
    default:
      return `${reason.label}: the guest is waiting for a reply.`
  }
}

/** "42 min", "1 h 5 min", "3 h", "2 d". */
function waited(minutes: number): string {
  const total = Math.max(0, Math.round(minutes))
  if (total < 60) return `${total} min`
  if (total < 60 * 24) {
    const hours = Math.floor(total / 60)
    const rest = total % 60
    return rest === 0 || hours >= 6 ? `${hours} h` : `${hours} h ${rest} min`
  }

  return `${Math.floor(total / (60 * 24))} d`
}
