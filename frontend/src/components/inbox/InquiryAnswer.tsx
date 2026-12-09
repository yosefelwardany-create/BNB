import { useState } from 'react'
import { createPortal } from 'react-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { MailQuestion, X } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { InquiryAnswerState } from '@/api/types'
import { formatMoment } from '@/lib/datetime'
import { toast } from '@/lib/toast'

type Choice = { type: 'preapproval' } | { type: 'special_offer'; total: number }

/**
 * Answer an Airbnb inquiry from its thread: pre-approve the guest, or send a
 * special offer for the whole stay. Each asks first, then goes through
 * Channex. There is no decline (an unanswered inquiry lapses), and an offer
 * cannot be withdrawn, so the dialog says so before anything is sent.
 */
export function InquiryAnswer({
  reservationId,
  conversationId,
  state,
  currency,
  canSend,
}: {
  reservationId: string
  conversationId: string
  state: InquiryAnswerState
  currency: string
  canSend: boolean
}) {
  const queryClient = useQueryClient()
  const [price, setPrice] = useState('')
  const [confirming, setConfirming] = useState<Choice | null>(null)

  const answer = useMutation({
    mutationFn: (choice: Choice) =>
      api.post(`reservations/${reservationId}/inquiry-answer`, {
        type: choice.type,
        total_price: choice.type === 'special_offer' ? choice.total : undefined,
        confirm: true,
      }),
    onSuccess: (_result, choice) => {
      setConfirming(null)
      setPrice('')
      toast(choice.type === 'preapproval' ? 'Guest pre-approved' : 'Special offer sent', {
        body: 'Channex took it; Airbnb tells the guest.',
      })
      void queryClient.invalidateQueries({ queryKey: ['conversation', conversationId] })
      void queryClient.invalidateQueries({ queryKey: ['conversations'] })
      void queryClient.invalidateQueries({ queryKey: ['reservations'] })
    },
  })

  const total = /^\d+$/.test(price.trim()) ? Number(price.trim()) : null
  const sent = state.sent

  return (
    <div className="notice notice--info inquiry-answer" role="region" aria-label="Answer this inquiry">
      <MailQuestion size={16} aria-hidden />
      <div className="stack">
        <strong>An Airbnb inquiry</strong>
        {sent !== null && (
          <div className="small">
            {sent.type === 'preapproval'
              ? 'Pre-approved from Habitat'
              : `Special offer of ${sent.total_price ?? ''} ${sent.currency ?? currency} sent from Habitat`}
            {sent.answered_by !== undefined && ` by ${sent.answered_by}`} · {formatMoment(sent.answered_at)}
          </div>
        )}
        {state.reason !== null ? (
          <div className="small faint">{state.reason}</div>
        ) : !canSend ? (
          <div className="small faint">Answering an inquiry needs permission to message guests.</div>
        ) : (
          <div className="row wrap">
            {state.can_preapprove && (
              <button type="button" className="btn btn--sm" onClick={() => setConfirming({ type: 'preapproval' })}>
                Pre-approve
              </button>
            )}
            <label className="row small" htmlFor={`offer-${reservationId}`}>
              Offer for the whole stay ({currency})
            </label>
            <input
              id={`offer-${reservationId}`}
              type="text"
              inputMode="numeric"
              placeholder="450"
              value={price}
              onChange={(event) => setPrice(event.target.value)}
              style={{ width: 96 }}
            />
            <button
              type="button"
              className="btn btn--sm"
              disabled={total === null || total < 1}
              onClick={() => total !== null && setConfirming({ type: 'special_offer', total })}
            >
              Send special offer
            </button>
          </div>
        )}
        <div className="small faint">There is no decline: an inquiry left unanswered lapses on its own.</div>
      </div>

      {confirming !== null &&
        createPortal(
          <div className="dialog-backdrop" role="presentation" onClick={() => setConfirming(null)}>
            <div
              className="dialog"
              role="dialog"
              aria-modal="true"
              aria-label={confirming.type === 'preapproval' ? 'Pre-approve this guest?' : 'Send this special offer?'}
              onClick={(event) => event.stopPropagation()}
            >
              <header className="dialog__header row row--between">
                <h2>{confirming.type === 'preapproval' ? 'Pre-approve this guest?' : 'Send this special offer?'}</h2>
                <button type="button" className="btn btn--ghost btn--sm" onClick={() => setConfirming(null)} aria-label="Close">
                  <X size={16} aria-hidden />
                </button>
              </header>
              <div className="dialog__body stack">
                {confirming.type === 'preapproval' ? (
                  <p>
                    The guest can book the dates they asked about at the listed price. Instant Book is blocked for
                    those dates while the pre-approval is open. Channex tells Airbnb, and Airbnb tells the guest.
                  </p>
                ) : (
                  <p>
                    The guest is offered the stay they asked about for {confirming.total} {currency} in all: every
                    night and the cleaning fee, not taxes. Airbnb takes its service fee from it. The guest has 24
                    hours to accept.
                  </p>
                )}
                <p className="small faint">
                  {confirming.type === 'preapproval'
                    ? 'This cannot be undone from Habitat.'
                    : 'An offer cannot be withdrawn or changed once sent. A newer offer replaces it.'}
                </p>
                {answer.error !== null && (
                  <div className="notice notice--error" role="alert">
                    {answer.error instanceof ApiError ? answer.error.message : 'The answer could not be sent.'}
                  </div>
                )}
                <div className="row">
                  <button
                    type="button"
                    className="btn btn--primary"
                    disabled={answer.isPending}
                    onClick={() => answer.mutate(confirming)}
                  >
                    {confirming.type === 'preapproval' ? 'Pre-approve' : 'Send special offer'}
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
