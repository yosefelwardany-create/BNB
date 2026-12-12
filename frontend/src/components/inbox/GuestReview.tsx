import { useEffect, useId, useRef, useState, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { Link } from 'react-router-dom'
import { Check, Copy, ExternalLink, Send, Sparkles, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import {
  GUEST_REVIEW_SCORES,
  daysLeftText,
  dismissGuestReview,
  isGuestReviewDismissed,
  reviewAsText,
  useGuestReview,
  type GuestReviewInput,
  type GuestReviewState,
} from '@/api/guestReviews'
import { formatDay, formatMoment } from '@/lib/datetime'
import { useAuth } from '@/lib/auth'
import { toast } from '@/lib/toast'
import { NewBadge } from '@/components/NewBadge'

/**
 * "Review this guest — N days left": in the chat of an Airbnb guest who has
 * left and is waiting for our review of them.
 *
 * "Not now" hides it for this person until their next session; it comes back
 * for as long as the guest is waiting. The dialog it opens stays open after
 * the review is posted, to say so, even though the card itself has gone.
 */
export function GuestReviewCard({
  state,
  timeZone,
}: {
  state: GuestReviewState | null | undefined
  timeZone?: string | null
}) {
  const { session } = useAuth()
  const userId = session?.user?.id
  // The review as it was when the dialog opened: the dialog keeps it, and
  // its own answers, after the thread's card has gone.
  const [opened, setOpened] = useState<GuestReviewState | null>(null)
  const [, setDismissals] = useState(0)
  const opener = useRef<HTMLButtonElement>(null)

  if (state == null && opened === null) return null

  const dismissed = state != null && isGuestReviewDismissed(userId, state.reservation_id)
  const close = () => {
    setOpened(null)
    opener.current?.focus()
  }

  return (
    <>
      {state != null && !dismissed && (
        <div className="notice notice--info guest-review-card" role="region" aria-label="Review this guest">
          <div className="guest-review-card__text">
            <strong>
              Review this guest — {daysLeftText(state.days_left)}
            </strong>
            <NewBadge feature="inbox-guest-review" />
            <div className="small">
              {state.guest_name ?? 'The guest'} left
              {state.property_name !== null ? ` ${state.property_name}` : ''} on {formatDay(state.check_out)}. Airbnb
              takes your review until {formatMoment(state.deadline, { timeZone })}.
            </div>
            {state.status === 'failed' && state.error !== null && (
              <div className="small guest-review-card__failed">Last try failed: {state.error}</div>
            )}
            {state.status === 'posting' && <div className="small">Posting…</div>}
          </div>
          <div className="guest-review-card__actions">
            <button ref={opener} type="button" className="btn btn--primary btn--sm" onClick={() => setOpened(state)}>
              {state.draft !== null ? 'Open review' : 'Review guest'}
            </button>
            <button
              type="button"
              className="btn btn--ghost btn--sm"
              aria-label="Not now: hide until your next session"
              title="Not now: hide until your next session"
              onClick={() => {
                dismissGuestReview(userId, state.reservation_id)
                setDismissals((count) => count + 1)
              }}
            >
              <X size={14} aria-hidden />
            </button>
          </div>
        </div>
      )}

      {opened !== null && <GuestReviewDialog state={opened} timeZone={timeZone} onClose={close} />}
    </>
  )
}

type Confirming = 'post' | 'by_hand' | null

function emptyInput(state: GuestReviewState): GuestReviewInput {
  const draft = state.draft

  return {
    scores: {
      cleanliness: draft?.scores.cleanliness ?? null,
      communication: draft?.scores.communication ?? null,
      respect_house_rules: draft?.scores.respect_house_rules ?? null,
    },
    public_review: draft?.public_review ?? '',
    private_note: draft?.private_note ?? '',
    recommend: draft?.recommend ?? null,
  }
}

function errorText(error: unknown, fallback: string): string {
  return error instanceof ApiError ? error.message : fallback
}

/**
 * The review itself: the stay, the agent's draft on request, the three
 * scores, the public review, a private note and whether to recommend the
 * guest. Posting to Airbnb asks once more first; where it cannot be posted
 * from here, the dialog says why and offers the way round.
 */
export function GuestReviewDialog({
  state: initial,
  timeZone,
  onClose,
}: {
  state: GuestReviewState
  timeZone?: string | null
  onClose: () => void
}) {
  const id = useId()
  const [state, setState] = useState(initial)
  const [input, setInput] = useState<GuestReviewInput>(() => emptyInput(initial))
  const [confirming, setConfirming] = useState<Confirming>(null)
  const actions = useGuestReview(initial.conversation_id)
  const first = useRef<HTMLButtonElement>(null)
  const closer = useRef<HTMLButtonElement>(null)

  useEffect(() => {
    ;(first.current ?? closer.current)?.focus()
  }, [])

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if (event.key !== 'Escape') return
      event.preventDefault()
      if (confirming !== null) setConfirming(null)
      else onClose()
    }
    window.addEventListener('keydown', onKey)

    return () => window.removeEventListener('keydown', onKey)
  }, [confirming, onClose])

  const posted = state.status === 'posted'
  const posting = actions.post.isPending || state.status === 'posting'
  const locked = posted || posting || !state.may_post
  const complete =
    GUEST_REVIEW_SCORES.every(({ key }) => input.scores[key] !== null) &&
    input.public_review.trim() !== '' &&
    input.recommend !== null
  const busy = actions.save.isPending || actions.draft.isPending || posting || actions.byHand.isPending
  const failure = [actions.draft, actions.save, actions.post, actions.byHand].find((action) => action.error !== null)?.error

  const answered = (result: { data: GuestReviewState }) => setState(result.data)

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(reviewAsText(input))
      toast('Review copied', { body: 'Paste it into the review on Airbnb.' })
    } catch {
      toast('The review could not be copied', { body: 'Select the text and copy it by hand.', tone: 'error' })
    }
  }

  const stay = [
    state.property_name,
    state.check_in !== null && state.check_out !== null ? `${formatDay(state.check_in)} – ${formatDay(state.check_out)}` : null,
    state.nights !== null ? `${state.nights} ${state.nights === 1 ? 'night' : 'nights'}` : null,
    state.guests !== null ? `${state.guests} ${state.guests === 1 ? 'guest' : 'guests'}` : null,
  ].filter((part): part is string => part !== null)

  return createPortal(
    <div className="dialog-backdrop" role="presentation" onClick={onClose}>
      <div
        className="dialog dialog--wide guest-review"
        role="dialog"
        aria-modal="true"
        aria-labelledby={`${id}-title`}
        onClick={(event) => event.stopPropagation()}
      >
        <header className="dialog__header row row--between">
          <div>
            <h2 id={`${id}-title`}>Review {state.guest_name ?? 'this guest'}</h2>
            <p className="small faint">
              {posted ? 'Reviewed' : `${daysLeftText(state.days_left)} · Airbnb takes it until ${formatMoment(state.deadline, { timeZone })}`}
            </p>
          </div>
          <button ref={closer} type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close">
            <X size={16} aria-hidden />
          </button>
        </header>

        <div className="dialog__body stack">
          <div className="guest-review__stay">
            <span className="small">{stay.join(' · ')}</span>
            <Link className="small" to={`/inbox?conversation=${state.conversation_id}`} onClick={onClose}>
              Read the conversation
            </Link>
          </div>

          {posted && (
            <div className="notice notice--info" role="status">
              <strong>
                {state.posted_via === 'channex'
                  ? 'Posted to Airbnb.'
                  : state.posted_via === 'by_hand'
                    ? 'Marked as posted on Airbnb by hand.'
                    : 'Airbnb already shows your review of this guest.'}
              </strong>
              {state.posted_at !== null && <div className="small">{formatMoment(state.posted_at, { timeZone })}</div>}
            </div>
          )}

          {posting && !posted && (
            <div className="notice" role="status">
              Posting…
            </div>
          )}

          {!posted && state.status === 'failed' && state.error !== null && !actions.post.isPending && (
            <div className="notice notice--error" role="alert">
              <strong>Not posted.</strong> {state.error}
            </div>
          )}

          {!state.may_post && !posted && (
            <div className="notice notice--warning" role="note">
              Writing and posting a review of a guest needs permission to answer reviews.
            </div>
          )}

          {!posted && state.may_post && (
            <div className="row wrap">
              <button
                ref={first}
                type="button"
                className="btn btn--sm"
                disabled={busy}
                onClick={() =>
                  actions.draft.mutate(undefined, {
                    onSuccess: (result) => {
                      answered(result)
                      setInput(emptyInput(result.data))
                    },
                  })
                }
              >
                <Sparkles size={14} aria-hidden /> {actions.draft.isPending ? 'Drafting…' : 'Let the agent draft it'}
              </button>
              <span className="small faint">
                From the conversation, the stay and staff notes. Never the guest’s contact details. Nothing is posted.
              </span>
            </div>
          )}

          <fieldset className="stack guest-review__form" disabled={locked}>
            <legend className="sr-only">Your review of the guest</legend>
            {GUEST_REVIEW_SCORES.map(({ key, label }) => (
              <ScoreScale
                key={key}
                name={`${id}-${key}`}
                label={label}
                value={input.scores[key]}
                onChange={(value) => setInput((current) => ({ ...current, scores: { ...current.scores, [key]: value } }))}
              />
            ))}

            <label className="field__label" htmlFor={`${id}-public`}>
              Public review
            </label>
            <textarea
              id={`${id}-public`}
              rows={4}
              maxLength={1000}
              value={input.public_review}
              onChange={(event) => setInput((current) => ({ ...current, public_review: event.target.value }))}
              aria-describedby={`${id}-public-hint`}
            />
            <span id={`${id}-public-hint`} className="small faint">
              Shown on the guest’s Airbnb profile, for other hosts. {input.public_review.length}/1000
            </span>

            <label className="field__label" htmlFor={`${id}-private`}>
              Private note to the guest <span className="faint">(optional)</span>
            </label>
            <textarea
              id={`${id}-private`}
              rows={2}
              maxLength={1000}
              value={input.private_note}
              onChange={(event) => setInput((current) => ({ ...current, private_note: event.target.value }))}
            />

            <fieldset className="chip-choices" aria-label="Would you recommend this guest to other hosts?">
              <legend className="field__label">Would you recommend this guest to other hosts?</legend>
              {[
                { value: true, label: 'Yes' },
                { value: false, label: 'No' },
              ].map((option) => (
                <label key={option.label} className="chip-choice">
                  <input
                    type="radio"
                    name={`${id}-recommend`}
                    checked={input.recommend === option.value}
                    onChange={() => setInput((current) => ({ ...current, recommend: option.value }))}
                  />
                  {option.label}
                </label>
              ))}
            </fieldset>
          </fieldset>

          {failure !== undefined && failure !== null && (
            <div className="notice notice--error" role="alert">
              {errorText(failure, 'That did not work. Try again.')}
            </div>
          )}

          {!posted && state.reason !== null && (
            <div className="notice notice--warning" role="note">
              {state.reason}
            </div>
          )}

          {!posted && state.may_post && (
            <div className="guest-review__actions">
              {state.can_post && (
                <button
                  type="button"
                  className="btn btn--primary"
                  disabled={!complete || busy}
                  onClick={() => setConfirming('post')}
                  title={complete ? undefined : 'Give all three scores, a public review and whether you recommend the guest'}
                >
                  <Send size={14} aria-hidden /> {posting ? 'Posting…' : 'Post review to Airbnb'}
                </button>
              )}
              <button
                type="button"
                className="btn"
                disabled={busy}
                onClick={() =>
                  actions.save.mutate(input, {
                    onSuccess: (result) => {
                      answered(result)
                      toast('Review saved', { body: 'Nothing was posted.' })
                    },
                  })
                }
              >
                Save draft
              </button>
              <span className="guest-review__fallback">
                <button type="button" className="btn btn--ghost btn--sm" onClick={() => void copy()} disabled={input.public_review.trim() === ''}>
                  <Copy size={14} aria-hidden /> Copy review
                </button>
                {state.airbnb_url !== null && (
                  <a className="btn btn--ghost btn--sm" href={state.airbnb_url} target="_blank" rel="noopener noreferrer">
                    <ExternalLink size={14} aria-hidden /> Open on Airbnb
                  </a>
                )}
                <button type="button" className="btn btn--ghost btn--sm" disabled={busy} onClick={() => setConfirming('by_hand')}>
                  <Check size={14} aria-hidden /> Posted on Airbnb by hand
                </button>
              </span>
            </div>
          )}

          {posted && (
            <div className="row">
              <button type="button" className="btn" onClick={onClose}>
                Close
              </button>
            </div>
          )}
        </div>
      </div>

      {confirming !== null && (
        <ConfirmStep
          title={confirming === 'post' ? 'Post this review to Airbnb?' : 'Mark as posted on Airbnb?'}
          confirm={confirming === 'post' ? 'Post review' : 'Mark as posted'}
          onCancel={() => setConfirming(null)}
          onConfirm={() => {
            const what = confirming
            setConfirming(null)
            if (what === 'post') {
              actions.post.mutate(input, {
                onSuccess: (result) => {
                  answered(result)
                  if (result.data.status === 'posted') {
                    toast('Review posted', { body: 'Channex took it; Airbnb shows it to the guest.' })
                  }
                },
              })
            } else {
              actions.byHand.mutate(input, { onSuccess: answered })
            }
          }}
        >
          {confirming === 'post' ? (
            <p>
              Your review of {state.guest_name ?? 'the guest'} goes to Airbnb through Channex as it stands. A review cannot be
              changed or withdrawn once it is posted.
            </p>
          ) : (
            <p>Only if the review is already on Airbnb. The card goes away and nothing is sent from here.</p>
          )}
        </ConfirmStep>
      )}
    </div>,
    document.body,
  )
}

function ScoreScale({
  name,
  label,
  value,
  onChange,
}: {
  name: string
  label: string
  value: number | null
  onChange: (value: number) => void
}) {
  return (
    <fieldset className="chip-choices guest-review__scale">
      <legend className="field__label">{label}</legend>
      {[1, 2, 3, 4, 5].map((score) => (
        <label key={score} className="chip-choice">
          <input
            type="radio"
            name={name}
            aria-label={`${label}: ${score} out of 5`}
            checked={value === score}
            onChange={() => onChange(score)}
          />
          {score}
        </label>
      ))}
    </fieldset>
  )
}

function ConfirmStep({
  title,
  confirm,
  onCancel,
  onConfirm,
  children,
}: {
  title: string
  confirm: string
  onCancel: () => void
  onConfirm: () => void
  children: ReactNode
}) {
  const cancel = useRef<HTMLButtonElement>(null)
  const id = useId()

  useEffect(() => {
    cancel.current?.focus()
  }, [])

  return (
    <div
      className="dialog-backdrop"
      role="presentation"
      onClick={(event) => {
        event.stopPropagation()
        onCancel()
      }}
    >
      <div
        className="dialog"
        role="alertdialog"
        aria-modal="true"
        aria-labelledby={`${id}-title`}
        onClick={(event) => event.stopPropagation()}
      >
        <header className="dialog__header">
          <h2 id={`${id}-title`}>{title}</h2>
        </header>
        <div className="dialog__body stack">
          {children}
          <div className="row">
            <button type="button" className="btn btn--primary" onClick={onConfirm}>
              {confirm}
            </button>
            <button ref={cancel} type="button" className="btn" onClick={onCancel}>
              Cancel
            </button>
          </div>
        </div>
      </div>
    </div>
  )
}
