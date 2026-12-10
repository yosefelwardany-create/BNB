import { describe, vi, expect, it } from 'vitest'
import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InboxPage } from '@/pages/InboxPage'
import type { ReplySuggestions, Reservation } from '@/api/types'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'

/**
 * The agent's three suggested replies, in the inbox.
 *
 * They appear only where the agent did not answer, each is the person's to
 * change before it goes, and nothing reaches the guest without a click. The
 * part the agent learns from is which option went and in what words, so every
 * way of sending one has to say so — the card's own Send, and the composer
 * after "Use".
 */
const OPTIONS = [
  'Street parking is free after 6pm, right outside.',
  'There is a public car park on Mill Lane, two minutes away.',
  'Will you be arriving by car? I can send directions to the nearest space.',
] as const

function suggestions(overrides: Partial<ReplySuggestions> = {}): ReplySuggestions {
  return {
    id: 'sug_1',
    conversation_id: 'con_1',
    guest_message_id: 'msg_1',
    status: 'ready',
    trigger: 'held',
    options: [...OPTIONS],
    error: null,
    is_simulated: false,
    generated_at: '2025-06-01T10:06:00+00:00',
    answered: false,
    attempts: 1,
    can_regenerate: true,
    ...overrides,
  }
}

const HELD = message({
  id: 'msg_1',
  direction: 'inbound',
  author_type: 'guest',
  author_name: 'Marta Silva',
  body: 'Is there parking near the flat?',
  automatic_reply: { status: 'held', detail: 'The agent was not sure enough to send this.' },
})

/** An Airbnb inquiry not yet answered: dates asked about, nothing booked. */
const INQUIRY: Reservation = {
  id: 'res_1',
  confirmation_code: 'HB-000036',
  inquiry_answer: { sent: null, can_preapprove: true, can_offer: true, reason: null },
  status: 'inquiry',
  status_label: 'Inquiry',
  status_colour: 'sky',
  blocks_inventory: false,
  source: 'channex',
  property_id: 'prp_1',
  listing_id: null,
  unit_id: null,
  guest_id: 'gst_1',
  stay: {
    check_in_date: '2025-07-01',
    check_out_date: '2025-07-04',
    nights: 3,
    check_in_time: null,
    check_out_time: null,
    days_until_arrival: 30,
  },
  guests: { adults: 2, children: null, infants: null, pets: null, total: 2 },
  currency: 'CAD',
  financials: {
    accommodation: null,
    fees: null,
    taxes: null,
    discounts: null,
    grand_total: null,
    paid: null,
    refunded: null,
    balance_due: null,
    average_daily_rate: null,
  },
  booked_at: null,
  created_at: null,
}

function renderThread({
  messages = [HELD],
  offered = suggestions(),
  needsHuman = null,
  reservation = null,
  permissions = ['messages.view', 'messages.send'],
}: {
  messages?: ReturnType<typeof message>[]
  offered?: ReplySuggestions | null
  needsHuman?: { since: string; reason: string | null } | null
  reservation?: Reservation | null
  permissions?: string[]
} = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations': { body: page([conversation()]) },
    'GET conversations/con_1': { body: { data: conversation({ messages, needs_human: needsHuman, reservation }) } },
    'GET conversations/con_1/reply-suggestions': { body: { data: offered } },
  })

  renderWithProviders(<InboxPage />)

  return server
}

async function cards() {
  return screen.findByRole('region', { name: 'Suggested replies' })
}

describe('suggested replies', () => {
  it('offers three under the held notice, as choices rather than messages', async () => {
    renderThread()

    const region = await cards()

    for (const option of OPTIONS) {
      expect(within(region).getByText(option)).toBeInTheDocument()
    }
    expect(within(region).getByText(/nothing is sent until you choose/)).toBeInTheDocument()

    // Attached to the question they answer, not floating as a fourth message.
    expect(region.closest('.bubble')).toBeNull()
    expect(region.previousElementSibling).toHaveClass('bubble')
  })

  it('turns an option into a text box on a click, and keeps what is typed', async () => {
    const user = userEvent.setup()
    renderThread()

    const region = await cards()
    await user.click(within(region).getByText(OPTIONS[1]))

    const box = within(region).getByRole('textbox', { name: 'Suggestion 2' })
    expect(box).toHaveValue(OPTIONS[1])

    await user.clear(box)
    await user.type(box, 'The car park on Mill Lane is free overnight.')

    expect(box).toHaveValue('The car park on Mill Lane is free overnight.')
    expect(within(region).getByText('edited')).toBeInTheDocument()
  })

  it('sends an option as edited, saying which one it was', async () => {
    const user = userEvent.setup()
    const server = renderThread()
    server.on('POST conversations/con_1/messages', { status: 201, body: { data: message() } })

    const region = await cards()
    await user.click(within(region).getByText(OPTIONS[1]))
    const box = within(region).getByRole('textbox', { name: 'Suggestion 2' })
    await user.clear(box)
    await user.type(box, 'The car park on Mill Lane is free overnight.')

    expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(0)

    await user.click(within(region).getByRole('button', { name: 'Send suggestion 2' }))

    const [call] = server.callsTo('POST', 'conversations/con_1/messages')
    expect(call?.body).toEqual({
      body: 'The car park on Mill Lane is free overnight.',
      suggestion_id: 'sug_1',
      picked_index: 1,
    })
  })

  it('shows on the card why a send was refused', async () => {
    const user = userEvent.setup()
    const server = renderThread()
    server.on('POST conversations/con_1/messages', {
      status: 422,
      body: { message: 'The channel refused the message.', errors: {} },
    })

    const region = await cards()
    await user.click(within(region).getByRole('button', { name: 'Send suggestion 1' }))

    expect(await within(region).findByRole('alert')).toHaveTextContent('The channel refused the message.')
  })

  it('puts an option into the composer with "Use", and the composer’s send still says which', async () => {
    const user = userEvent.setup()
    const server = renderThread()
    server.on('POST conversations/con_1/messages', { status: 201, body: { data: message() } })

    const region = await cards()
    await user.click(within(region).getByRole('button', { name: 'Use suggestion 3' }))

    const composer = screen.getByPlaceholderText('Reply to the guest…')
    expect(composer).toHaveValue(OPTIONS[2])
    expect(composer).toHaveFocus()

    await user.type(composer, ' It is about a minute away.')
    await user.click(screen.getByRole('button', { name: 'Send' }))

    const [call] = server.callsTo('POST', 'conversations/con_1/messages')
    expect(call?.body).toEqual({
      body: `${OPTIONS[2]} It is about a minute away.`,
      suggestion_id: 'sug_1',
      picked_index: 2,
    })
  })

  it('records a reply somebody wrote themselves with the three in front of them', async () => {
    const user = userEvent.setup()
    const server = renderThread()
    server.on('POST conversations/con_1/messages', { status: 201, body: { data: message() } })

    await cards()
    await user.type(screen.getByPlaceholderText('Reply to the guest…'), 'Yes, bay 4 is yours.')
    await user.click(screen.getByRole('button', { name: 'Send' }))

    const [call] = server.callsTo('POST', 'conversations/con_1/messages')
    expect(call?.body).toEqual({ body: 'Yes, bay 4 is yours.', suggestion_id: 'sug_1', picked_index: null })
  })

  it('says why there are none when they could not be prepared, and offers to try again', async () => {
    const user = userEvent.setup()
    const server = renderThread({
      offered: suggestions({
        status: 'failed',
        options: [],
        error: 'The agent offered 2 different replies, not 3 different ones.',
      }),
    })
    server.on('POST conversations/con_1/reply-suggestions/regenerate', {
      status: 202,
      body: { data: suggestions({ status: 'pending', options: [] }) },
    })

    const region = await cards()
    expect(
      within(region).getByText(
        'Suggestions could not be prepared: The agent offered 2 different replies, not 3 different ones.',
      ),
    ).toBeInTheDocument()

    await user.click(within(region).getByRole('button', { name: /Try again/ }))

    expect(server.callsTo('POST', 'conversations/con_1/reply-suggestions/regenerate')).toHaveLength(1)
  })

  it('says they are being prepared while the agent is still writing them', async () => {
    renderThread({ offered: suggestions({ status: 'pending', options: [], generated_at: null }) })

    const region = await cards()

    expect(within(region).getByText(/is preparing three replies/)).toBeInTheDocument()
    expect(within(region).queryByRole('button', { name: /Send suggestion/ })).toBeNull()
  })

  it('sits under the hand-off banner when no held message is in the thread', async () => {
    renderThread({
      messages: [{ ...HELD, automatic_reply: undefined }],
      offered: suggestions({ trigger: 'handed_off' }),
      needsHuman: { since: '2025-06-01T10:06:00+00:00', reason: 'The guest asked for a person.' },
    })

    const region = await cards()

    expect(region).toHaveClass('suggestions--under-banner')
    expect(region.previousElementSibling).toHaveClass('inbox__handoff')
  })

  // The thread panel fills the window and the conversation scrolls inside it.
  // A handed-off inquiry stacks the inquiry answer, the hand-off banner and the
  // three cards above the conversation: they sit in a block of their own, at
  // most part of the panel and scrolling by itself, so the messages under it
  // always have the room that is left.
  it('scrolls the inquiry answer, the hand-off banner and the cards with the conversation, after its last message', async () => {
    renderThread({
      messages: [{ ...HELD, automatic_reply: undefined }],
      offered: suggestions({ trigger: 'handed_off' }),
      needsHuman: { since: '2025-06-01T10:06:00+00:00', reason: 'The guest asked for a person.' },
      reservation: INQUIRY,
    })

    const region = await cards()
    const body = region.closest('.inbox__notices-body')
    expect(body).not.toBeNull()

    const answer = screen.getByRole('region', { name: 'Answer this inquiry' })
    const handoff = screen.getByText('The agent handed this conversation to you.').closest('.inbox__handoff')

    // In the order they had.
    const children = Array.from(body?.children ?? [])
    expect(children.slice(0, 3)).toEqual([answer, handoff, region])

    // Inside the one scrolling conversation, after the messages: what to do
    // next sits where the conversation ends, just above the composer.
    const conversationList = body?.closest('.inbox__messages')
    expect(conversationList).not.toBeNull()
    expect(conversationList?.firstElementChild).toHaveClass('bubble')
    expect(conversationList?.lastElementChild).toHaveClass('inbox__notices')

    // The panel itself is a header, the conversation and the composer: one
    // part of it scrolls, never several.
    const panel = region.closest('.inbox__thread') as HTMLElement
    expect(Array.from(panel.children).map((child) => child.className.split(' ')[0])).toEqual([
      'inbox__thread-header',
      'inbox__messages',
      'inbox__composer',
    ])
  })

  it('puts the latest message at the top when what follows it would push it out of view', async () => {
    // A 300px conversation holding 1200px: the last message starts 400px in,
    // and the cards to act on fill the rest.
    const list = { top: 100, height: 300 }
    const restore = [
      vi.spyOn(HTMLElement.prototype, 'scrollHeight', 'get').mockReturnValue(1200),
      vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(list.height),
      vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
        // A message moves up as the list scrolls, as on a real screen.
        const scrolled = (document.querySelector('.inbox__messages') as HTMLElement | null)?.scrollTop ?? 0
        const top = this.classList.contains('inbox__messages') ? list.top : this.classList.contains('bubble') ? 500 - scrolled : 0
        const height = this.classList.contains('inbox__messages') ? list.height : this.classList.contains('bubble') ? 60 : 0

        return { top, height, bottom: top + height, left: 0, right: 0, width: 0, x: 0, y: top, toJSON: () => ({}) } as DOMRect
      }),
    ]

    try {
      renderThread()

      await cards()

      const messages = document.querySelector('.inbox__messages') as HTMLElement
      // Not the very end (900): the message, with a little air above it.
      expect(messages.scrollTop).toBe(384)
    } finally {
      restore.forEach((spy) => spy.mockRestore())
    }
  })

  it('opens a conversation at its latest message', async () => {
    const height = vi.spyOn(HTMLElement.prototype, 'scrollHeight', 'get').mockReturnValue(1200)

    try {
      renderThread()

      await cards()

      const list = document.querySelector('.inbox__messages') as HTMLElement
      expect(list.scrollTop).toBe(1200)
    } finally {
      height.mockRestore()
    }
  })

  it('folds the notices away to read the conversation, and back', async () => {
    renderThread({
      messages: [{ ...HELD, automatic_reply: undefined }],
      offered: suggestions({ trigger: 'handed_off' }),
      needsHuman: { since: '2025-06-01T10:06:00+00:00', reason: 'The guest asked for a person.' },
      reservation: INQUIRY,
    })
    const user = userEvent.setup()

    const region = await cards()
    const handoff = screen.getByText('The agent handed this conversation to you.')
    expect(region).toBeVisible()

    await user.click(screen.getByRole('button', { name: 'Hide notices' }))
    expect(handoff).not.toBeVisible()
    expect(region).not.toBeVisible()
    // Folded away, not gone: what was typed into a card is still there.
    expect(screen.getByRole('button', { name: 'Show notices' })).toHaveAttribute('aria-expanded', 'false')

    await user.click(screen.getByRole('button', { name: 'Show notices' }))
    expect(handoff).toBeVisible()
    expect(region).toBeVisible()
  })

  it('goes once somebody has answered the guest', async () => {
    renderThread({ offered: suggestions({ answered: true }) })

    await screen.findByText(/Not sent — the agent held this for you/)

    expect(screen.queryByRole('region', { name: 'Suggested replies' })).toBeNull()
  })

  it('lets somebody who may only read see them, but not send or edit them', async () => {
    renderThread({ permissions: ['messages.view'] })

    const region = await cards()

    expect(within(region).getByText(OPTIONS[0])).toBeInTheDocument()
    expect(within(region).queryByRole('button', { name: /Use suggestion|Send suggestion/ })).toBeNull()
    expect(screen.queryByRole('textbox')).toBeNull()
  })

  it('is not asked for on a thread the agent answered', async () => {
    const server = renderThread({ messages: [message()] })

    await screen.findByText('Your keys are in the lockbox by the door.')

    expect(server.callsTo('GET', 'conversations/con_1/reply-suggestions')).toHaveLength(0)
  })
})
