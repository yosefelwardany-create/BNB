import { afterEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, within } from '@testing-library/react'
import { InboxPage } from '@/pages/InboxPage'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import type { Conversation } from '@/api/types'

/**
 * A thread's tags lead to the guest's words behind them.
 *
 * The header's chip for a tag whose words are marked in the thread is a
 * button: it scrolls the thread's own list (not the page) to the mark and
 * makes it pulse, still for a reader who asked for less motion. A tag with
 * nothing in the words to point at stays a plain chip and says so.
 */
const BODY = 'Hello! The kitchen was dirty when we arrived.'

const GUEST = message({
  id: 'msg_guest',
  direction: 'inbound',
  author_type: 'guest',
  author_name: 'Marta Example',
  body: BODY,
})

function thread(overrides: Partial<Conversation> = {}): Conversation {
  return conversation({
    messages: [GUEST, message()],
    topics: [
      {
        key: 'complaint',
        label: 'Complaint',
        reason: 'Mentions dirty',
        evidence: { message_id: 'msg_guest', start: BODY.indexOf('dirty'), length: 5, text: 'dirty', kind: 'words' },
      },
      { key: 'review_risk', label: 'Review risk', reason: 'Rated 3/5', evidence: null },
    ],
    ...overrides,
  })
}

function renderInbox(conversationThread: Conversation) {
  stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations/summary': { body: { data: {} } },
    'GET conversations': { body: page([conversation()]) },
    'GET conversations/con_1': { body: { data: conversationThread } },
    'GET conversations/con_1/scheduled': { body: { data: [] } },
    'GET conversations/con_1/reply-suggestions': { body: { data: null } },
  })

  renderWithProviders(<InboxPage />)
}

/** Lays the mark out 600px down a list that starts 100px from the top. */
function layOut(mark: HTMLElement) {
  const list = mark.closest<HTMLElement>('.inbox__messages')

  if (list === null) throw new Error('The mark is not in the thread’s list.')

  const scrollTo = vi.fn()

  Object.defineProperty(list, 'scrollTo', { value: scrollTo, configurable: true })
  Object.defineProperty(list, 'clientHeight', { value: 300, configurable: true })
  list.getBoundingClientRect = () => ({ top: 100, height: 300 }) as DOMRect
  mark.getBoundingClientRect = () => ({ top: 700, height: 20 }) as DOMRect

  return scrollTo
}

afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

describe('tags that lead to their words', () => {
  it('marks the words in the tag’s colour, with the tag and the reason on hover', async () => {
    renderInbox(thread())

    const mark = await screen.findByText('dirty', { selector: 'mark' })

    // Round 7: a complaint has its own colour and line (it was rose, like
    // "Needs help" and money claims), and the mark starts with its name.
    expect(mark).toHaveClass('flag-mark', 'flag-mark--indigo', 'flag-mark--line-double')
    expect(mark).toHaveAttribute('data-label', 'Complaint')
    expect(mark).toHaveAttribute('title', 'Complaint: Mentions dirty')
    expect(mark).toHaveAccessibleDescription('Complaint: Mentions dirty')
  })

  it('scrolls the thread to the words when the chip is clicked, and makes them pulse', async () => {
    renderInbox(thread())

    const mark = await screen.findByText('dirty', { selector: 'mark' })
    const scrollTo = layOut(mark)

    vi.useFakeTimers()
    fireEvent.click(screen.getByRole('button', { name: 'Complaint: show where in the conversation' }))

    // 600px down the list, put in the middle of its 300px.
    expect(scrollTo).toHaveBeenCalledWith({ top: 600 - 140, behavior: 'smooth' })
    expect(mark).toHaveClass('flag-mark--pulse')

    vi.advanceTimersByTime(1600)
    expect(mark).not.toHaveClass('flag-mark--pulse')
  })

  it('jumps rather than glides for a reader who asked for less motion', async () => {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('reduce'), media: query }))
    renderInbox(thread())

    const mark = await screen.findByText('dirty', { selector: 'mark' })
    const scrollTo = layOut(mark)

    fireEvent.click(screen.getByRole('button', { name: 'Complaint: show where in the conversation' }))

    expect(scrollTo).toHaveBeenCalledWith(expect.objectContaining({ behavior: 'auto' }))
  })

  it('leaves a tag with nothing to point at as a plain chip that says so', async () => {
    renderInbox(thread())

    await screen.findByText('dirty', { selector: 'mark' })

    const tags = within(screen.getByLabelText('What this conversation is about'))

    expect(tags.getByRole('button', { name: /Complaint/ })).toBeInTheDocument()
    expect(tags.queryByRole('button', { name: /Review risk/ })).toBeNull()
    expect(tags.getByTitle('Nothing in the messages to point at. Based on: Rated 3/5.')).toHaveTextContent(
      'Review risk (nothing in the messages to point at)',
    )
  })

  it('leads the hand-over’s chip to the message the agent was unsure of', async () => {
    renderInbox(
      thread({
        topics: [],
        needs_human: {
          since: '2030-01-01T10:00:00+00:00',
          reason: 'The agent was 40% sure, below this property’s floor of 75%.',
          evidence: { message_id: 'msg_guest', start: null, length: null, text: null, kind: 'unsure' },
        },
      }),
    )

    const button = await screen.findByRole('button', { name: 'Needs help: show where in the conversation' })
    const mark = document.querySelector<HTMLElement>('mark[data-flags="needs_help"]')

    expect(mark).not.toBeNull()
    expect(mark).toHaveClass('flag-mark--whole')
    expect(mark).toHaveTextContent(BODY)
    expect(mark?.getAttribute('title')).toContain('the agent was unsure about this message')

    const scrollTo = layOut(mark as HTMLElement)
    fireEvent.click(button)

    expect(scrollTo).toHaveBeenCalled()
  })

  it('leaves a thread with no words to mark exactly as it was', async () => {
    renderInbox(thread({ topics: [{ key: 'review_risk', label: 'Review risk', reason: 'Rated 3/5', evidence: null }] }))

    await screen.findByText(BODY)

    expect(document.querySelector('mark')).toBeNull()
    expect(screen.queryByRole('button', { name: /show where/ })).toBeNull()
  })
})
