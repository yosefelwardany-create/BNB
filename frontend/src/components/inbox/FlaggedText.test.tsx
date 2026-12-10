import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { FlaggedText } from './FlaggedText'
import { markedFlags, threadFlags, type Flag } from './flags'
import { conversation, message } from '@/test/fixtures'
import type { Message, TagEvidence } from '@/api/types'

/**
 * The guest's words behind a tag, marked in its own colour.
 *
 * Everything here is drawn from text nodes: the body is the guest's, so a
 * mark is only drawn where the words the server named really are, and a
 * body that looks like HTML stays text.
 */

const GUEST: Message = message({
  id: 'msg_9',
  direction: 'inbound',
  author_type: 'guest',
  author_name: 'Marta Example',
  body: 'The kitchen is dirty and I would like a refund.',
})

function words(text: string, body = GUEST.body, id = GUEST.id): TagEvidence {
  const start = Array.from(body.slice(0, body.indexOf(text))).length

  return { message_id: id, start, length: Array.from(text).length, text, kind: 'words' }
}

function flag(overrides: Partial<Flag> & Pick<Flag, 'key'>): Flag {
  return { label: overrides.key, reason: null, colour: 'slate', evidence: null, ...overrides }
}

describe('marked words', () => {
  it('marks the words in the tag’s own colour with its name and reason', () => {
    const complaint = flag({
      key: 'complaint',
      label: 'Complaint',
      reason: 'Mentions dirty',
      colour: 'rose',
      evidence: words('dirty'),
    })
    const { container } = render(<FlaggedText message={GUEST} flags={[complaint]} />)

    const mark = screen.getByText('dirty')

    expect(mark.tagName).toBe('MARK')
    expect(mark).toHaveClass('flag-mark', 'flag-mark--rose')
    expect(mark).toHaveAttribute('data-flags', 'complaint')
    expect(mark).toHaveAttribute('title', 'Complaint: Mentions dirty')
    expect(mark).toHaveAccessibleDescription('Complaint: Mentions dirty')
    // The rest of the message is untouched text around it.
    expect(container).toHaveTextContent('The kitchen is dirty and I would like a refund.')
  })

  it('counts characters as the server does, so an emoji or accent before the words does not shift the mark', () => {
    const body = 'Olá 👋🏽 — the shower is broken again.'
    const guest = { ...GUEST, body }
    const broken = flag({ key: 'complaint', label: 'Complaint', colour: 'rose', evidence: words('broken', body) })

    render(<FlaggedText message={guest} flags={[broken]} />)

    expect(screen.getByText('broken').tagName).toBe('MARK')
  })

  it('draws nothing where the words named are not in the message', () => {
    const invented = flag({
      key: 'complaint',
      evidence: { message_id: GUEST.id, start: 4, length: 6, text: 'filthy', kind: 'words' },
    })
    const { container } = render(<FlaggedText message={GUEST} flags={[invented]} />)

    expect(container.querySelector('mark')).toBeNull()
    expect(markedFlags([GUEST], [invented]).size).toBe(0)
  })

  it('finds the words again when the message moved them', () => {
    // Positions from before an edit; the words are still there.
    const moved = flag({ key: 'complaint', evidence: { ...words('dirty'), start: 0 } })

    render(<FlaggedText message={GUEST} flags={[moved]} />)

    expect(screen.getByText('dirty').tagName).toBe('MARK')
  })

  it('keeps the first of two overlapping marks whole and names the other on it', () => {
    const review = flag({
      key: 'review_risk',
      label: 'Review risk',
      reason: 'Unhappy tone',
      colour: 'orange',
      evidence: words('is dirty'),
    })
    const complaint = flag({
      key: 'complaint',
      label: 'Complaint',
      reason: 'Mentions dirty',
      colour: 'rose',
      evidence: words('dirty and I'),
    })
    const { container } = render(<FlaggedText message={GUEST} flags={[complaint, review]} />)

    const marks = container.querySelectorAll('mark')

    expect(marks).toHaveLength(1)
    // "is dirty" starts first, so it is the one drawn, in its own colour.
    expect(marks[0]).toHaveTextContent(/^is dirty$/)
    expect(marks[0]).toHaveClass('flag-mark--orange')
    expect(marks[0]).toHaveAttribute('data-flags', 'review_risk complaint')
    expect(marks[0]).toHaveAttribute('title', 'Review risk: Unhappy tone\nAlso Complaint: Mentions dirty')
    // The text is not broken up or repeated.
    expect(container).toHaveTextContent('The kitchen is dirty and I would like a refund.')
    expect(markedFlags([GUEST], [complaint, review])).toEqual(new Set(['complaint', 'review_risk']))
  })

  it('marks two tags on the same words once, in the first tag’s colour', () => {
    const complaint = flag({ key: 'complaint', label: 'Complaint', colour: 'rose', evidence: words('dirty') })
    const review = flag({ key: 'review_risk', label: 'Review risk', colour: 'orange', evidence: words('dirty') })
    const { container } = render(<FlaggedText message={GUEST} flags={[complaint, review]} />)

    expect(container.querySelectorAll('mark')).toHaveLength(1)
    expect(screen.getByText('dirty')).toHaveClass('flag-mark--rose')
  })

  it('marks a whole message lightly when the agent was unsure of it, and says so', () => {
    const help = flag({
      key: 'needs_help',
      label: 'Needs help',
      reason: 'The agent was 40% sure, below this property’s floor of 75%.',
      colour: 'rose',
      evidence: { message_id: GUEST.id, start: null, length: null, text: null, kind: 'unsure' },
    })
    const { container } = render(<FlaggedText message={GUEST} flags={[help]} />)

    const mark = container.querySelector('mark')

    expect(mark).toHaveClass('flag-mark--whole', 'flag-mark--rose')
    expect(mark).toHaveTextContent(GUEST.body)
    expect(mark).toHaveAttribute(
      'title',
      'Needs help: the agent was unsure about this message. The agent was 40% sure, below this property’s floor of 75%.',
    )
  })

  it('leaves another message alone', () => {
    const elsewhere = flag({ key: 'complaint', evidence: words('dirty', GUEST.body, 'msg_other') })
    const { container } = render(<FlaggedText message={GUEST} flags={[elsewhere]} />)

    expect(container.querySelector('mark')).toBeNull()
  })

  it('keeps a body that looks like markup as text', () => {
    const body = '<img src=x onerror=alert(1)> is <b>broken</b>'
    const guest = { ...GUEST, body }
    const broken = flag({ key: 'complaint', colour: 'rose', evidence: words('broken', body) })
    const { container } = render(<FlaggedText message={guest} flags={[broken]} />)

    expect(container.querySelector('img')).toBeNull()
    expect(container.querySelector('b')).toBeNull()
    expect(container).toHaveTextContent(body)
  })
})

describe('the thread’s tags', () => {
  it('puts a hand-over first, then what the thread is about, each in its chip colour', () => {
    const flags = threadFlags(
      conversation({
        needs_human: { since: '2030-01-01T10:00:00+00:00', reason: 'Held.', evidence: null },
        topics: [
          { key: 'change_request', label: 'Extension or change', reason: 'Mentions one more night', evidence: null },
          { key: 'review_risk', label: 'Review risk', reason: 'Rated 3/5', evidence: null },
        ],
      }),
    )

    expect(flags.map((each) => [each.key, each.colour])).toEqual([
      ['needs_help', 'rose'],
      ['change_request', 'sky'],
      ['review_risk', 'orange'],
    ])
  })
})
