import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { NotificationBell } from '@/components/NotificationBell'
import type { NotificationAction } from '@/api/changeRequests'
import type { HeldDraft } from '@/api/types'
import { alterationRequest, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'

/**
 * Acting from the bell: a change request accepted or declined, a held reply
 * sent, edited or discarded, without opening the thread. The state is read
 * when the drawer shows it, so something already answered elsewhere shows how
 * it ended instead of buttons. Every name is made up.
 */
function notification(overrides: Record<string, unknown> = {}) {
  return {
    id: 'ntf_1',
    type: 'reservation.alteration_request',
    title: 'Casey asked to change their booking',
    body: 'Extension · +2 nights · +1 guest · adds EUR 300.00 · new payout EUR 810.00.',
    url: '/inbox?conversation=con_1',
    icon: 'calendar-clock',
    priority: 'high',
    subject_type: null,
    subject_id: null,
    data: { reservation_id: 'res_1', conversation_id: 'con_1', alteration_request_id: 'alt_1' },
    read_at: null,
    is_read: false,
    created_at: '2027-02-02T09:30:00+00:00',
    ...overrides,
  }
}

function heldDraft(overrides: Partial<HeldDraft> = {}): HeldDraft {
  return {
    reply: 'Street parking is free after 6pm.',
    reason: 'The agent was not sure about the parking.',
    for_message_id: 'msg_guest',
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

function heldAction(draft: HeldDraft | null = heldDraft(), canSend = true): NotificationAction {
  return {
    kind: 'held_draft',
    conversation_id: 'con_1',
    guest: 'Casey',
    timezone: 'Europe/Lisbon',
    can_send: canSend,
    note_id: draft === null ? null : 'msg_note',
    draft,
    message: draft === null ? 'No draft is waiting for this message. Open the thread to answer the guest.' : null,
  }
}

function renderBell(item: ReturnType<typeof notification>, action: NotificationAction, permissions: string[] = ['*']) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET notifications/unread-count': { body: { data: { unread: 1 } } },
    'GET notifications': { body: page([item]) },
    'GET notifications/ntf_1/action': { body: { data: action } },
    'POST notifications/ntf_1/read': { body: { data: { ...item, is_read: true } } },
  })

  renderWithProviders(<NotificationBell />)

  return server
}

async function openBell() {
  await userEvent.click(await screen.findByRole('button', { name: /Notifications/ }))

  return screen.findByRole('dialog', { name: 'Notifications' })
}

describe('a change request in the bell', () => {
  it('is accepted from the drawer after confirming, and the notification is marked read', async () => {
    const server = renderBell(notification(), {
      kind: 'change_request',
      reservation_id: 'res_1',
      conversation_id: 'con_1',
      can_answer: true,
      request: alterationRequest(),
    })
    server.on('POST reservations/res_1/alteration-requests/alt_1/resolve', {
      body: {
        data: alterationRequest({
          status: 'accepted',
          is_pending: false,
          outcome: { state: 'waiting_for_channel', text: "Accepted on Airbnb — waiting for Airbnb's updated booking.", turnover: null },
        }),
      },
    })

    const drawer = await openBell()
    const card = await within(drawer).findByRole('region', { name: "Guest's change request" })
    expect(within(card).getByText('Extension · +2 nights · +1 guest · adds €300.00 · new payout €810.00')).toBeInTheDocument()

    await userEvent.click(within(card).getByRole('button', { name: 'Accept' }))
    const confirm = await screen.findByRole('dialog', { name: 'Accept the change request?' })
    // The drawer stays open behind its confirmation.
    expect(screen.getByRole('dialog', { name: 'Notifications' })).toBeInTheDocument()
    expect(server.callsTo('POST', 'reservations/res_1/alteration-requests/alt_1/resolve')).toHaveLength(0)

    await userEvent.click(within(confirm).getByRole('button', { name: 'Accept on Airbnb' }))

    await waitFor(() => expect(server.callsTo('POST', 'reservations/res_1/alteration-requests/alt_1/resolve')).toHaveLength(1))
    expect(server.callsTo('POST', 'reservations/res_1/alteration-requests/alt_1/resolve')[0]?.body).toEqual({ decision: 'accept', confirm: true })
    await waitFor(() => expect(server.callsTo('POST', 'notifications/ntf_1/read')).toHaveLength(1))
  })

  it('shows how a request already answered elsewhere ended, not buttons', async () => {
    renderBell(notification(), {
      kind: 'change_request',
      reservation_id: 'res_1',
      conversation_id: 'con_1',
      can_answer: true,
      request: alterationRequest({
        status: 'accepted',
        status_label: 'Accepted',
        is_pending: false,
        decision: { ...alterationRequest().decision, route: 'none', can_accept: false, can_decline: false },
        outcome: { state: 'applied', text: "Accepted on Airbnb by Quinn Staffer. Airbnb's updated booking has arrived: applied.", turnover: null },
      }),
    })

    const drawer = await openBell()
    const card = await within(drawer).findByRole('region', { name: "Guest's change request" })
    expect(within(card).getByText("Accepted on Airbnb by Quinn Staffer. Airbnb's updated booking has arrived: applied.")).toBeInTheDocument()
    expect(within(card).queryByRole('button', { name: 'Accept' })).not.toBeInTheDocument()
    expect(within(card).queryByRole('button', { name: 'Decline' })).not.toBeInTheDocument()
  })

  it('tells somebody who cannot see the booking only that', async () => {
    renderBell(notification(), { kind: 'unavailable', message: 'You cannot see this booking.' })

    const drawer = await openBell()
    expect(await within(drawer).findByText('You cannot see this booking.')).toBeInTheDocument()
    expect(within(drawer).queryByRole('region', { name: "Guest's change request" })).not.toBeInTheDocument()
  })
})

describe('a held reply in the bell', () => {
  const held = notification({ type: 'agent.held', title: 'The agent held a reply to Casey', body: 'Is there parking near the flat?', data: { conversation_id: 'con_1', message_id: 'msg_guest' } })

  it('is edited and sent from the drawer, through the thread’s own send, after confirming', async () => {
    const server = renderBell(held, heldAction())
    server.on('POST conversations/con_1/messages', {
      status: 201,
      body: {
        data: message({ id: 'msg_sent', body: 'Street parking is free after 6pm; the garage on the corner is open all night.', direction: 'outbound' }),
        notice: null,
        held_draft: heldDraft({ state: 'sent', edited: true, by: 'Quinn Staffer', at: '2027-02-02T10:00:00+00:00', delivery_simulated: false }),
      },
    })

    const drawer = await openBell()
    const draft = await within(drawer).findByRole('group', { name: 'Held reply to Casey' })
    expect(within(draft).getByText('Street parking is free after 6pm.')).toBeInTheDocument()

    await userEvent.click(within(draft).getByRole('button', { name: 'Edit' }))
    const text = within(draft).getByRole('textbox', { name: 'Edit the reply' })
    await userEvent.clear(text)
    await userEvent.type(text, 'Street parking is free after 6pm; the garage on the corner is open all night.')
    await userEvent.click(within(draft).getByRole('button', { name: 'Send edited reply' }))

    const confirm = await screen.findByRole('dialog', { name: 'Send this reply to Casey?' })
    expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(0)
    await userEvent.click(within(confirm).getByRole('button', { name: 'Send reply' }))

    await waitFor(() => expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(1))
    expect(server.callsTo('POST', 'conversations/con_1/messages')[0]?.body).toEqual({
      body: 'Street parking is free after 6pm; the garage on the corner is open all night.',
      held_draft_id: 'msg_note',
    })
    await waitFor(() => expect(server.callsTo('POST', 'notifications/ntf_1/read')).toHaveLength(1))
  })

  it('says who sent a draft that already went, and offers nothing to send', async () => {
    renderBell(held, heldAction(heldDraft({ state: 'sent', by: 'Quinn Staffer', at: '2027-02-02T10:00:00+00:00', edited: false, delivery_simulated: false })))

    const drawer = await openBell()
    const draft = await within(drawer).findByRole('group', { name: 'Held reply to Casey' })
    expect(within(draft).getByRole('status')).toHaveTextContent('Sent by Quinn Staffer')
    expect(within(draft).queryByRole('button', { name: 'Send' })).not.toBeInTheDocument()
    expect(within(draft).getByRole('link', { name: /Open thread/ })).toHaveAttribute('href', '/inbox?conversation=con_1')
  })

  it('discards a draft without sending anything', async () => {
    const server = renderBell(held, heldAction())
    server.on('POST conversations/con_1/held-drafts/msg_note/discard', { body: { data: null } })

    const drawer = await openBell()
    const draft = await within(drawer).findByRole('group', { name: 'Held reply to Casey' })
    await userEvent.click(within(draft).getByRole('button', { name: 'Discard' }))

    await waitFor(() => expect(server.callsTo('POST', 'conversations/con_1/held-drafts/msg_note/discard')).toHaveLength(1))
    expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(0)
  })

  it('shows the draft but no Send to somebody who may not message guests', async () => {
    renderBell(held, heldAction(heldDraft(), false), ['messages.view'])

    const drawer = await openBell()
    const draft = await within(drawer).findByRole('group', { name: 'Held reply to Casey' })
    expect(within(draft).queryByRole('button', { name: 'Send' })).not.toBeInTheDocument()
    expect(within(draft).getByText('Sending replies takes the permission to message guests.')).toBeInTheDocument()
  })
})
