import { useState } from 'react'
import { createPortal } from 'react-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CalendarClock, X } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { AlterationRequest } from '@/api/types'
import { Chip } from '@/components/Chip'
import { useAuth } from '@/lib/auth'
import { formatMoment } from '@/lib/datetime'
import { formatMoney } from '@/lib/format'
import { signedDifference, stayText } from '@/lib/adjustment'
import { toast } from '@/lib/toast'

/**
 * A guest's own requests to change their booking, as Channex relayed them.
 *
 * Accept and Decline each ask first, then call Channex, which answers the
 * guest on Airbnb. Nothing is answered without a person: a request stays
 * pending until somebody confirms, and stays pending if Channex refuses the
 * answer, with Channex's reason on it.
 *
 * In a thread only pending requests are shown; on the booking, every one.
 */
export function AlterationRequests({ reservationId, variant = 'full' }: { reservationId: string; variant?: 'thread' | 'full' }) {
  const { can } = useAuth()
  const queryClient = useQueryClient()
  const [confirming, setConfirming] = useState<{ request: AlterationRequest; accept: boolean } | null>(null)

  const query = useQuery({
    queryKey: ['alteration-requests', reservationId],
    queryFn: () => api.get<{ data: AlterationRequest[] }>(`reservations/${reservationId}/alteration-requests`),
  })

  const resolve = useMutation({
    mutationFn: ({ request, accept }: { request: AlterationRequest; accept: boolean }) =>
      api.post<{ data: AlterationRequest }>(`reservations/${reservationId}/alteration-requests/${request.id}/resolve`, {
        decision: accept ? 'accept' : 'decline',
        confirm: true,
      }),
    onSuccess: (_answer, { accept }) => {
      setConfirming(null)
      toast(accept ? 'Change request accepted' : 'Change request declined', {
        body: 'Channex took the answer; Airbnb tells the guest.',
      })
    },
    onError: (error) => {
      toast(error instanceof ApiError ? error.message : 'The answer could not be sent.', { tone: 'error' })
    },
    onSettled: () => {
      void queryClient.invalidateQueries({ queryKey: ['alteration-requests', reservationId] })
      void queryClient.invalidateQueries({ queryKey: ['reservation-adjustments', reservationId] })
      void queryClient.invalidateQueries({ queryKey: ['reservation-history', reservationId] })
    },
  })

  // A thread is about the conversation: a request that cannot be read is
  // left to the booking's screen rather than shown as a broken box here.
  if (query.data === undefined) return null

  const requests = variant === 'thread' ? query.data.data.filter((request) => request.is_pending) : query.data.data
  if (requests.length === 0) return null

  const canAnswer = can('reservations.update') && can('messages.send')

  return (
    <div className="stack alteration-list" aria-label="The guest's change requests">
      {requests.map((request) => (
        <div
          key={request.id}
          className={`notice ${request.is_pending ? 'notice--warning' : 'notice--info'} alteration`}
          role="region"
          aria-label="Guest's change request"
        >
          <CalendarClock size={16} aria-hidden />
          <div className="stack alteration__body">
            <div className="row row--between wrap">
              <strong>The guest asked to change this booking</strong>
              <Chip label={request.status_label} colour={request.is_pending ? 'amber' : request.status === 'accepted' ? 'emerald' : 'slate'} />
            </div>
            <div className="small faint">
              Received {formatMoment(request.received_at)}
              {request.is_history && ' · from before go-live, kept as history'}
            </div>

            <dl className="alteration__compare">
              <dt>Booked</dt>
              <dd>{stayText(request.current)}</dd>
              <dt>Asked for</dt>
              <dd className="strong">{stayText(request.requested)}</dd>
              {request.difference !== null && (
                <>
                  <dt>Difference</dt>
                  <dd>{signedDifference(request.difference, formatMoney)}</dd>
                </>
              )}
            </dl>

            {request.last_error !== null && request.is_pending && (
              <div className="notice notice--error small" role="alert">
                Channex did not take the last answer, so the request is still waiting: {request.last_error}
              </div>
            )}

            {request.is_pending && request.can_resolve && canAnswer && (
              <div className="row">
                <button type="button" className="btn btn--sm btn--primary" onClick={() => { resolve.reset(); setConfirming({ request, accept: true }) }}>
                  Accept
                </button>
                <button type="button" className="btn btn--sm btn--danger" onClick={() => { resolve.reset(); setConfirming({ request, accept: false }) }}>
                  Decline
                </button>
              </div>
            )}
            {request.is_pending && request.can_resolve && !canAnswer && (
              <div className="small faint">Answering takes the permissions to change bookings and to message guests.</div>
            )}
            {request.is_pending && !request.can_resolve && request.cannot_resolve_reason !== null && (
              <div className="small faint">{request.cannot_resolve_reason}</div>
            )}
            {!request.is_pending && (
              <div className="small faint">
                {request.resolution_source === 'channel'
                  ? 'Answered on Airbnb or in Channex.'
                  : `Answered${request.resolved_by !== null ? ` by ${request.resolved_by}` : ''} ${formatMoment(request.resolved_at)}.`}
              </div>
            )}
            {request.is_pending && (
              <div className="small faint">Answering here answers the guest on Airbnb. Nothing is answered automatically.</div>
            )}
          </div>
        </div>
      ))}

      {confirming !== null &&
        createPortal(
          <div className="dialog-backdrop" role="presentation" onClick={() => setConfirming(null)}>
            <div
              className="dialog"
              role="dialog"
              aria-modal="true"
              aria-label={confirming.accept ? 'Accept the change request?' : 'Decline the change request?'}
              onClick={(event) => event.stopPropagation()}
            >
              <header className="dialog__header row row--between">
                <h2>{confirming.accept ? 'Accept the change request?' : 'Decline the change request?'}</h2>
                <button type="button" className="btn btn--ghost btn--sm" onClick={() => setConfirming(null)} aria-label="Close">
                  <X size={16} aria-hidden />
                </button>
              </header>
              <div className="dialog__body stack">
                <p>
                  {confirming.accept
                    ? `The booking changes to ${stayText(confirming.request.requested)}. Channex tells Airbnb, and Airbnb tells the guest.`
                    : 'The booking stays as it is. Channex tells Airbnb, and Airbnb tells the guest.'}
                </p>
                <p className="small faint">This cannot be undone from Habitat.</p>
                {resolve.error !== null && (
                  <div className="notice notice--error" role="alert">
                    {resolve.error instanceof ApiError ? resolve.error.message : 'The answer could not be sent.'}
                  </div>
                )}
                <div className="row">
                  <button
                    type="button"
                    className={`btn ${confirming.accept ? 'btn--primary' : 'btn--danger'}`}
                    disabled={resolve.isPending}
                    onClick={() => resolve.mutate(confirming)}
                  >
                    {confirming.accept ? 'Accept change request' : 'Decline change request'}
                  </button>
                  <button type="button" className="btn" onClick={() => setConfirming(null)}>
                    Cancel
                  </button>
                </div>
              </div>
            </div>
          </div>,
          document.body,
        )}
    </div>
  )
}
