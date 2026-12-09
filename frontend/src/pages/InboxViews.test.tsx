import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InboxPage } from '@/pages/InboxPage'
import { AppLayout } from '@/components/AppLayout'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import type { Conversation, ScheduledMessage } from '@/api/types'

/**
 * The inbox's views, who wrote what, the agent asking for a person, and
 * messages queued for later.
 *
 * Every chat is the default view: a thread that has been answered is still a
 * thread somebody may need to read. "Needs reply" narrows it; it is not where
 * the inbox starts.
 */
const SUMMARY = {
  all: 12,
  inbox: 9,
  unread: 2,
  awaiting_reply: 3,
  mine: 1,
  unassigned: 4,
  needs_help: 2,
  longest_wait_minutes: 40,
}

function scheduledMessage(overrides: Partial<ScheduledMessage> = {}): ScheduledMessage {
  return {
    id: 'sch_1',
    conversation_id: 'con_1',
    body: 'See you tomorrow at three.',
    send_at: '2030-01-10T15:00:00+00:00',
    status: 'pending',
    created_by: { id: 'usr_1', name: 'Ana Ferreira' },
    message_id: null,
    failure_reason: null,
    sent_at: null,
    cancelled_at: null,
    created_at: '2030-01-09T10:00:00+00:00',
    ...overrides,
  }
}

function renderInbox(
  options: {
    thread?: Partial<Conversation>
    rows?: Conversation[]
    scheduled?: ScheduledMessage[]
    extra?: Parameters<typeof stubApi>[0]
  } = {},
) {
  const api = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations/summary': { body: { data: SUMMARY } },
    'GET conversations': { body: page(options.rows ?? [conversation()]) },
    'GET conversations/con_1': { body: { data: conversation({ messages: [message()], ...options.thread }) } },
    'GET conversations/con_1/scheduled': { body: { data: options.scheduled ?? [] } },
    ...options.extra,
  })

  renderWithProviders(<InboxPage />)

  return api
}

describe('inbox views', () => {
  it('opens on every conversation, not only the ones waiting on a reply', async () => {
    const api = renderInbox()

    await screen.findByText('Your keys are in the lockbox by the door.')

    expect(api.callsTo('GET', 'conversations')[0]?.query.get('filter')).toBe('all')
    expect(screen.getByRole('button', { name: /^All/ })).toHaveAttribute('aria-pressed', 'true')
  })

  it('keeps "Needs reply" as a filter somebody chooses', async () => {
    const api = renderInbox()
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: /Needs reply/ }))

    await waitFor(() =>
      expect(api.callsTo('GET', 'conversations').at(-1)?.query.get('filter')).toBe('awaiting_reply'),
    )
  })

  it('shows the count of chats the agent handed over beside its filter', async () => {
    renderInbox()

    const button = await screen.findByRole('button', { name: /Needs help/ })

    await waitFor(() => expect(within(button).getByText('2')).toBeInTheDocument())
  })

  it('searches guests by what is typed', async () => {
    const api = renderInbox()
    const user = userEvent.setup()

    await user.type(await screen.findByRole('searchbox', { name: 'Search conversations' }), 'marta')

    await waitFor(() =>
      expect(api.callsTo('GET', 'conversations').at(-1)?.query.get('search')).toBe('marta'),
    )
  })

  it('loads the next page when asked rather than every chat at once', async () => {
    const second = conversation({ id: 'con_2', title: 'Tom Hale — Late check-out' })
    const api = renderInbox({
      extra: {
        'GET conversations': (call) =>
          call.query.get('page') === '2'
            ? { body: page([second], { current_page: 2, last_page: 2, total: 2 }) }
            : { body: page([conversation()], { last_page: 2, total: 2 }) },
      },
    })
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: /Show more \(1 of 2\)/ }))

    expect(await screen.findByText('Tom Hale — Late check-out')).toBeInTheDocument()
    expect(api.callsTo('GET', 'conversations').some((call) => call.query.get('page') === '2')).toBe(true)
  })

  it('marks an Airbnb inquiry on its row, since nothing is booked yet', async () => {
    renderInbox({
      rows: [
        conversation({
          reservation: {
            id: 'res_1',
            confirmation_code: 'HM-INQ',
            status: 'pre_approved',
            status_label: 'Pre-approved',
          } as Conversation['reservation'],
        }),
      ],
    })

    const row = (await screen.findAllByText('Marta Silva — Arrival on Friday'))
      .map((title) => title.closest('.inbox__item'))
      .find((item) => item !== null) as HTMLElement

    expect(within(row).getByText('Pre-approved')).toBeInTheDocument()
  })
})

describe('who wrote each message', () => {
  it('labels the guest, a person on the team, and the bot', async () => {
    renderInbox({
      thread: {
        messages: [
          message({ id: 'm1', body: 'Is early check-in possible?', direction: 'inbound', sender: { kind: 'guest', label: 'Marta Silva' } }),
          message({ id: 'm2', body: 'Yes, from noon.', sender: { kind: 'bot', label: 'Agent' } }),
          message({ id: 'm3', body: 'I have added a cot.', sender: { kind: 'staff', label: 'Ana Ferreira' } }),
        ],
      },
    })

    const guest = (await screen.findByText('Is early check-in possible?')).closest('.bubble') as HTMLElement
    const bot = screen.getByText('Yes, from noon.').closest('.bubble') as HTMLElement
    const staff = screen.getByText('I have added a cot.').closest('.bubble') as HTMLElement

    expect(within(guest).getByText('Guest')).toBeInTheDocument()
    expect(within(bot).getByText('Bot')).toBeInTheDocument()
    expect(within(staff).getByText('Staff')).toBeInTheDocument()
    expect(within(staff).getByText('Ana Ferreira')).toBeInTheDocument()
  })
})

describe('the agent handing a conversation to a person', () => {
  it('says so at the top of the thread, with the reason', async () => {
    renderInbox({
      thread: { needs_human: { since: '2030-01-09T10:00:00+00:00', reason: 'The guest asked for a refund.' } },
    })

    const banner = await screen.findByRole('status')

    expect(within(banner).getByText('The agent handed this conversation to you.')).toBeInTheDocument()
    expect(within(banner).getByText('The guest asked for a refund.')).toBeInTheDocument()
  })

  it('can be marked handled', async () => {
    const api = renderInbox({
      thread: { needs_human: { since: '2030-01-09T10:00:00+00:00', reason: null } },
      extra: { 'POST conversations/con_1/handled': { body: { data: conversation() } } },
    })
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Mark handled' }))

    await waitFor(() => expect(api.callsTo('POST', 'conversations/con_1/handled')).toHaveLength(1))
  })

  it('shows a badge on the Inbox link while any are waiting', async () => {
    stubApi({
      'GET auth/me': { body: session({ permissions: ['messages.view'] }) },
      'GET conversations/summary': { body: { data: SUMMARY } },
    })

    renderWithProviders(
      <AppLayout>
        <p>content</p>
      </AppLayout>,
    )

    expect(await screen.findByLabelText('2 conversation(s) the agent handed to a person')).toHaveTextContent('2')
  })
})

describe('scheduled messages', () => {
  it('queues a message for a time instead of sending it now', async () => {
    const api = renderInbox({
      extra: { 'POST conversations/con_1/scheduled': { status: 201, body: { data: scheduledMessage() } } },
    })
    const user = userEvent.setup()

    await screen.findByText('Your keys are in the lockbox by the door.')
    await user.click(screen.getByRole('button', { name: /Schedule/ }))
    await user.type(screen.getByPlaceholderText('Reply to the guest…'), 'See you tomorrow at three.')

    const when = screen.getByLabelText('Send on')
    await user.clear(when)
    await user.type(when, '2030-01-10T15:00')

    await user.click(screen.getByRole('button', { name: 'Schedule message' }))

    await waitFor(() => expect(api.callsTo('POST', 'conversations/con_1/scheduled')).toHaveLength(1))

    const body = api.callsTo('POST', 'conversations/con_1/scheduled')[0]?.body as { body: string; send_at: string }
    expect(body.body).toBe('See you tomorrow at three.')
    expect(new Date(body.send_at).getTime()).toBe(new Date('2030-01-10T15:00').getTime())
    // Nothing went to the guest now.
    expect(api.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(0)
  })

  it('lists what is waiting, and can cancel it before it goes', async () => {
    const api = renderInbox({
      scheduled: [scheduledMessage()],
      extra: { 'POST scheduled-messages/sch_1/cancel': { body: { data: scheduledMessage({ status: 'cancelled' }) } } },
    })
    const user = userEvent.setup()

    const panel = await screen.findByLabelText('Scheduled messages')
    expect(within(panel).getByText('See you tomorrow at three.')).toBeInTheDocument()
    expect(within(panel).getByText(/Scheduled for/)).toBeInTheDocument()

    await user.click(within(panel).getByRole('button', { name: 'Cancel message' }))

    await waitFor(() => expect(api.callsTo('POST', 'scheduled-messages/sch_1/cancel')).toHaveLength(1))
  })

  it('can be edited before it sends', async () => {
    const api = renderInbox({
      scheduled: [scheduledMessage()],
      extra: { 'PATCH scheduled-messages/sch_1': { body: { data: scheduledMessage({ body: 'See you at four.' }) } } },
    })
    const user = userEvent.setup()

    const panel = await screen.findByLabelText('Scheduled messages')
    await user.click(within(panel).getByRole('button', { name: 'Edit' }))

    const box = within(panel).getByRole('textbox', { name: 'Scheduled message' })
    await user.clear(box)
    await user.type(box, 'See you at four.')
    await user.click(within(panel).getByRole('button', { name: 'Save' }))

    await waitFor(() => expect(api.callsTo('PATCH', 'scheduled-messages/sch_1')).toHaveLength(1))
    expect((api.callsTo('PATCH', 'scheduled-messages/sch_1')[0]?.body as { body: string }).body).toBe('See you at four.')
  })

  it('shows one that could not be sent, with why', async () => {
    renderInbox({
      scheduled: [scheduledMessage({ status: 'failed', failure_reason: 'The channel refused the message.' })],
    })

    const panel = await screen.findByLabelText('Scheduled messages')

    expect(within(panel).getByText('Not sent')).toBeInTheDocument()
    expect(within(panel).getByText('The channel refused the message.')).toBeInTheDocument()
    expect(within(panel).queryByRole('button', { name: 'Cancel message' })).not.toBeInTheDocument()
  })
})

/**
 * The order of the list and what it is about.
 *
 * Newest first is the default, like the Airbnb inbox: the guest who wrote 169
 * days ago no longer sits on top because nobody answered. The other orders
 * are a choice somebody makes, and the choice is remembered.
 */
describe('inbox order and topics', () => {
  it('asks for the newest conversations first unless somebody chose otherwise', async () => {
    window.localStorage.removeItem('habitat.inbox.sort')
    const api = renderInbox()

    await screen.findByText('Your keys are in the lockbox by the door.')

    expect(api.callsTo('GET', 'conversations')[0]?.query.get('sort')).toBe('recent')
    expect(screen.getByRole('combobox', { name: 'Sort conversations' })).toHaveValue('recent')
  })

  it('changes the order and remembers it for next time', async () => {
    window.localStorage.removeItem('habitat.inbox.sort')
    const api = renderInbox()
    const user = userEvent.setup()

    await screen.findByText('Your keys are in the lockbox by the door.')
    await user.selectOptions(screen.getByRole('combobox', { name: 'Sort conversations' }), 'waiting')

    await waitFor(() =>
      expect(api.callsTo('GET', 'conversations').some((call) => call.query.get('sort') === 'waiting')).toBe(true),
    )
    expect(window.localStorage.getItem('habitat.inbox.sort')).toBe('waiting')
    window.localStorage.removeItem('habitat.inbox.sort')
  })

  it('files by topic, with the count from the summary', async () => {
    const api = renderInbox({
      extra: { 'GET conversations/summary': { body: { data: { ...SUMMARY, money_claim: 3, complaint: 0 } } } },
    })
    const user = userEvent.setup()

    const about = await screen.findByRole('group', { name: 'About' })
    const money = await within(about).findByRole('button', { name: /Money claim\s*3/ })

    await user.click(money)

    await waitFor(() =>
      expect(api.callsTo('GET', 'conversations').some((call) => call.query.get('filter') === 'money_claim')).toBe(true),
    )
    expect(money).toHaveAttribute('aria-pressed', 'true')
    // A topic with nothing in it shows no count rather than a zero.
    expect(within(about).getByRole('button', { name: 'Complaint' })).toBeInTheDocument()

    // Pressing it again goes back to every conversation.
    await user.click(money)
    expect(money).toHaveAttribute('aria-pressed', 'false')
  })

  it('narrows to one property and a date range', async () => {
    const api = renderInbox({
      extra: {
        'GET properties': {
          body: page([{ id: 'prp_2', name: 'Blue Room' }]),
        },
      },
    })
    const user = userEvent.setup()

    await screen.findByText('Your keys are in the lockbox by the door.')
    await user.selectOptions(await screen.findByRole('combobox', { name: 'Property' }), 'prp_2')

    await waitFor(() =>
      expect(api.callsTo('GET', 'conversations').some((call) => call.query.get('property_id') === 'prp_2')).toBe(true),
    )

    await user.type(screen.getByLabelText('Last message from'), '2030-01-01')

    await waitFor(() =>
      expect(
        api
          .callsTo('GET', 'conversations')
          .some((call) => call.query.get('property_id') === 'prp_2' && call.query.get('from') === '2030-01-01'),
      ).toBe(true),
    )

    await user.click(screen.getByRole('button', { name: 'Clear' }))
    await waitFor(() => {
      const last = api.callsTo('GET', 'conversations').at(-1)
      expect(last?.query.get('property_id')).toBeNull()
      expect(last?.query.get('from')).toBeNull()
    })
  })

  it('says on the thread why it was filed there', async () => {
    renderInbox({
      rows: [conversation({ topics: [{ key: 'money_claim', label: 'Money claim', reason: 'Mentions refund' }] })],
      thread: { topics: [{ key: 'money_claim', label: 'Money claim', reason: 'Mentions refund' }] },
    })

    const about = await screen.findByLabelText('What this conversation is about')

    expect(within(about).getByText('Money claim')).toBeInTheDocument()
    expect(within(about).getByText('Mentions refund')).toBeInTheDocument()
  })
})
