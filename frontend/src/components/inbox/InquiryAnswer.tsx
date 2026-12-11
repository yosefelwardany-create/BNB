import { useState } from 'react'
import { createPortal } from 'react-dom'
import { MailQuestion, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import type { InquiryAnswerState } from '@/api/types'
import { useInquiryAnswer } from './inquiry'

/**
 * Answer an Airbnb inquiry from its thread: pre-approve the guest, after a
 * confirmation. There is no decline (an unanswered inquiry lapses). A special
 * offer, which names a price and cannot be withdrawn, is in the thread's
 * header actions. Where the property's agent looked at the inquiry and left
 * it for a person, the card says why.
 */
export function InquiryAnswer({
  reservationId,
  conversationId,
  state,
  canSend,
  agentName,
}: {
  reservationId: string
  conversationId: string
  state: InquiryAnswerState
  canSend: boolean
  agentName?: string | null
}) {
  const [confirming, setConfirming] = useState(false)
  const answer = useInquiryAnswer(reservationId, conversationId, () => setConfirming(false))

  return (
    <div className="notice notice--info inquiry-answer" role="region" aria-label="Answer this inquiry">
      <MailQuestion size={16} aria-hidden />
      <div className="stack">
        <strong>An Airbnb inquiry</strong>
        {state.auto != null && (
          <div className="small inquiry-answer__auto">
            {state.auto.status === 'skipped'
              ? `${agentName ?? 'The agent'} left this one for you: `
              : `${agentName ?? 'The agent'} could not pre-approve it: `}
            {state.auto.reasons.join(' ')}
          </div>
        )}
        {state.reason !== null ? (
          <div className="small faint">{state.reason}</div>
        ) : !canSend ? (
          <div className="small faint">Answering an inquiry needs permission to message guests.</div>
        ) : (
          <div className="row wrap">
            {state.can_preapprove && (
              <button type="button" className="btn btn--sm" onClick={() => setConfirming(true)}>
                Pre-approve
              </button>
            )}
            {state.can_offer && (
              <span className="small faint">Or send a special offer from the actions above.</span>
            )}
          </div>
        )}
        <div className="small faint">There is no decline: an inquiry left unanswered lapses on its own.</div>
      </div>

      {confirming &&
        createPortal(
          <div className="dialog-backdrop" role="presentation" onClick={() => setConfirming(false)}>
            <div
              className="dialog"
              role="dialog"
              aria-modal="true"
              aria-label="Pre-approve this guest?"
              onClick={(event) => event.stopPropagation()}
            >
              <header className="dialog__header row row--between">
                <h2>Pre-approve this guest?</h2>
                <button type="button" className="btn btn--ghost btn--sm" onClick={() => setConfirming(false)} aria-label="Close">
                  <X size={16} aria-hidden />
                </button>
              </header>
              <div className="dialog__body stack">
                <p>
                  The guest can book the dates they asked about at the listed price. Instant Book is blocked for those
                  dates while the pre-approval is open. Channex tells Airbnb, and Airbnb tells the guest.
                </p>
                <p className="small faint">This cannot be undone from Habitat.</p>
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
                    onClick={() => answer.mutate({ type: 'preapproval' })}
                  >
                    Pre-approve
                  </button>
                  <button type="button" className="btn" onClick={() => setConfirming(false)}>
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
