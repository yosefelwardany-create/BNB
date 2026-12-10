import { useId, type ReactNode } from 'react'
import type { Message } from '@/api/types'
import { Chip } from '@/components/Chip'
import { colourOf, describe, marksIn, showFlag, type Flag } from './flags'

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
        className={`flag-mark flag-mark--${colourOf(mark.flags[0])}`}
        data-flags={mark.flags.map((flag) => flag.key).join(' ')}
        title={text}
        aria-describedby={note}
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
        className={`flag-mark flag-mark--whole flag-mark--${colourOf(whole)}`}
        data-flags={whole.key}
        title={describe(whole)}
        aria-describedby={note}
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
 * A tag's chip in the thread header. With a mark to go to, a button that
 * brings it into view; without one, the chip as it was, saying there is
 * nothing in the messages to point at and what the tag rests on instead.
 */
export function FlagChip({ flag, marked }: { flag: Flag; marked: boolean }) {
  const chip = <Chip label={flag.label} colour={flag.colour} />

  if (!marked) {
    const basis = flag.reason === null ? '' : ` Based on: ${flag.reason.replace(/[.\s]+$/, '')}.`

    return (
      <span className="flag-chip flag-chip--still" title={`Nothing in the messages to point at.${basis}`}>
        {chip}
        <span className="sr-only"> (nothing in the messages to point at)</span>
      </span>
    )
  }

  return (
    <button
      type="button"
      className="flag-chip"
      aria-label={`${flag.label}: show where in the conversation`}
      title={`Show where: ${flag.reason ?? flag.label}`}
      onClick={(event) => showFlag(event.currentTarget, flag.key)}
    >
      {chip}
    </button>
  )
}
