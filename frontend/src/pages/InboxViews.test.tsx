import { describe, expect, it } from 'vitest'
import { fireEvent, screen, waitFor, within } from '@testing-library/react'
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

  it('narrows any view to the guests staying now with "Currently hosting"', async () => {
    const api = renderInbox()
    const user = userEvent.setup()

    await screen.findByText('Your keys are in the lockbox by the door.')
    expect(api.callsTo('GET', 'conversations')[0]?.query.has('hosting')).toBe(false)

    const hosting = screen.getByRole('button', { name: /Currently hosting/ })
    expect(hosting).toHaveAttribute('aria-pressed', 'false')

    await user.click(hosting)
    await waitFor(() => expect(api.callsTo('GET', 'conversations').at(-1)?.query.get('hosting')).toBe('1'))
    expect(screen.getByRole('button', { name: /Currently hosting/ })).toHaveAttribute('aria-pressed', 'true')

    // It stacks with a view rather than replacing it.
    await user.click(screen.getByRole('button', { name: /^Unread/ }))
    await waitFor(() => {
      const last = api.callsTo('GET', 'conversations').at(-1)
      expect(last?.query.get('filter')).toBe('unread')
      expect(last?.query.get('hosting')).toBe('1')
    })

    // And off again.
    await user.click(screen.getByRole('button', { name: /Currently hosting/ }))
    await waitFor(() => expect(api.callsTo('GET', 'conversations').at(-1)?.query.has('hosting')).toBe(false))
    expect(api.callsTo('GET', 'conversations').at(-1)?.query.get('filter')).toBe('unread')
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

    await user.click(screen.getByRole('tab', { name: 'Date and time' }))
    fireEvent.change(screen.getByLabelText('Send on'), { target: { value: '2030-01-10T15:00' } })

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
    await userEvent.click(screen.getByRole('button', { name: /^Filters/ }))
    expect(screen.getByRole('combobox', { name: 'Sort conversations' })).toHaveValue('recent')
  })

  it('changes the order and remembers it for next time', async () => {
    window.localStorage.removeItem('habitat.inbox.sort')
    const api = renderInbox()
    const user = userEvent.setup()

    await screen.findByText('Your keys are in the lockbox by the door.')
    await user.click(screen.getByRole('button', { name: /^Filters/ }))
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
    await user.click(screen.getByRole('button', { name: /^Filters/ }))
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

  // The top of the inbox is two short rows, so the conversation gets the
  // window: what to show and what it is about share one row, and the order,
  // property and dates wait behind a Filters button.
  it('keeps the order, property and dates behind Filters, saying how many are on', async () => {
    const api = stubApi({
      'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
      'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
      'GET conversations/summary': { body: { data: SUMMARY } },
      'GET conversations': { body: page([conversation()]) },
      'GET conversations/con_1': { body: { data: conversation({ messages: [message()] }) } },
      'GET conversations/con_1/scheduled': { body: { data: [] } },
      'GET properties': { body: page([{ id: 'prp_2', name: 'Blue Room' }]) },
    })
    renderWithProviders(<InboxPage />, { route: '/inbox?property=prp_2&from=2030-01-01' })
    const user = userEvent.setup()

    await screen.findByText('Your keys are in the lockbox by the door.')
    expect(api.callsTo('GET', 'conversations')[0]?.query.get('property_id')).toBe('prp_2')

    const toggle = screen.getByRole('button', { name: /^Filters/ })
    expect(toggle).toHaveAttribute('aria-expanded', 'false')
    // A property and a date range are on, so the closed button says so.
    expect(toggle).toHaveTextContent('2')
    expect(screen.queryByRole('combobox', { name: 'Sort conversations' })).toBeNull()

    await user.click(toggle)
    expect(toggle).toHaveAttribute('aria-expanded', 'true')
    expect(screen.getByRole('combobox', { name: 'Sort conversations' })).toBeInTheDocument()
    expect(screen.getByLabelText('Last message from')).toHaveValue('2030-01-01')
  })

  it('puts what to show and what it is about on one row', async () => {
    renderInbox()

    const show = await screen.findByRole('group', { name: 'Show' })
    const about = screen.getByRole('group', { name: 'About' })

    expect(show.parentElement).toBe(about.parentElement)
    expect(show.parentElement).toHaveClass('inbox__chips')
  })

  it('gives a chosen conversation the screen on a phone, with a way back to the list', async () => {
    renderInbox()
    const user = userEvent.setup()

    const row = await screen.findByRole('button', { name: /Marta/ })
    const page = row.closest('.inbox-page') as HTMLElement
    // Nothing chosen yet: a phone shows the list, the thread waits.
    expect(page).not.toHaveClass('inbox-page--reading')

    await user.click(row)
    expect(page).toHaveClass('inbox-page--reading')

    await user.click(screen.getByRole('button', { name: 'Back to conversations' }))
    expect(page).not.toHaveClass('inbox-page--reading')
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

/**
 * Choosing when, the way people think about it: quick picks and rules about
 * the stay, each worked out by the server and shown back as a real date.
 */
const OPTIONS = {
  data: [
    {
      key: 'tomorrow_morning',
      label: 'Tomorrow morning',
      timing: { anchor: 'now', offset_minutes: 1440, time: '09:00', at: null },
      description: 'Tomorrow at 09:00',
      send_at: '2030-01-10T14:00:00+00:00',
      unavailable: null,
    },
    {
      key: 'day_before_check_in',
      label: 'Day before check-in',
      timing: { anchor: 'check_in', offset_minutes: -1440, time: '10:00', at: null },
      description: '1 day before check-in at 10:00',
      send_at: null,
      unavailable: 'That time has already passed.',
    },
  ],
  meta: { timezone: 'America/Toronto', check_in: '2030-01-05', check_out: '2030-01-08' },
}

describe('choosing when a message goes', () => {
  it('queues by a quick pick, sending the rule rather than a guessed time', async () => {
    const api = renderInbox({
      extra: {
        'GET conversations/con_1/schedule-options': { body: OPTIONS },
        'POST conversations/con_1/scheduled': { status: 201, body: { data: scheduledMessage() } },
      },
    })
    const user = userEvent.setup()

    await screen.findByText('Your keys are in the lockbox by the door.')
    await user.click(screen.getByRole('button', { name: /Schedule/ }))
    await user.type(screen.getByPlaceholderText('Reply to the guest…'), 'Good morning!')

    // Nothing chosen yet: nothing to schedule.
    expect(screen.getByRole('button', { name: 'Schedule message' })).toBeDisabled()

    const picks = await screen.findByRole('group', { name: 'Quick picks' })
    // One that cannot be used says why and cannot be chosen.
    expect(within(picks).getByRole('button', { name: /Day before check-in/ })).toBeDisabled()
    expect(within(picks).getByText('That time has already passed.')).toBeInTheDocument()

    await user.click(within(picks).getByRole('button', { name: /Tomorrow morning/ }))
    expect(screen.getByTestId('schedule-resolved')).toHaveTextContent('Toronto time')

    await user.click(screen.getByRole('button', { name: 'Schedule message' }))
    await waitFor(() => expect(api.callsTo('POST', 'conversations/con_1/scheduled')).toHaveLength(1))

    const body = api.callsTo('POST', 'conversations/con_1/scheduled')[0]?.body as Record<string, unknown>
    expect(body.timing).toEqual({ anchor: 'now', offset_minutes: 1440, time: '09:00', at: null })
    expect(body.send_at).toBeUndefined()
  })

  it('works out a rule about the stay and shows the date before saving', async () => {
    const api = renderInbox({
      extra: {
        'GET conversations/con_1/schedule-options': { body: OPTIONS },
        'POST conversations/con_1/schedule-preview': {
          body: { data: { send_at: '2030-01-03T15:00:00+00:00', label: '2 days before check-in at 10:00', timezone: 'America/Toronto' } },
        },
        'POST conversations/con_1/scheduled': { status: 201, body: { data: scheduledMessage() } },
      },
    })
    const user = userEvent.setup()

    await screen.findByText('Your keys are in the lockbox by the door.')
    await user.click(screen.getByRole('button', { name: /Schedule/ }))
    await user.type(screen.getByPlaceholderText('Reply to the guest…'), 'Arrival details soon.')
    await user.click(screen.getByRole('tab', { name: 'Relative to the stay' }))

    await waitFor(() => expect(screen.getByTestId('schedule-resolved')).toHaveTextContent(/Sends/))
    expect(api.callsTo('POST', 'conversations/con_1/schedule-preview')[0]?.body).toEqual({
      timing: { anchor: 'check_in', offset_minutes: -2880, time: '10:00', at: null },
    })

    await user.click(screen.getByRole('button', { name: 'Schedule message' }))
    await waitFor(() => expect(api.callsTo('POST', 'conversations/con_1/scheduled')).toHaveLength(1))
    expect((api.callsTo('POST', 'conversations/con_1/scheduled')[0]?.body as Record<string, unknown>).timing).toEqual({
      anchor: 'check_in',
      offset_minutes: -2880,
      time: '10:00',
      at: null,
    })
  })
})

/**
 * Near-term scheduled messages in the conversation itself, plainly not sent.
 */
describe('scheduled messages in the conversation', () => {
  const inHours = (hours: number) => new Date(Date.now() + hours * 60 * 60 * 1000).toISOString()

  it('shows one due within three days where it will appear, with a countdown, not as sent', async () => {
    renderInbox({ scheduled: [scheduledMessage({ send_at: inHours(28), body: 'Check-out is at eleven.' })] })

    const ghost = await screen.findByRole('group', { name: 'Scheduled message, not sent yet' })

    expect(within(ghost).getByText('Scheduled')).toBeInTheDocument()
    expect(within(ghost).getByText('Check-out is at eleven.')).toBeInTheDocument()
    expect(within(ghost).getByText(/sends in 1 day 4 h/)).toBeInTheDocument()
    // It is not also in the list further down.
    expect(screen.queryByLabelText('Scheduled messages')).not.toBeInTheDocument()
  })

  it('leaves one further ahead in the list only', async () => {
    renderInbox({ scheduled: [scheduledMessage({ send_at: inHours(24 * 5) })] })

    await screen.findByLabelText('Scheduled messages')
    expect(screen.queryByRole('group', { name: 'Scheduled message, not sent yet' })).not.toBeInTheDocument()
  })

  it('can be cancelled from the conversation', async () => {
    const api = renderInbox({
      scheduled: [scheduledMessage({ send_at: inHours(5) })],
      extra: { 'POST scheduled-messages/sch_1/cancel': { body: { data: scheduledMessage({ status: 'cancelled' }) } } },
    })
    const user = userEvent.setup()

    const ghost = await screen.findByRole('group', { name: 'Scheduled message, not sent yet' })
    await user.click(within(ghost).getByRole('button', { name: 'Cancel message' }))

    await waitFor(() => expect(api.callsTo('POST', 'scheduled-messages/sch_1/cancel')).toHaveLength(1))
  })

  it('can be edited from the conversation', async () => {
    const api = renderInbox({
      scheduled: [scheduledMessage({ send_at: inHours(5) })],
      extra: {
        'GET conversations/con_1/schedule-options': { body: OPTIONS },
        'PATCH scheduled-messages/sch_1': { body: { data: scheduledMessage({ body: 'See you at four.' }) } },
      },
    })
    const user = userEvent.setup()

    const ghost = await screen.findByRole('group', { name: 'Scheduled message, not sent yet' })
    await user.click(within(ghost).getByRole('button', { name: 'Edit' }))

    const box = within(ghost).getByRole('textbox', { name: 'Scheduled message' })
    await user.clear(box)
    await user.type(box, 'See you at four.')
    await user.click(within(ghost).getByRole('button', { name: 'Save' }))

    await waitFor(() => expect(api.callsTo('PATCH', 'scheduled-messages/sch_1')).toHaveLength(1))
    // Only the words changed: the time is left as it was.
    expect(api.callsTo('PATCH', 'scheduled-messages/sch_1')[0]?.body).toEqual({ body: 'See you at four.' })
  })

  it('says why a recent one was not sent', async () => {
    renderInbox({
      scheduled: [
        scheduledMessage({ send_at: inHours(-2), status: 'failed', failure_reason: 'Not sent: the booking was cancelled.' }),
      ],
    })

    const ghost = await screen.findByRole('group', { name: 'Scheduled message, not sent' })

    expect(within(ghost).getByText('Not sent')).toBeInTheDocument()
    expect(within(ghost).getByText('Not sent: the booking was cancelled.')).toBeInTheDocument()
    expect(within(ghost).queryByRole('button', { name: 'Cancel message' })).not.toBeInTheDocument()
  })

  it('says which template queued it, and who switched the template on', async () => {
    renderInbox({
      scheduled: [
        scheduledMessage({
          send_at: inHours(5),
          source: 'template',
          template: { id: 'tpl_1', name: 'Arrival details' },
          created_by: { id: 'usr_1', name: 'Ana Ferreira' },
        }),
      ],
    })

    const ghost = await screen.findByRole('group', { name: 'Scheduled message, not sent yet' })

    expect(within(ghost).getByText('Template “Arrival details”, switched on by Ana Ferreira')).toBeInTheDocument()
  })
})

describe('a conversation the channel could not put on a room', () => {
  it('asks a person to choose the room, among the property’s rooms, and saves it', async () => {
    const user = userEvent.setup()
    const api = renderInbox({
      thread: { needs_room: { since: '2030-01-09T10:00:00+00:00', reason: 'The channel did not say.' } },
      extra: {
        'GET listings': {
          body: page([
            { id: 'lst_grey', name: 'Grey Room' },
            { id: 'lst_blue', name: 'Blue Room' },
          ]),
        },
        'POST conversations/con_1/room': { body: { data: conversation({ needs_room: null }) } },
      },
    })

    const notice = await screen.findByRole('status', { name: 'Choose the room' })
    expect(within(notice).getByText(/The bot does not answer until a room is chosen/)).toBeInTheDocument()
    await waitFor(() => expect(api.callsTo('GET', 'listings')[0]?.query.get('property_id')).toBe('prp_1'))

    await user.selectOptions(within(notice).getByLabelText('Room'), await within(notice).findByRole('option', { name: 'Blue Room' }))
    await user.click(within(notice).getByRole('button', { name: 'Save room' }))

    await waitFor(() => expect(api.callsTo('POST', 'conversations/con_1/room')[0]?.body).toEqual({ listing_id: 'lst_blue' }))
  })

  it('says nothing about rooms on a conversation that has one', async () => {
    renderInbox()

    await screen.findByText('Your keys are in the lockbox by the door.')
    expect(screen.queryByRole('status', { name: 'Choose the room' })).not.toBeInTheDocument()
  })
})

describe('why the bot did not answer', () => {
  it('asks only when somebody wants to know, and says the first thing that stopped it', async () => {
    const user = userEvent.setup()
    const api = renderInbox({
      extra: {
        'GET conversations/con_1/bot-status': {
          body: {
            data: {
              state: 'blocked',
              code: 'agent_off',
              reason: 'This property’s agent is switched off.',
              message_id: 'msg_1',
              message_at: '2030-01-09T10:00:00+00:00',
            },
          },
        },
      },
    })

    await screen.findByText('Your keys are in the lockbox by the door.')
    expect(api.callsTo('GET', 'conversations/con_1/bot-status')).toHaveLength(0)

    await user.click(screen.getByRole('button', { name: /Why no bot reply/ }))

    const answer = await screen.findByRole('status', { name: 'Bot status' })
    await within(answer).findByText('This property’s agent is switched off.')
  })
})
