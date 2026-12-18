import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient } from '@tanstack/react-query'
import { InboxPage } from '@/pages/InboxPage'
import type { Conversation, HeldDraft, Message, ReplySuggestions } from '@/api/types'
import { clearDraftsAfterSend } from '@/components/inbox/draftsAfterSend'
import { HUB_QUERY_KEY } from '@/lib/agentHub'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi, type ApiStub, type StubbedResponse } from '@/test/server'

/**
 * Round 11: a reply that goes to the guest takes the drafts written before it
 * off the thread: the replies the agent held for review and the ones it
 * suggested, whichever way the reply was sent. The server puts them away, so
 * a reload and every other device agree; the thread takes them off at once,
 * before it has been read again. A note, or a reply the channel refused,
 * leaves them where they are.
 *
 * Every name here is made up.
 */
const PARKING = 'Street parking is free after 6pm.'
const CHECK_IN = 'Check-in is from 3pm, and the lockbox code comes the day before.'
const TYPED = 'Metered parking on Rua da Prata, two minutes away.'
const OPTIONS = [
  'There is a public car park on Mill Lane.',
  'Will you be arriving by car? I can send directions.',
  'Parking is on the street, free in the evening.',
] as const

const HELD = { status: 'held', detail: 'The agent was not sure enough to send this.' }

function guest(id: string, body: string, at: string): Message {
  return message({
    id,
    direction: 'inbound',
    author_type: 'guest',
    author_name: 'Marta Example',
    body,
    automatic_reply: HELD,
    created_at: at,
    sent_at: at,
  })
}

const FIRST = guest('msg_1', 'Is there parking near the flat?', '2025-06-01T10:05:00+00:00')
const SECOND = guest('msg_3', 'And what time can we check in?', '2025-06-01T10:07:00+00:00')

function heldDraft(overrides: Partial<HeldDraft> = {}): HeldDraft {
  return {
    reply: PARKING,
    reason: 'The agent was not sure enough to send this.',
    for_message_id: 'msg_1',
    is_simulated: false,
    state: 'pending',
    sent_message_id: null,
    edited: null,
    delivery_simulated: null,
    by: null,
    at: null,
    last_failure: null,
    dismissed: false,
    ...overrides,
  }
}

function note(id: string, draft: HeldDraft, at: string): Message {
  return message({
    id,
    direction: 'internal',
    transport: 'internal',
    is_internal_note: true,
    author_type: 'user',
    author_name: null,
    sender: { kind: 'bot', label: 'Agent' },
    body: `Automatic reply held for review: ${draft.reason}\n\nDraft:\n${draft.reply}`,
    delivery: null,
    held_draft: draft,
    created_at: at,
    sent_at: null,
  })
}

const PARKING_DRAFT = heldDraft()
const CHECK_IN_DRAFT = heldDraft({ reply: CHECK_IN, for_message_id: 'msg_3' })
const PARKING_NOTE = note('msg_2', PARKING_DRAFT, '2025-06-01T10:06:00+00:00')
const CHECK_IN_NOTE = note('msg_4', CHECK_IN_DRAFT, '2025-06-01T10:08:00+00:00')

/** The note as the server reads it once a later reply put its draft away. */
const PARKING_PUT_AWAY = note(
  'msg_2',
  heldDraft({ state: 'superseded', at: '2025-06-01T10:10:00+00:00', dismissed: true }),
  '2025-06-01T10:06:00+00:00',
)

/** The reply that went, at 10:10. */
function reply(overrides: Partial<Message> = {}): Message {
  return message({
    id: 'msg_9',
    body: TYPED,
    status: 'sent',
    delivery: { transport: 'channel', simulated: false, reason: null, fallback_from: null },
    created_at: '2025-06-01T10:10:00+00:00',
    sent_at: '2025-06-01T10:10:00+00:00',
    ...overrides,
  })
}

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

function renderThread(messages: Message[], offered: ReplySuggestions | null = suggestions()): ApiStub {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations': { body: page([conversation()]) },
    'GET conversations/con_1': { body: { data: conversation({ messages }) } },
    'GET conversations/con_1/reply-suggestions': { body: { data: offered } },
    'GET conversations/con_1/scheduled': { body: { data: [] } },
  })

  renderWithProviders(<InboxPage />)

  return server
}

/**
 * Hold the thread and its suggestions in flight when they are read again, so
 * what shows meanwhile is what this screen did by itself. The returned
 * function gives them the server's answer.
 */
function holdRereads(server: ApiStub): (thread: Message[], offered: ReplySuggestions | null) => void {
  let answer: (value: [Message[], ReplySuggestions | null]) => void = () => undefined
  const answered = new Promise<[Message[], ReplySuggestions | null]>((resolve) => {
    answer = resolve
  })

  server.on(
    'GET conversations/con_1',
    (): Promise<StubbedResponse> => answered.then(([thread]) => ({ body: { data: conversation({ messages: thread }) } })),
  )
  server.on(
    'GET conversations/con_1/reply-suggestions',
    (): Promise<StubbedResponse> => answered.then(([, offered]) => ({ body: { data: offered } })),
  )

  return (thread, offered) => answer([thread, offered])
}

const region = () => screen.queryByRole('region', { name: 'Suggested replies' })

/** The suggestions once a reply answered the message they were for. */
const ANSWERED = suggestions({ status: 'dismissed', answered: true })

describe('drafts after a reply goes to the guest', () => {
  it('takes the held reply and the suggestions off at once when somebody types a reply, and they stay off', async () => {
    const user = userEvent.setup()
    const server = renderThread([FIRST, PARKING_NOTE])
    server.on('POST conversations/con_1/messages', { status: 201, body: { data: reply(), notice: null } })

    expect(await screen.findByText(PARKING)).toBeInTheDocument()
    expect(await screen.findByRole('region', { name: 'Suggested replies' })).toBeInTheDocument()
    const reread = holdRereads(server)

    await user.type(screen.getByPlaceholderText(/Reply to the guest/), TYPED)
    await user.click(screen.getByRole('button', { name: 'Send' }))

    // Gone before the thread has been read again.
    await waitFor(() => expect(screen.queryByText(PARKING)).not.toBeInTheDocument())
    expect(region()).toBeNull()
    expect(screen.queryByRole('button', { name: 'Send draft' })).toBeNull()
    expect(server.callsTo('GET', 'conversations/con_1').length).toBeGreaterThan(1)

    // And the server's answer keeps them away.
    reread([FIRST, PARKING_PUT_AWAY, reply()], ANSWERED)

    expect(await screen.findByText(TYPED)).toBeInTheDocument()
    expect(screen.queryByText(PARKING)).not.toBeInTheDocument()
    expect(region()).toBeNull()
  })

  it('sends one held reply, marks it sent, and takes the other one away', async () => {
    const user = userEvent.setup()
    const server = renderThread([FIRST, PARKING_NOTE, SECOND, CHECK_IN_NOTE], suggestions({ guest_message_id: 'msg_3' }))
    const sent = heldDraft({
      reply: CHECK_IN,
      for_message_id: 'msg_3',
      state: 'sent',
      sent_message_id: 'msg_9',
      by: 'Ana Ferreira',
      at: '2025-06-01T10:10:00+00:00',
      edited: false,
      delivery_simulated: false,
    })
    server.on('POST conversations/con_1/messages', {
      status: 201,
      body: { data: reply({ body: CHECK_IN, is_ai_generated: true }), notice: null, held_draft: sent },
    })

    const bubble = (await screen.findByText(CHECK_IN)).closest('.bubble') as HTMLElement
    expect(screen.getByText(PARKING)).toBeInTheDocument()
    expect(await screen.findByRole('region', { name: 'Suggested replies' })).toBeInTheDocument()
    const reread = holdRereads(server)

    await user.click(within(bubble).getByRole('button', { name: 'Send draft' }))

    const [call] = server.callsTo('POST', 'conversations/con_1/messages')
    expect(call?.body).toEqual({ body: CHECK_IN, held_draft_id: 'msg_4' })

    // The older draft and the suggestions go at once; the one sent is left
    // for its own send to mark.
    await waitFor(() => expect(screen.queryByText(PARKING)).not.toBeInTheDocument())
    expect(region()).toBeNull()

    reread(
      [FIRST, PARKING_PUT_AWAY, SECOND, note('msg_4', sent, '2025-06-01T10:08:00+00:00'), reply({ body: CHECK_IN, is_ai_generated: true })],
      suggestions({ guest_message_id: 'msg_3', status: 'used', answered: true }),
    )

    expect(await screen.findByText(/Sent to the guest by Ana Ferreira/)).toBeInTheDocument()
    expect(screen.queryByText(PARKING)).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Send draft' })).toBeNull()
    expect(region()).toBeNull()
  })

  it('takes the held reply away when one of the suggestions is sent', async () => {
    const user = userEvent.setup()
    const server = renderThread([FIRST, PARKING_NOTE])
    server.on('POST conversations/con_1/messages', {
      status: 201,
      body: { data: reply({ body: OPTIONS[0], is_ai_generated: true }), notice: null },
    })

    expect(await screen.findByText(PARKING)).toBeInTheDocument()
    const cards = await screen.findByRole('region', { name: 'Suggested replies' })
    const reread = holdRereads(server)

    await user.click(within(cards).getByRole('button', { name: 'Send suggestion 1' }))

    await waitFor(() => expect(screen.queryByText(PARKING)).not.toBeInTheDocument())
    expect(region()).toBeNull()

    reread([FIRST, PARKING_PUT_AWAY, reply({ body: OPTIONS[0], is_ai_generated: true })], suggestions({ status: 'used', answered: true }))

    expect(await screen.findByText(OPTIONS[0])).toBeInTheDocument()
    expect(screen.queryByText(PARKING)).not.toBeInTheDocument()
    expect(region()).toBeNull()
  })

  it('leaves the drafts where they are after a note', async () => {
    const user = userEvent.setup()
    const server = renderThread([FIRST, PARKING_NOTE])
    const written = message({
      id: 'msg_9',
      direction: 'internal',
      transport: 'internal',
      is_internal_note: true,
      body: 'Asked the owner about the garage.',
      delivery: null,
      created_at: '2025-06-01T10:10:00+00:00',
      sent_at: '2025-06-01T10:10:00+00:00',
    })
    server.on('POST conversations/con_1/notes', { status: 201, body: { data: written } })

    expect(await screen.findByText(PARKING)).toBeInTheDocument()
    await screen.findByRole('region', { name: 'Suggested replies' })
    server.on('GET conversations/con_1', { body: { data: conversation({ messages: [FIRST, PARKING_NOTE, written] }) } })

    await user.click(screen.getByLabelText(/Internal note/))
    await user.type(screen.getByPlaceholderText(/A note for colleagues/), 'Asked the owner about the garage.')
    await user.click(screen.getByRole('button', { name: 'Add note' }))

    expect(await screen.findByText('Asked the owner about the garage.')).toBeInTheDocument()
    expect(screen.getByText(PARKING)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Send draft' })).toBeInTheDocument()
    expect(region()).not.toBeNull()
  })

  it('leaves the drafts where they are when the channel refuses the reply', async () => {
    const user = userEvent.setup()
    const server = renderThread([FIRST, PARKING_NOTE])
    const refused = reply({
      status: 'failed',
      sent_at: null,
      failed_at: '2025-06-01T10:10:00+00:00',
      failure_reason: 'The channel did not take the message.',
    })
    server.on('POST conversations/con_1/messages', { status: 201, body: { data: refused, notice: null } })

    expect(await screen.findByText(PARKING)).toBeInTheDocument()
    await screen.findByRole('region', { name: 'Suggested replies' })
    server.on('GET conversations/con_1', { body: { data: conversation({ messages: [FIRST, PARKING_NOTE, refused] }) } })

    await user.type(screen.getByPlaceholderText(/Reply to the guest/), TYPED)
    await user.click(screen.getByRole('button', { name: 'Send' }))

    expect(await screen.findByText(TYPED)).toBeInTheDocument()
    expect(screen.getByText(PARKING)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Send draft' })).toBeInTheDocument()
    expect(region()).not.toBeNull()
  })
})

describe('clearDraftsAfterSend', () => {
  function cached(client: QueryClient): [string, string | null][] {
    const thread = client.getQueryData<{ data: Conversation }>(['conversation', 'con_1'])

    return (thread?.data.messages ?? []).map((item) => [item.id, item.held_draft?.state ?? null])
  }

  it('leaves a draft for a question asked after the reply went, and reads the counts again', () => {
    const client = new QueryClient()
    client.setQueryData(['conversation', 'con_1'], { data: conversation({ messages: [FIRST, PARKING_NOTE, SECOND, CHECK_IN_NOTE] }) })
    client.setQueryData(['dashboard', 'summary'], { data: {} })
    client.setQueryData(HUB_QUERY_KEY, { data: {} })

    // Recorded at 10:12 as delivered at 10:06:30, before the second question.
    clearDraftsAfterSend(
      client,
      'con_1',
      reply({ status: 'delivered', sent_at: '2025-06-01T10:06:30+00:00', created_at: '2025-06-01T10:12:00+00:00' }),
    )

    expect(cached(client)).toEqual([
      ['msg_1', null],
      ['msg_2', 'superseded'],
      ['msg_3', null],
      ['msg_4', 'pending'],
    ])
    expect(client.getQueryState(['dashboard', 'summary'])?.isInvalidated).toBe(true)
    expect(client.getQueryState(HUB_QUERY_KEY)?.isInvalidated).toBe(true)
  })

  it('changes nothing for a note, a refused reply, or the draft being sent', () => {
    const client = new QueryClient()
    client.setQueryData(['conversation', 'con_1'], { data: conversation({ messages: [FIRST, PARKING_NOTE] }) })

    clearDraftsAfterSend(client, 'con_1', reply({ direction: 'internal', is_internal_note: true }))
    clearDraftsAfterSend(client, 'con_1', reply({ status: 'failed', sent_at: null }))
    clearDraftsAfterSend(client, 'con_1', reply(), 'msg_2')

    expect(cached(client)).toEqual([
      ['msg_1', null],
      ['msg_2', 'pending'],
    ])
  })
})
