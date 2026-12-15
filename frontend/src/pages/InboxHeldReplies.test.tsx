import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InboxPage } from '@/pages/InboxPage'
import type { HeldDraft, Message } from '@/api/types'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi, type ApiStub } from '@/test/server'

/**
 * The agent's held replies in a chat (round 10): folded away for every chat
 * from Settings > Display, or for one chat from its header, and dismissed
 * for good with the X on each, which the server records so a refresh does
 * not bring it back.
 *
 * Every name here is made up.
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
    dismissed: false,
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

function renderThread({
  messages = [QUESTION, note()],
  permissions = ['messages.view', 'messages.send'],
  display,
}: { messages?: Message[]; permissions?: string[]; display?: Record<string, unknown> } = {}): ApiStub {
  const me = session({ permissions })
  const server = stubApi({
    'GET auth/me': { body: display !== undefined ? { ...me, user: { ...me.user, display } } : me },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations': { body: page([conversation()]) },
    'GET conversations/con_1': { body: { data: conversation({ messages }) } },
    'GET conversations/con_1/reply-suggestions': { body: { data: null } },
    'GET conversations/con_1/scheduled': { body: { data: [] } },
  })

  renderWithProviders(<InboxPage />)

  return server
}

const toggle = () => screen.findByRole('button', { name: 'Hide held replies' })

describe('hiding held replies', () => {
  it('shows them to begin with, and folds them away for this chat only, remembered', async () => {
    const user = userEvent.setup()
    renderThread()

    expect(await screen.findByText(DRAFT_TEXT)).toBeInTheDocument()
    const button = await toggle()
    expect(button).toHaveAttribute('aria-pressed', 'false')

    await user.click(button)

    expect(screen.queryByText(DRAFT_TEXT)).not.toBeInTheDocument()
    expect(button).toHaveAttribute('aria-pressed', 'true')
    // How many are folded away, on the button.
    expect(within(button).getByText('1')).toBeInTheDocument()
    // The guest's own message stays, with what the agent decided about it.
    expect(screen.getByText('Is there parking near the flat?')).toBeInTheDocument()
    expect(JSON.parse(localStorage.getItem('habitat.inbox.held-replies:usr_1') ?? '{}')).toEqual({ con_1: 'hidden' })

    await user.click(button)

    expect(await screen.findByText(DRAFT_TEXT)).toBeInTheDocument()
    // Back to what the account says: nothing left to remember.
    expect(JSON.parse(localStorage.getItem('habitat.inbox.held-replies:usr_1') ?? '{}')).toEqual({})
  })

  it('starts every chat with them folded away when the account says so, and a chat can show them', async () => {
    const user = userEvent.setup()
    renderThread({ display: { inbox_hide_held_replies: true } })

    const button = await toggle()
    await screen.findByText('Is there parking near the flat?')
    expect(button).toHaveAttribute('aria-pressed', 'true')
    expect(screen.queryByText(DRAFT_TEXT)).not.toBeInTheDocument()

    await user.click(button)

    expect(await screen.findByText(DRAFT_TEXT)).toBeInTheDocument()
    expect(JSON.parse(localStorage.getItem('habitat.inbox.held-replies:usr_1') ?? '{}')).toEqual({ con_1: 'shown' })
  })

  it('keeps a chat’s own choice across a reload', async () => {
    localStorage.setItem('habitat.inbox.held-replies:usr_1', JSON.stringify({ con_1: 'hidden' }))
    renderThread()

    expect(await toggle()).toHaveAttribute('aria-pressed', 'true')
    expect(screen.queryByText(DRAFT_TEXT)).not.toBeInTheDocument()
  })

  it('offers no toggle in a chat with no held replies', async () => {
    renderThread({ messages: [QUESTION] })

    await screen.findByText('Is there parking near the flat?')
    expect(screen.queryByRole('button', { name: 'Hide held replies' })).not.toBeInTheDocument()
  })
})

describe('dismissing a held reply', () => {
  it('discards and dismisses it on the server with its X, and it stays gone after a refresh', async () => {
    const user = userEvent.setup()
    const server = renderThread()
    const dismissed = note(heldDraft({ state: 'discarded', by: 'Ana Ferreira', at: '2025-06-01T10:09:00+00:00', dismissed: true }))
    server.on('POST conversations/con_1/held-drafts/msg_2/dismiss', { body: { data: dismissed } })

    const bubble = (await screen.findByText(DRAFT_TEXT)).closest('.bubble') as HTMLElement
    server.on('GET conversations/con_1', { body: { data: conversation({ messages: [QUESTION, dismissed] }) } })
    await user.click(within(bubble).getByRole('button', { name: 'Dismiss held reply' }))

    await waitFor(() => expect(server.callsTo('POST', 'conversations/con_1/held-drafts/msg_2/dismiss')).toHaveLength(1))
    await waitFor(() => expect(screen.queryByText(DRAFT_TEXT)).not.toBeInTheDocument())
    // Read again from the server, and still not drawn; nothing left to toggle.
    await waitFor(() => expect(server.callsTo('GET', 'conversations/con_1').length).toBeGreaterThan(1))
    expect(screen.queryByText(DRAFT_TEXT)).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Hide held replies' })).not.toBeInTheDocument()
    expect(screen.getByText('Is there parking near the flat?')).toBeInTheDocument()
    // Nothing was sent to the guest.
    expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(0)
  })

  it('never draws a reply the server says was dismissed, even with held replies shown', async () => {
    renderThread({ messages: [QUESTION, note(heldDraft({ state: 'sent', dismissed: true }))] })

    await screen.findByText('Is there parking near the flat?')
    expect(screen.queryByText(DRAFT_TEXT)).not.toBeInTheDocument()
  })

  it('also folds away a reply that was already sent or discarded', async () => {
    const user = userEvent.setup()
    const server = renderThread({ messages: [QUESTION, note(heldDraft({ state: 'discarded', by: 'Ana Ferreira' }))] })
    const dismissed = note(heldDraft({ state: 'discarded', by: 'Ana Ferreira', dismissed: true }))
    server.on('POST conversations/con_1/held-drafts/msg_2/dismiss', { body: { data: dismissed } })

    const x = await screen.findByRole('button', { name: 'Dismiss held reply' })
    server.on('GET conversations/con_1', { body: { data: conversation({ messages: [QUESTION, dismissed] }) } })
    await user.click(x)

    await waitFor(() => expect(screen.queryByText(/Discarded by Ana Ferreira/)).not.toBeInTheDocument())
    expect(server.callsTo('POST', 'conversations/con_1/held-drafts/msg_2/discard')).toHaveLength(0)
  })

  it('has no X for somebody who may only read the inbox', async () => {
    renderThread({ permissions: ['messages.view'] })

    await screen.findByText(DRAFT_TEXT)
    expect(screen.queryByRole('button', { name: 'Dismiss held reply' })).not.toBeInTheDocument()
    // Hiding is only a way of looking, so it is still theirs.
    expect(await toggle()).toBeInTheDocument()
  })
})
