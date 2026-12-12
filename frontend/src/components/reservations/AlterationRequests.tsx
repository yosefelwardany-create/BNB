import { useQuery } from '@tanstack/react-query'
import { api } from '@/api/client'
import type { ChangeRequest } from '@/api/changeRequests'
import { ChangeRequestCard } from '@/components/changeRequests/ChangeRequestCard'
import { ChangeRequestHistory } from '@/components/changeRequests/ChangeRequestHistory'
import { LogChangeRequest } from '@/components/changeRequests/LogChangeRequest'
import { useAuth } from '@/lib/auth'

/**
 * Requests to change a booking: the guest's own on Airbnb, as Channex relayed
 * them, and the ones staff logged from a thread.
 *
 * In a thread, each waiting request is one folded card (a line, Accept,
 * Decline, Details), so the conversation keeps its room, and one accepted on
 * Airbnb stays, without buttons, until Airbnb's updated booking arrives; a
 * request from before go-live is history and never shown there. On the
 * booking, waiting requests open, the answered ones as a line each, and "Log
 * a change request".
 *
 * Nothing is answered without a person: every answer asks first. See
 * {@link ChangeRequestCard} for how each is answered.
 */
export function AlterationRequests({
  reservationId,
  variant = 'full',
  booking,
  conversationId,
}: {
  reservationId: string
  variant?: 'thread' | 'full'
  /** The booking as it is, for "Log a change request" to start from. */
  booking?: { check_in: string; check_out: string; guests: number; currency: string } | null
  conversationId?: string | null
}) {
  const { can } = useAuth()

  const query = useQuery({
    queryKey: ['alteration-requests', reservationId],
    queryFn: () => api.get<{ data: ChangeRequest[] }>(`reservations/${reservationId}/alteration-requests`),
  })

  const canAnswer = can('reservations.update') && can('messages.send')
  const canLog = can('reservations.view') && can('messages.view')

  // A thread is about the conversation: requests that cannot be read are
  // left to the booking's screen rather than shown as a broken box here.
  if (query.data === undefined) {
    return variant === 'full' && canLog && query.isError ? (
      <section className="adjust__section change-requests" aria-label="Change requests">
        <h3>Change requests</h3>
        <LogChangeRequest reservationId={reservationId} conversationId={conversationId} booking={booking} />
      </section>
    ) : null
  }

  const requests = query.data.data
  const waiting = requests.filter((request) => request.is_pending && !request.is_history)

  if (variant === 'thread') {
    // Accepted on Airbnb but not yet changed there: kept in sight, without
    // buttons, until Airbnb's updated booking arrives.
    const shown = requests.filter((request) => waiting.includes(request) || request.outcome.state === 'waiting_for_channel')
    if (shown.length === 0) return null

    return (
      <div className="stack change-requests change-requests--thread" aria-label="The guest's change requests">
        {shown.map((request) => (
          <ChangeRequestCard key={request.id} request={request} reservationId={reservationId} canAnswer={canAnswer} />
        ))}
      </div>
    )
  }

  const answered = requests.filter((request) => !waiting.includes(request))

  return (
    <section className="adjust__section change-requests" aria-label="Change requests">
      <h3>Change requests</h3>
      {waiting.map((request) => (
        <ChangeRequestCard key={request.id} request={request} reservationId={reservationId} canAnswer={canAnswer} folded={false} />
      ))}
      <ChangeRequestHistory requests={answered} />
      {waiting.length === 0 && answered.length === 0 && <p className="small faint">No change requests on this booking.</p>}
      {canLog && <LogChangeRequest reservationId={reservationId} conversationId={conversationId} booking={booking} />}
    </section>
  )
}
