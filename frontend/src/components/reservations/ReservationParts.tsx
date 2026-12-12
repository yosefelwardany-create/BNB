import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { api } from '@/api/client'
import type { Reservation } from '@/api/types'
import { HostexReservationDetails } from '@/components/HostexDetails'
import { FeesAndClaimsButton } from '@/components/reservations/ReservationCharges'
import { formatDateTime, formatMoney } from '@/lib/format'

/**
 * The pieces of a booking that the table's row and the card both show, so the
 * two layouts say the same thing and offer the same actions.
 */

/** A stay no longer to be moved: gone, never came, or already left. */
const STAYS_OVER = ['cancelled', 'no_show', 'checked_out']

/** The name a booking is called by in a button's label. */
function who(reservation: Reservation): string {
  return reservation.guest?.display_name ?? reservation.confirmation_code
}

/** The channel's reference where there is one, with what kind of reference it is. */
export function BookingReference({ reservation }: { reservation: Reservation }) {
  return (
    <>
      <div className="mono">{reservation.display_reference ?? reservation.external_confirmation_code ?? reservation.confirmation_code}</div>
      <div className="small faint">{reservation.reference_label ?? 'Internal reference'}</div>
      {reservation.hostex && <HostexReservationDetails source={reservation.hostex} />}
    </>
  )
}

/** Moving the stay, the adjustment screen, and its fees and claims: each only where it applies. */
export function StayActions({
  reservation,
  canUpdate,
  canView,
  onChangeDates,
  onAdjust,
}: {
  reservation: Reservation
  canUpdate: boolean
  canView: boolean
  onChangeDates: (reservation: Reservation) => void
  onAdjust: (id: string) => void
}) {
  return (
    <>
      {canUpdate && !STAYS_OVER.includes(reservation.status ?? '') && (
        <div>
          <button
            type="button"
            className="btn btn--ghost btn--sm"
            aria-label={`Change dates for ${who(reservation)}`}
            onClick={() => onChangeDates(reservation)}
          >
            Change dates
          </button>
        </div>
      )}
      {canView && (
        <div>
          <button
            type="button"
            className="btn btn--ghost btn--sm"
            aria-label={`Adjust reservation for ${who(reservation)}`}
            onClick={() => onAdjust(reservation.id)}
          >
            Adjust reservation
          </button>
        </div>
      )}
      {canView && (
        <div>
          <FeesAndClaimsButton reservation={reservation} />
        </div>
      )}
    </>
  )
}

/** What is left to pay: an amount, paid, or unknown when the channel does not say. */
export function Owed({ reservation }: { reservation: Reservation }) {
  const due = reservation.financials.balance_due

  if (due == null) return <span className="faint">Unavailable</span>

  return due.amount > 0 ? <span className="strong">{formatMoney(due)}</span> : <span className="faint">Paid</span>
}

/** A website request still waiting for an answer, and a refund owed on the store. */
export function BookingRequests({ reservation, canAnswer }: { reservation: Reservation; canAnswer: boolean }) {
  return (
    <>
      {reservation.website_request?.status === 'requested' && reservation.status === 'tentative' && (
        <WebsiteRequest reservation={reservation} canAnswer={canAnswer} />
      )}
      {reservation.website_request?.refund_on_store && (
        <RefundOnStore refund={reservation.website_request.refund_on_store} />
      )}
    </>
  )
}

/**
 * A booking paid on the client's own Shopify store, since cancelled: only
 * the store can give the money back, so staff are told what to refund there.
 */
function RefundOnStore({ refund }: { refund: NonNullable<NonNullable<Reservation['website_request']>['refund_on_store']> }) {
  return (
    <div className="small" style={{ marginTop: 6 }}>
      <div className="strong">Refund on Shopify: {formatMoney(refund.amount)} due under the cancellation policy</div>
      {refund.order_url ? (
        <a href={refund.order_url} target="_blank" rel="noreferrer" aria-label={`Open order ${refund.order_name} in Shopify`}>
          Order {refund.order_name}
        </a>
      ) : (
        <div className="faint">Order {refund.order_name}</div>
      )}
    </div>
  )
}

/**
 * A request to book from a booking website, waiting for the host. Accepting
 * takes the money the guest's card was authorised for; declining lets it go
 * and reopens the nights, so it is asked twice.
 */
function WebsiteRequest({ reservation, canAnswer }: { reservation: Reservation; canAnswer: boolean }) {
  const queryClient = useQueryClient()
  const [declining, setDeclining] = useState(false)
  const [reason, setReason] = useState('')
  const guest = who(reservation)

  const answer = useMutation({
    mutationFn: (decision: 'accept' | 'decline') =>
      api.post(
        `reservations/${reservation.id}/website-request/${decision}`,
        decision === 'decline' && reason.trim() !== '' ? { reason: reason.trim() } : {},
      ),
    onSuccess: () => {
      setDeclining(false)
      void queryClient.invalidateQueries({ queryKey: ['reservations'] })
    },
  })

  return (
    <div className="small" style={{ marginTop: 6 }}>
      <div className="strong">Website request</div>
      {reservation.website_request?.answer_by && (
        <div className="faint">Answer by {formatDateTime(reservation.website_request.answer_by)}</div>
      )}

      {canAnswer && !declining && (
        <div className="row" style={{ marginTop: 6 }}>
          <button
            type="button"
            className="btn btn--sm btn--primary"
            aria-label={`Accept request from ${guest}`}
            disabled={answer.isPending}
            onClick={() => answer.mutate('accept')}
          >
            Accept
          </button>
          <button
            type="button"
            className="btn btn--sm"
            aria-label={`Decline request from ${guest}`}
            disabled={answer.isPending}
            onClick={() => setDeclining(true)}
          >
            Decline
          </button>
        </div>
      )}

      {canAnswer && declining && (
        <div style={{ marginTop: 6 }}>
          <label className="field__label" htmlFor={`decline-${reservation.id}`}>
            Reason for the guest (optional)
          </label>
          <input
            id={`decline-${reservation.id}`}
            value={reason}
            maxLength={255}
            onChange={(event) => setReason(event.target.value)}
          />
          <div className="row" style={{ marginTop: 6 }}>
            <button
              type="button"
              className="btn btn--sm btn--danger"
              disabled={answer.isPending}
              onClick={() => answer.mutate('decline')}
            >
              Yes, decline
            </button>
            <button type="button" className="btn btn--sm" onClick={() => setDeclining(false)}>
              Keep it
            </button>
          </div>
        </div>
      )}

      {answer.isError && (
        <div className="small" role="alert" style={{ color: 'var(--rose)' }}>
          {answer.error instanceof Error ? answer.error.message : 'That did not go through.'}
        </div>
      )}
    </div>
  )
}
