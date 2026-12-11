import { useState } from 'react'
import { createPortal } from 'react-dom'
import { BadgeDollarSign, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import { useInquiryAnswer } from './inquiry'
import { NewBadge } from '@/components/NewBadge'

/**
 * "Special offer" in an inquiry thread's header actions: a price for the
 * whole stay, sent to the guest through Channex after one confirmation.
 *
 * Moved out of the inquiry card so it is there for as long as an offer can
 * be sent, including once the guest is pre-approved and the card is gone.
 * An offer cannot be withdrawn or changed, so the dialog says that before
 * the button that sends it.
 */
export function SpecialOfferButton({
  reservationId,
  conversationId,
  currency,
}: {
  reservationId: string
  conversationId: string
  currency: string
}) {
  const [open, setOpen] = useState(false)
  const [price, setPrice] = useState('')
  const close = () => {
    setOpen(false)
    setPrice('')
  }
  const answer = useInquiryAnswer(reservationId, conversationId, close)

  const total = /^\d+$/.test(price.trim()) ? Number(price.trim()) : null
  const valid = total !== null && total >= 1

  return (
    <>
      <button
        type="button"
        className="btn btn--ghost btn--sm"
        aria-label="Send a special offer"
        title="Send a special offer"
        onClick={() => {
          answer.reset()
          setOpen(true)
        }}
      >
        <BadgeDollarSign size={14} aria-hidden /> Special offer
        <NewBadge feature="inbox-special-offer" />
      </button>

      {open &&
        createPortal(
          <div className="dialog-backdrop" role="presentation" onClick={close}>
            <div
              className="dialog special-offer"
              role="dialog"
              aria-modal="true"
              aria-label="Send a special offer?"
              onClick={(event) => event.stopPropagation()}
            >
              <header className="dialog__header row row--between">
                <h2>Send a special offer?</h2>
                <button type="button" className="btn btn--ghost btn--sm" onClick={close} aria-label="Close">
                  <X size={16} aria-hidden />
                </button>
              </header>
              <form
                className="dialog__body stack"
                onSubmit={(event) => {
                  event.preventDefault()
                  if (valid) answer.mutate({ type: 'special_offer', total })
                }}
              >
                <label className="field__label" htmlFor={`special-offer-${reservationId}`}>
                  Price for the whole stay ({currency})
                </label>
                <input
                  id={`special-offer-${reservationId}`}
                  type="text"
                  inputMode="numeric"
                  autoComplete="off"
                  placeholder="450"
                  value={price}
                  onChange={(event) => setPrice(event.target.value)}
                  className="special-offer__price"
                />
                <p className="small">
                  {valid
                    ? `The guest is offered the stay they asked about for ${total} ${currency} in all: every night and the cleaning fee, not taxes.`
                    : 'A whole number, in the listing’s currency: every night and the cleaning fee, not taxes.'}{' '}
                  Airbnb takes its service fee from it. The guest has 24 hours to accept.
                </p>
                <p className="small faint">An offer cannot be withdrawn or changed once sent. A newer offer replaces it.</p>
                {answer.error !== null && (
                  <div className="notice notice--error" role="alert">
                    {answer.error instanceof ApiError ? answer.error.message : 'The offer could not be sent.'}
                  </div>
                )}
                <div className="row">
                  <button type="submit" className="btn btn--primary" disabled={!valid || answer.isPending}>
                    Send special offer
                  </button>
                  <button type="button" className="btn" onClick={close}>
                    Cancel
                  </button>
                </div>
              </form>
            </div>
          </div>,
          document.body,
        )}
    </>
  )
}
