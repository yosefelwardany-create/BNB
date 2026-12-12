import type { ReactNode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { InboxPage } from '@/pages/InboxPage'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import type { Conversation, Message } from '@/api/types'
import { RELEASE_EVENT, useStickToBottom } from '@/lib/useStickToBottom'

/**
 * Round 7's flags: each mark names its flag and has its own colour and line,
 * the chip wears the same line, a legend says what the marks look like, and
 * a chip visits its marks one after another ("2 of 3"), moving focus to each
 * without the thread snapping back to its latest message. Names are invented.
 */
const FIRST = 'The bathroom was dirty on arrival.'
const SECOND = 'Still dirty this morning, and I would like a refund.'

const EARLY = message({ id: 'msg_a', direction: 'inbound', author_type: 'guest', author_name: 'Lea Example', body: FIRST })
const LATE = message({ id: 'msg_b', direction: 'inbound', author_type: 'guest', author_name: 'Lea Example', body: SECOND })
const OURS = message({ id: 'msg_c', body: 'So sorry: dirty towels will be swapped today.' })

function words(text: string, of: Message) {
  return { message_id: of.id, start: Array.from(of.body.slice(0, of.body.indexOf(text))).length, length: text.length, text, kind: 'words' as const }
}

function thread(overrides: Partial<Conversation> = {}): Conversation {
  return conversation({
    messages: [EARLY, LATE, OURS],
    topics: [
      { key: 'complaint', label: 'Complaint', reason: 'Mentions dirty', evidence: words('dirty', LATE) },
      { key: 'money_claim', label: 'Money claim', reason: 'Mentions refund', evidence: words('refund', LATE) },
      { key: 'review_risk', label: 'Review risk', reason: 'Rated 3/5', evidence: null },
    ],
    ...overrides,
  })
}

function renderInbox(...threads: Conversation[]) {
  let call = 0

  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations/summary': { body: { data: {} } },
    'GET conversations': { body: page([conversation()]) },
    'GET conversations/con_1': () => ({ body: { data: threads[Math.min(call++, threads.length - 1)] } }),
    'GET conversations/con_1/scheduled': { body: { data: [] } },
    'GET conversations/con_1/reply-suggestions': { body: { data: null } },
  })

  renderWithProviders(<InboxPage />)

  return server
}

function marks(key: string): HTMLElement[] {
  return Array.from(document.querySelectorAll<HTMLElement>(`.inbox__messages [data-flags~="${key}"]`))
}

afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

describe('marks that explain themselves', () => {
  it('names each mark’s flag, with its own colour and line, the same on its chip and in the legend', async () => {
    renderInbox(thread())

    await waitFor(() => expect(marks('complaint')).toHaveLength(2))

    const [complaint] = marks('complaint')
    expect(complaint).toHaveAttribute('data-label', 'Complaint')
    expect(complaint).toHaveClass('flag-mark--indigo', 'flag-mark--line-double')

    const [money] = marks('money_claim')
    expect(money).toHaveTextContent(/^refund$/)
    expect(money).toHaveAttribute('data-label', 'Money claim')
    expect(money).toHaveClass('flag-mark--emerald', 'flag-mark--line-dashed')

    // The guest's words are as written: the name is drawn, not inserted.
    expect(screen.getByText(/Still/)).toHaveTextContent(SECOND)
    // Our own reply is not the guest's words, and is not marked.
    expect(screen.getByText(/towels/).querySelector('mark')).toBeNull()

    const tags = within(screen.getByLabelText('What this conversation is about'))
    const chip = tags.getByRole('button', { name: 'Complaint: show where in the conversation' })
    expect(chip.querySelector('.flag-chip__look--double')).not.toBeNull()
    expect(chip).toHaveTextContent('Complaint2')

    const legend = tags.getByRole('note', { name: 'How marked words look' })
    expect(legend).toHaveTextContent('Marked in the chat:')
    expect(legend).toHaveTextContent('Complaint')
    expect(legend).toHaveTextContent('Money claim')
    expect(legend).not.toHaveTextContent('Review risk')
    expect(legend.querySelector('.flag-mark--line-dashed.flag-mark--emerald')).not.toBeNull()
  })
})

describe('a chip going to its marks', () => {
  it('visits each mark in turn, says which of how many, moves focus there and comes back on Escape', async () => {
    renderInbox(thread())

    await waitFor(() => expect(marks('complaint')).toHaveLength(2))
    const [first, second] = marks('complaint') as [HTMLElement, HTMLElement]
    const list = first.closest<HTMLElement>('.inbox__messages')!
    const released = vi.fn()
    list.addEventListener(RELEASE_EVENT, released)

    const chip = screen.getByRole('button', { name: 'Complaint: show where in the conversation' })

    fireEvent.click(chip)
    expect(first).toHaveClass('flag-mark--pulse')
    expect(first).toHaveFocus()
    expect(chip).toHaveTextContent('1 of 2')
    expect(chip).toHaveAccessibleDescription('Complaint, 1 of 2')
    expect(released).toHaveBeenCalledTimes(1)

    fireEvent.click(chip)
    expect(second).toHaveClass('flag-mark--pulse')
    expect(first).not.toHaveClass('flag-mark--pulse')
    expect(second).toHaveFocus()
    expect(chip).toHaveTextContent('2 of 2')

    // Escape in the chat comes back to the chip, and the next click wraps.
    fireEvent.keyDown(second, { key: 'Escape' })
    expect(chip).toHaveFocus()
    fireEvent.click(chip)
    expect(first).toHaveFocus()
    expect(chip).toHaveTextContent('1 of 2')
  })

  it('says so and loads the thread again when the message a flag points at is not loaded', async () => {
    const missing = thread({
      messages: [OURS],
      topics: [{ key: 'complaint', label: 'Complaint', reason: 'Mentions dirty', evidence: words('dirty', LATE) }],
    })
    const server = renderInbox(missing, thread())

    const chip = await screen.findByRole('button', { name: 'Complaint: load the message it points at' })
    fireEvent.click(chip)

    expect(await screen.findByText('Loading the flagged message…')).toBeInTheDocument()
    await waitFor(() => expect(server.callsTo('GET', 'conversations/con_1').length).toBeGreaterThanOrEqual(2))

    const button = await screen.findByRole('button', { name: 'Complaint: show where in the conversation' })
    await waitFor(() => expect(marks('complaint')[0]).toHaveFocus())
    expect(button).toHaveTextContent('1 of 2')
  })

  it('explains when the message is still not there after loading', async () => {
    const missing = thread({
      messages: [OURS],
      topics: [{ key: 'complaint', label: 'Complaint', reason: 'Mentions dirty', evidence: words('dirty', LATE) }],
    })
    renderInbox(missing, missing)

    fireEvent.click(await screen.findByRole('button', { name: 'Complaint: load the message it points at' }))

    expect(await screen.findByText('The message this points at is no longer in this conversation.')).toBeInTheDocument()
  })
})

function Chat({ children }: { children: ReactNode }) {
  const stick = useStickToBottom<HTMLDivElement>()

  return (
    <div ref={stick} data-testid="chat">
      {children}
    </div>
  )
}

describe('the thread holding at its latest message', () => {
  it('lets a flag take the reader up the thread without snapping back when something arrives', async () => {
    const { rerender } = render(
      <Chat>
        <p>one</p>
      </Chat>,
    )
    const chat = screen.getByTestId('chat')
    Object.defineProperty(chat, 'scrollHeight', { value: 1000, configurable: true })
    Object.defineProperty(chat, 'clientHeight', { value: 300, configurable: true })

    // Held at the end: a new message brings it back there.
    chat.scrollTop = 0
    rerender(
      <Chat>
        <p>one</p>
        <p>two</p>
      </Chat>,
    )
    await waitFor(() => expect(chat.scrollTop).toBe(1000))

    // Released by a flag's chip and moved up: a new message leaves it there.
    chat.dispatchEvent(new CustomEvent(RELEASE_EVENT))
    chat.scrollTop = 120
    rerender(
      <Chat>
        <p>one</p>
        <p>two</p>
        <p>three</p>
      </Chat>,
    )
    await new Promise((resolve) => setTimeout(resolve, 0))
    expect(chat.scrollTop).toBe(120)
  })
})
