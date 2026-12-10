import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { App } from '@/App'
import { AppLayout } from '@/components/AppLayout'
import { AttentionCard } from '@/components/AttentionCard'
import { NotificationBell } from '@/components/NotificationBell'
import { InboxPage } from '@/pages/InboxPage'
import { ReservationsPage } from '@/pages/ReservationsPage'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi, type StubbedResponse } from '@/test/server'

/**
 * Asking the server less, and not waiting for it to show what was done.
 *
 * Every request costs the server a second or more. These pin the ways the
 * screens avoid making people wait on that: one poller per piece of data,
 * searches sent when typing pauses, the opening screen's data asked for
 * alongside the session check, and small actions shown done at once and put
 * back if the server refuses.
 */

const SUMMARY = {
  all: 3,
  inbox: 3,
  unread: 2,
  awaiting_reply: 1,
  mine: 0,
  unassigned: 3,
  needs_help: 1,
  attention: 1,
  longest_wait_minutes: 12,
}

/** A response held back until the test lets it go. */
function held() {
  let answer: (response: StubbedResponse) => void = () => undefined
  const promise = new Promise<StubbedResponse>((resolve) => {
    answer = resolve
  })

  return { handler: () => promise, answer }
}

describe('one poller per piece of data', () => {
  it('asks for the inbox counts once, and polls them from one place only', async () => {
    const api = stubApi({
      'GET auth/me': { body: session({ permissions: ['messages.view'] }) },
      'GET conversations/summary': { body: { data: SUMMARY } },
      'GET conversations/attention': { body: { data: [] } },
      'GET notifications/unread-count': { body: { data: { unread: 0 } } },
    })

    const rendered = renderWithProviders(
      <AppLayout>
        <AttentionCard />
      </AppLayout>,
    )

    expect(await screen.findByText('Nothing is waiting on staff')).toBeInTheDocument()
    await waitFor(() => expect(api.callsTo('GET', 'conversations/summary')).toHaveLength(1))

    // The sidebar and the card both read the counts; only one of them has a
    // timer on them, so a minute brings one request and not two.
    const client = rendered.client
    if (client === undefined) throw new Error('No query client was made.')
    const summary = client.getQueryCache().find({ queryKey: ['conversations', 'summary'] })
    const polling = summary?.observers.filter((observer) => observer.options.refetchInterval !== undefined)

    expect(summary?.observers.length).toBeGreaterThan(1)
    expect(polling).toHaveLength(1)
  })
})

describe('searching as typing pauses', () => {
  it('sends one search for a word, not one per letter', async () => {
    const api = stubApi({
      'GET auth/me': { body: session({ permissions: ['*'] }) },
      'GET reservations': { body: page([]) },
      'GET listings': { body: page([]) },
    })

    renderWithProviders(<ReservationsPage />)
    await screen.findByText('No reservations match')

    await userEvent.type(screen.getByLabelText('Search'), 'marta')

    await waitFor(() =>
      expect(api.callsTo('GET', 'reservations').at(-1)?.query.get('search')).toBe('marta'),
    )
    const searches = api.callsTo('GET', 'reservations').map((call) => call.query.get('search'))

    expect(searches).toEqual([null, 'marta'])
  })
})

describe('the opening screen at start-up', () => {
  it('asks for its data while the session is still being checked', async () => {
    const me = held()
    const api = stubApi({
      'GET auth/me': me.handler,
      'GET reservations': { body: page([]) },
      'GET listings': { body: page([]) },
      'GET notifications/unread-count': { body: { data: { unread: 0 } } },
      'GET conversations/summary': { body: { data: SUMMARY } },
      'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    })
    // What the last session left: same account, its zone, what it may see.
    localStorage.setItem(
      'habitat.session-hint',
      JSON.stringify({ organizationId: 'org_1', timezone: 'Europe/Lisbon', permissions: null }),
    )

    renderWithProviders(<App />, { route: '/reservations' })

    // The session has not answered, and the list is already on its way.
    await waitFor(() => expect(api.callsTo('GET', 'reservations')).toHaveLength(1))
    expect(screen.getByText('Loading…')).toBeInTheDocument()

    me.answer({ body: session({ permissions: ['*'] }) })

    expect(await screen.findByRole('heading', { name: 'Reservations' })).toBeInTheDocument()
  })
})

describe('small actions, shown done at once', () => {
  function renderInbox(extra: Parameters<typeof stubApi>[0] = {}) {
    return stubApi({
      'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
      'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
      'GET conversations/summary': { body: { data: SUMMARY } },
      'GET conversations/con_1/scheduled': { body: { data: [] } },
      'GET properties': { body: page([]) },
      ...extra,
    })
  }

  it('clears a hand-over the moment it is marked handled, and puts it back if refused', async () => {
    const handover = { since: '2025-06-01T10:00:00+00:00', reason: 'The guest asked for a refund.' }
    const post = held()
    renderInbox({
      'GET conversations': { body: page([conversation({ needs_human: handover })]) },
      'GET conversations/con_1': { body: { data: conversation({ needs_human: handover, messages: [message()] }) } },
      'POST conversations/con_1/handled': post.handler,
    })
    renderWithProviders(<InboxPage />)

    await userEvent.click(await screen.findByRole('button', { name: 'Mark handled' }))

    // Before the server has said anything.
    await waitFor(() =>
      expect(screen.queryByText('The agent handed this conversation to you.')).not.toBeInTheDocument(),
    )
    expect(screen.queryByText('Needs help', { selector: '.chip' })).not.toBeInTheDocument()

    post.answer({ status: 500, body: { message: 'Server error' } })

    expect(await screen.findByText('The agent handed this conversation to you.')).toBeInTheDocument()
    // On its row, and in the thread's header among its tags.
    expect(screen.getAllByText('Needs help', { selector: '.chip' })).toHaveLength(2)
  })

  it('shows an opened thread read at once, and unread again if it would not open', async () => {
    const thread = held()
    renderInbox({
      'GET conversations': { body: page([conversation({ unread_count: 3 })]) },
      'GET conversations/con_1': thread.handler,
    })
    renderWithProviders(<InboxPage />)

    const row = await screen.findByRole('button', { name: /Marta Silva/ })
    // The first thread opens by itself, and opening it reads it.
    await waitFor(() => expect(within(row).queryByText('3')).not.toBeInTheDocument())

    thread.answer({ status: 500, body: { message: 'Server error' } })

    await waitFor(() =>
      expect(within(screen.getByRole('button', { name: /Marta Silva/ })).getByText('3')).toBeInTheDocument(),
    )
  })

  it('takes a notification off the count as it is read, and puts it back if refused', async () => {
    const post = held()
    stubApi({
      'GET auth/me': { body: session({ permissions: ['*'] }) },
      'GET notifications/unread-count': { body: { data: { unread: 2 } } },
      'GET notifications': { body: page([]) },
      'POST notifications/read-all': post.handler,
    })
    renderWithProviders(<NotificationBell />)

    await userEvent.click(await screen.findByRole('button', { name: /2 unread/ }))
    await userEvent.click(await screen.findByRole('button', { name: /Mark all read/ }))

    expect(await screen.findByRole('button', { name: 'Notifications' })).toBeInTheDocument()

    post.answer({ status: 500, body: { message: 'Server error' } })

    expect(await screen.findByRole('button', { name: /2 unread/ })).toBeInTheDocument()
  })
})
