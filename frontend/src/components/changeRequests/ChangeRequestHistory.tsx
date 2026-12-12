import type { ChangeRequest } from '@/api/changeRequests'
import { formatMoment } from '@/lib/datetime'
import { summaryLine } from './summaryText'

/**
 * Answered change requests on the booking, one line each: what was asked and
 * how it ended ("Accepted by Quinn Staffer and applied to the booking.").
 */
export function ChangeRequestHistory({ requests }: { requests: ChangeRequest[] }) {
  if (requests.length === 0) return null

  return (
    <ul className="change-history" aria-label="Earlier change requests">
      {requests.map((request) => (
        <li key={request.id} className="change-history__item small">
          <span className="change-history__what">{summaryLine(request.summary)}</span>
          <span className="faint">
            {' — '}
            {request.outcome.text}
            {request.resolved_at !== null && ` ${formatMoment(request.resolved_at)}`}
          </span>
        </li>
      ))}
    </ul>
  )
}
