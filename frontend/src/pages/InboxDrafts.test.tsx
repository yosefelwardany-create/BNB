import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InboxPage } from '@/pages/InboxPage'
import type { HeldDraft, Message, ReplyLearning } from '@/api/types'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi, type ApiStub } from '@/test/server'

/**
 * The reply the agent held for review, in the inbox: Send, Edit and Discard
 * on the note that keeps it, and afterwards a small "anything new to learn?"
 * prompt under the reply it became.
 *
 * Nothing is sent without a click on Send, nothing is saved to the knowledge
 * base without a click on Save, and the prompt does not appear at all when
 * there is nothing to learn or the person may not change the property.
 */
const DRAFT_TEXT = 'Street parking is free after 6pm.'

const QUESTION = message({
  id: 'msg_1',
  direction: 'inbound',
  author_type: 'guest',
  author_name: 'Marta Example',
  body: 'Is there parking near the flat?',
  automatic_reply: { status: 'held', detail: 'The agent was not sure enough to send this.' },
})

function heldDraft(overrides: Partial<HeldDraft> = {}): HeldDraft {
  return {
    reply: DRAFT_TEXT,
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
    ...overrides,
  }
}

function note(draft: HeldDraft = heldDraft()): Message {
  return message({
    id: 'msg_2',
    direction: 'internal',
    transport: 'internal',
    is_internal_note: true,
    author_type: 'user',
    author_name: null,
    sender: { kind: 'bot', label: 'Agent' },
    body: `Automatic reply held for review: ${draft.reason}\n\nDraft:\n${draft.reply}`,
    delivery: null,
    held_draft: draft,
    created_at: '2025-06-01T10:06:00+00:00',
    sent_at: null,
  })
}

const REPLY = message({
  id: 'msg_3',
  body: DRAFT_TEXT,
  is_ai_generated: true,
  status: 'sent',
  delivery: { transport: 'channel', simulated: false, reason: null, fallback_from: null },
  created_at: '2025-06-01T10:08:00+00:00',
})

const LEARNED: ReplyLearning = {
  topic: 'Overnight parking',
  content: 'The garage on Rua Augusta is open all night.',
  kind: 'new_entry',
  current_content: null,
}

function renderThread({
  messages = [QUESTION, note()],
  permissions = ['messages.view', 'messages.send', 'properties.update'],
}: { messages?: Message[]; permissions?: string[] } = {}): ApiStub {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations': { body: page([conversation()]) },
    'GET conversations/con_1': { body: { data: conversation({ messages }) } },
    'GET conversations/con_1/reply-suggestions': { body: { data: null } },
    'GET conversations/con_1/scheduled': { body: { data: [] } },
  })

  renderWithProviders(<InboxPage />)

  return server
}

/** What the thread reads as once the draft went. */
function afterSending(server: ApiStub, draft: Partial<HeldDraft> = {}) {
  server.on('GET conversations/con_1', {
    body: {
      data: conversation({
        messages: [
          QUESTION,
          note(heldDraft({ state: 'sent', sent_message_id: 'msg_3', by: 'Ana Ferreira', at: '2025-06-01T10:08:00+00:00', edited: false, delivery_simulated: false, ...draft })),
          REPLY,
        ],
      }),
    },
  })
}

async function draftNote() {
  const text = await screen.findByText(DRAFT_TEXT)

  return text.closest('.bubble') as HTMLElement
}

describe('held drafts', () => {
  it('shows the draft with Send, Edit and Discard for somebody who answers guests', async () => {
    renderThread()

    const bubble = await draftNote()

    expect(within(bubble).getByText('Automatic reply held for review')).toBeInTheDocument()
    expect(within(bubble).getByText('The agent was not sure enough to send this.')).toBeInTheDocument()
    expect(within(bubble).getByRole('button', { name: 'Send draft' })).toBeInTheDocument()
    expect(within(bubble).getByRole('button', { name: 'Edit draft' })).toBeInTheDocument()
    expect(within(bubble).getByRole('button', { name: 'Discard draft' })).toBeInTheDocument()
    // The note's raw words are not shown a second time.
    expect(within(bubble).queryByText(/Draft:/)).toBeNull()
  })

  it('shows the draft without buttons to somebody who may only read the inbox', async () => {
    renderThread({ permissions: ['messages.view'] })

    const bubble = await draftNote()

    expect(within(bubble).queryByRole('button', { name: /draft/ })).toBeNull()
  })

  it('sends the draft as it stands through the normal send, saying which draft it was', async () => {
    const user = userEvent.setup()
    const server = renderThread({ permissions: ['messages.view', 'messages.send'] })
    server.on('POST conversations/con_1/messages', {
      status: 201,
      body: { data: REPLY, notice: null, held_draft: heldDraft({ state: 'sent' }) },
    })

    const bubble = await draftNote()
    afterSending(server)
    await user.click(within(bubble).getByRole('button', { name: 'Send draft' }))

    const [call] = server.callsTo('POST', 'conversations/con_1/messages')
    expect(call?.body).toEqual({ body: DRAFT_TEXT, held_draft_id: 'msg_2' })

    // The bubble now says it went, by whom, instead of offering to send it.
    expect(await screen.findByText(/Sent to the guest by Ana Ferreira/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Send draft' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Discard draft' })).toBeNull()
  })

  it('edits the draft in place, sends the edited words, and can be cancelled', async () => {
    const user = userEvent.setup()
    const server = renderThread({ permissions: ['messages.view', 'messages.send'] })
    server.on('POST conversations/con_1/messages', {
      status: 201,
      body: { data: REPLY, notice: null, held_draft: heldDraft({ state: 'sent', edited: true }) },
    })

    let bubble = await draftNote()
    await user.click(within(bubble).getByRole('button', { name: 'Edit draft' }))

    const box = within(bubble).getByRole('textbox', { name: 'Edit the draft' })
    expect(box).toHaveValue(DRAFT_TEXT)
    await user.type(box, ' The garage on Rua Augusta is open all night.')

    // Cancel puts the agent's words back and sends nothing.
    await user.click(within(bubble).getByRole('button', { name: 'Cancel' }))
    expect(within(bubble).queryByRole('textbox')).toBeNull()
    expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(0)

    await user.click(within(bubble).getByRole('button', { name: 'Edit draft' }))
    bubble = await draftNote()
    const again = within(bubble).getByRole('textbox', { name: 'Edit the draft' })
    expect(again).toHaveValue(DRAFT_TEXT)
    await user.type(again, ' The garage on Rua Augusta is open all night.')
    await user.click(within(bubble).getByRole('button', { name: 'Send edited draft' }))

    const [call] = server.callsTo('POST', 'conversations/con_1/messages')
    expect(call?.body).toEqual({
      body: `${DRAFT_TEXT} The garage on Rua Augusta is open all night.`,
      held_draft_id: 'msg_2',
    })
  })

  it('says plainly when the channel refuses, and leaves the draft to send again', async () => {
    const user = userEvent.setup()
    const server = renderThread({ permissions: ['messages.view', 'messages.send'] })
    server.on('POST conversations/con_1/messages', {
      status: 201,
      body: {
        data: { ...REPLY, status: 'failed', failure_reason: 'Hostex refused the message' },
        notice: null,
        held_draft: heldDraft({ last_failure: { reason: 'Hostex refused the message', at: '2025-06-01T10:08:00+00:00' } }),
      },
    })

    const bubble = await draftNote()
    await user.click(within(bubble).getByRole('button', { name: 'Send draft' }))

    expect(await within(bubble).findByRole('alert')).toHaveTextContent(
      'Not sent: Hostex refused the message. The draft is still here to send again.',
    )
    expect(within(bubble).getByRole('button', { name: 'Send draft' })).toBeEnabled()
  })

  it('discards the draft, keeping it on the thread dimmed and folded', async () => {
    const user = userEvent.setup()
    const server = renderThread({ permissions: ['messages.view', 'messages.send'] })
    const discarded = heldDraft({ state: 'discarded', by: 'Ana Ferreira', at: '2025-06-01T10:09:00+00:00' })
    server.on('POST conversations/con_1/held-drafts/msg_2/discard', { body: { data: note(discarded) } })

    const bubble = await draftNote()
    server.on('GET conversations/con_1', { body: { data: conversation({ messages: [QUESTION, note(discarded)] }) } })
    await user.click(within(bubble).getByRole('button', { name: 'Discard draft' }))

    expect(server.callsTo('POST', 'conversations/con_1/held-drafts/msg_2/discard')).toHaveLength(1)
    expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(0)

    const status = await screen.findByText(/Discarded by Ana Ferreira/)
    const folded = status.closest('.bubble') as HTMLElement
    expect(folded).toHaveClass('bubble--draft-discarded')
    expect(within(folded).queryByText(DRAFT_TEXT)).toBeNull()
    expect(within(folded).queryByRole('button', { name: /Send/ })).toBeNull()

    await user.click(within(folded).getByRole('button', { name: 'Show draft' }))
    expect(within(folded).getByText(DRAFT_TEXT)).toBeInTheDocument()
  })
})

describe('anything new the agent should learn', () => {
  async function sendDraft(server: ApiStub, learning: ReplyLearning | null) {
    const user = userEvent.setup()
    server.on('POST conversations/con_1/messages', {
      status: 201,
      body: { data: REPLY, notice: null, held_draft: heldDraft({ state: 'sent' }) },
    })
    server.on('POST conversations/con_1/messages/msg_3/learning', { body: { data: learning } })

    const bubble = await draftNote()
    afterSending(server)
    await user.click(within(bubble).getByRole('button', { name: 'Send draft' }))
    await screen.findByText(/Sent to the guest by Ana Ferreira/)

    return user
  }

  async function prompt() {
    const heading = await screen.findByText('Anything new the agent should learn from this?')

    return heading.closest('section') as HTMLElement
  }

  it('asks after the draft is sent, under the reply, with an entry to edit, and saves the edited words', async () => {
    const server = renderThread()
    server.on('POST properties/prp_1/agent/knowledge', { status: 201, body: { data: {}, meta: { outcome: 'created' } } })
    const user = await sendDraft(server, LEARNED)

    const card = await prompt()
    expect(server.callsTo('POST', 'conversations/con_1/messages/msg_3/learning')).toHaveLength(1)

    // Hung under the reply it came from.
    expect(card.previousElementSibling).toHaveClass('bubble--out')

    const topic = within(card).getByRole('textbox', { name: 'Topic' })
    const content = within(card).getByRole('textbox', { name: 'What the agent should know' })
    expect(topic).toHaveValue('Overnight parking')
    expect(content).toHaveValue('The garage on Rua Augusta is open all night.')

    // Nothing is saved until the click.
    expect(server.callsTo('POST', 'properties/prp_1/agent/knowledge')).toHaveLength(0)

    await user.clear(content)
    await user.type(content, 'The garage on Rua Augusta is open all night, €12 a night.')
    await user.click(within(card).getByRole('button', { name: 'Save to knowledge base' }))

    const [call] = server.callsTo('POST', 'properties/prp_1/agent/knowledge')
    expect(call?.body).toEqual({
      topic: 'Overnight parking',
      content: 'The garage on Rua Augusta is open all night, €12 a night.',
      guest_safe: true,
    })
    await waitFor(() => expect(screen.queryByText('Anything new the agent should learn from this?')).toBeNull())
    // Nothing reached the guest from the prompt.
    expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(1)
  })

  it('goes away on Skip, saving nothing', async () => {
    const server = renderThread()
    const user = await sendDraft(server, LEARNED)

    const card = await prompt()
    await user.click(within(card).getByRole('button', { name: 'Skip' }))

    expect(screen.queryByText('Anything new the agent should learn from this?')).toBeNull()
    expect(server.callsTo('POST', 'properties/prp_1/agent/knowledge')).toHaveLength(0)
  })

  it('says what a correction replaces, and leaves who may read it alone', async () => {
    const server = renderThread()
    server.on('POST properties/prp_1/agent/knowledge', { body: { data: {}, meta: { outcome: 'updated' } } })
    const user = await sendDraft(server, {
      ...LEARNED,
      topic: 'Parking',
      kind: 'change_entry',
      current_content: 'Street parking is free after 6pm.',
    })

    const card = await prompt()
    expect(within(card).getByText(/This replaces what “Parking” says now/)).toBeInTheDocument()
    expect(within(card).queryByRole('switch')).toBeNull()

    await user.click(within(card).getByRole('button', { name: 'Save to knowledge base' }))
    const [call] = server.callsTo('POST', 'properties/prp_1/agent/knowledge')
    expect(call?.body).toEqual({ topic: 'Parking', content: LEARNED.content })
  })

  it('shows nothing when there is nothing new to learn', async () => {
    const server = renderThread()
    await sendDraft(server, null)

    await waitFor(() => expect(server.callsTo('POST', 'conversations/con_1/messages/msg_3/learning')).toHaveLength(1))
    expect(screen.queryByText('Anything new the agent should learn from this?')).toBeNull()
  })

  it('asks after one of the suggested replies is sent from its card, too', async () => {
    const user = userEvent.setup()
    const server = renderThread({ messages: [QUESTION] })
    server.on('GET conversations/con_1/reply-suggestions', {
      body: {
        data: {
          id: 'sug_1',
          conversation_id: 'con_1',
          guest_message_id: 'msg_1',
          status: 'ready',
          trigger: 'held',
          options: [DRAFT_TEXT, 'There is a car park on Mill Lane.', 'Will you arrive by car?'],
          error: null,
          is_simulated: false,
          generated_at: '2025-06-01T10:06:00+00:00',
          answered: false,
          attempts: 1,
          can_regenerate: true,
        },
      },
    })
    server.on('POST conversations/con_1/messages', { status: 201, body: { data: REPLY, notice: null, held_draft: null } })
    server.on('POST conversations/con_1/messages/msg_3/learning', { body: { data: LEARNED } })

    const region = await screen.findByRole('region', { name: 'Suggested replies' })
    server.on('GET conversations/con_1', { body: { data: conversation({ messages: [QUESTION, REPLY] }) } })
    await user.click(within(region).getByRole('button', { name: 'Send suggestion 1' }))

    const card = await prompt()
    expect(card.previousElementSibling).toHaveClass('bubble--out')
    expect(server.callsTo('POST', 'conversations/con_1/messages/msg_3/learning')).toHaveLength(1)
  })

  it('does not ask at all for somebody who may not change the property', async () => {
    const server = renderThread({ permissions: ['messages.view', 'messages.send'] })
    await sendDraft(server, LEARNED)

    expect(server.callsTo('POST', 'conversations/con_1/messages/msg_3/learning')).toHaveLength(0)
    expect(screen.queryByText('Anything new the agent should learn from this?')).toBeNull()
  })
})
