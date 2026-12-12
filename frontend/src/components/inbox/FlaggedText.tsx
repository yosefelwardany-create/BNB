import { useEffect, useId, useRef, useState, type ReactNode } from 'react'
import type { Message } from '@/api/types'
import { Chip } from '@/components/Chip'
import { describe, labelOf, lineOf, markClass, marksIn, showFlag, type Flag } from './flags'
import { NewBadge } from '@/components/NewBadge'

/**
 * The guest's own words behind a thread's tags, marked where they are.
 *
 * A chip saying "Complaint" used to leave staff reading the whole thread to
 * find out where. The server now says which guest message, and which words
 * in it, filed the thread (and which message a hand-over was about); this
 * marks them in the tag's own colour, with the reason on hover, and lets the
 * chip in the thread header bring them into view.
 *
 * Built from text nodes, never from HTML: the body is the guest's, and a
 * mark is only drawn where the words the server named are really there.
 */

/**
 * A message's body with its tags' words marked.
 *
 * Where two marks would overlap, the first (by where it starts, then by the
 * header's order) is drawn whole and the other is named on it, so the text
 * is never broken up. A hand-over about the message as a whole, because the
 * agent was unsure of it, marks all of it, lightly.
 */
export function FlaggedText({ message, flags }: { message: Message; flags: Flag[] }) {
  const id = useId()
  const { words, whole } = marksIn(message, flags)
  const body = message.body

  if (words.length === 0 && whole === null) return <>{body}</>

  const nodes: ReactNode[] = []
  const notes: ReactNode[] = []
  let at = 0

  words.forEach((mark, index) => {
    if (mark.from > at) nodes.push(body.slice(at, mark.from))

    const note = `${id}-${index}`
    const text = mark.flags.map((flag, n) => (n === 0 ? describe(flag) : `Also ${describe(flag)}`)).join('\n')

    nodes.push(
      <mark
        key={note}
        className={markClass(mark.flags[0])}
        data-flags={mark.flags.map((flag) => flag.key).join(' ')}
        data-label={labelOf(mark.flags)}
        title={text}
        aria-describedby={note}
        tabIndex={-1}
      >
        {body.slice(mark.from, mark.to)}
      </mark>,
    )
    notes.push(
      <span key={note} id={note} hidden>
        {text}
      </span>,
    )
    at = mark.to
  })

  if (at < body.length) nodes.push(body.slice(at))

  if (whole === null) {
    return (
      <>
        {nodes}
        {notes}
      </>
    )
  }

  const note = `${id}-whole`

  return (
    <>
      <mark
        className={`${markClass(whole)} flag-mark--whole`}
        data-flags={whole.key}
        data-label={whole.label}
        title={describe(whole)}
        aria-describedby={note}
        tabIndex={-1}
      >
        {nodes}
      </mark>
      {notes}
      <span id={note} hidden>
        {describe(whole)}
      </span>
    </>
  )
}

/**
 * A tag's chip in the thread header. With marks to go to, a button that
 * brings the first into view, and the next on each click after ("2 of 3").
 * Without one, the chip as it was, saying there is nothing in the messages
 * to point at and what the tag rests on instead. Where the message it points
 * at is not among those loaded, it says so and loads the thread again.
 */
export function FlagChip({
  flag,
  marked,
  count = 1,
  elsewhere = false,
  onLoad,
}: {
  flag: Flag
  marked: boolean
  /** How many marks it has in the loaded messages. */
  count?: number
  /** It points at a message that is not among those loaded. */
  elsewhere?: boolean
  /** Loads the thread again; resolves once it has. */
  onLoad?: () => Promise<unknown>
}) {
  const [at, setAt] = useState<{ index: number; total: number } | null>(null)
  const [status, setStatus] = useState<string | null>(null)
  const [waiting, setWaiting] = useState(false)
  const button = useRef<HTMLButtonElement>(null)
  const line = lineOf(flag)
  const chip = (
    <span className={`flag-chip__look flag-chip__look--${line}`}>
      <Chip label={flag.label} colour={flag.colour} />
    </span>
  )

  // Loaded again: go to the words now that they are here, or say they are not.
  useEffect(() => {
    if (!waiting) return
    const timer = window.setTimeout(() => {
      setWaiting(false)
      const shown = button.current === null ? null : showFlag(button.current, flag.key, 0)
      setAt(shown)
      setStatus(shown === null ? 'The message this points at is no longer in this conversation.' : null)
    }, 0)

    return () => window.clearTimeout(timer)
  }, [waiting, marked, flag.key])

  if (!marked && elsewhere && onLoad !== undefined) {
    return (
      <span className="flag-chip-wrap">
        <button
          ref={button}
          type="button"
          className={`flag-chip flag-chip--${line}`}
          aria-label={`${flag.label}: load the message it points at`}
          title="That message is not loaded here. Load it"
          disabled={waiting}
          onClick={() => {
            setStatus('Loading the flagged message…')
            void onLoad().finally(() => setWaiting(true))
          }}
        >
          {chip}
        </button>
        {status !== null && (
          <span className="small faint" role="status">
            {status}
          </span>
        )}
      </span>
    )
  }

  if (!marked) {
    const basis = flag.reason === null ? '' : ` Based on: ${flag.reason.replace(/[.\s]+$/, '')}.`

    return (
      <span className="flag-chip flag-chip--still" title={`Nothing in the messages to point at.${basis}`}>
        {chip}
        <span className="sr-only"> (nothing in the messages to point at)</span>
      </span>
    )
  }

  const total = at?.total ?? count
  const position = at === null ? null : `${at.index + 1} of ${at.total}`

  return (
    <span className="flag-chip-wrap">
      <button
        ref={button}
        type="button"
        className="flag-chip"
        aria-label={`${flag.label}: show where in the conversation`}
        aria-describedby={position === null ? undefined : `${flag.key}-flag-position`}
        title={`Show where: ${flag.reason ?? flag.label}${total > 1 ? ` (${total} places; click again for the next)` : ''}`}
        onClick={(event) => {
          const shown = showFlag(event.currentTarget, flag.key, at === null ? 0 : at.index + 1)
          setAt(shown)
          setStatus(shown === null ? 'Those words are not in view here.' : null)
        }}
      >
        {chip}
        {total > 1 && (
          <span className="flag-chip__count" aria-hidden="true">
            {position ?? total}
          </span>
        )}
      </button>
      <span id={`${flag.key}-flag-position`} className="sr-only" aria-live="polite">
        {position === null ? '' : `${flag.label}, ${position}`}
      </span>
      {status !== null && (
        <span className="small faint" role="status">
          {status}
        </span>
      )}
    </span>
  )
}

/**
 * What the marks in the thread look like, for the tags that have some: each
 * tag's colour and line on a sample, and its name. Compact, after the chips.
 */
export function FlagLegend({ flags }: { flags: Flag[] }) {
  if (flags.length === 0) return null

  return (
    <span className="flag-legend small" role="note" aria-label="How marked words look">
      <span className="faint">Marked in the chat:</span>
      <NewBadge feature="inbox-flag-jump" />
      {flags.map((flag) => (
        <span key={flag.key} className="flag-legend__item">
          <span className={`${markClass(flag)} flag-legend__sample`} aria-hidden="true">
            abc
          </span>
          {flag.label}
        </span>
      ))}
    </span>
  )
}
