import { describe, expect, it } from 'vitest'
import { act, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { ReservationsPage } from '@/pages/ReservationsPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import { formatDateRange } from '@/lib/format'

/**
 * Bookings as cards, and asking a property's agent about one of them.
 *
 * What an owner reads first on a card is the place, the guest, the dates and
 * the status. The agent on it opens a chat that is about that booking and is
 * private: the request has to name the booking and say it is the manager
 * asking, because the same endpoint answers guests elsewhere.
 */

function booking(overrides: Record<string, unknown> = {}) {
  return {
    id: 'res_1',
    confirmation_code: 'HB000101',
    source: 'direct',
    status: 'confirmed',
    property_id: 'prp_1',
    property: { id: 'prp_1', name: 'Yellow Room' },
    cover_photo_url: 'https://images.example.test/yellow-room.jpg',
    guest: { display_name: 'Marta Example' },
    status_label: 'Confirmed',
    status_colour: 'green',
    stay: { check_in_date: '2027-03-12', check_out_date: '2027-03-16', nights: 4 },
    guests: { total: 3 },
    financials: {
      grand_total: { amount: 48000, currency: 'EUR', formatted: '€480.00' },
      balance_due: { amount: 0, currency: 'EUR', formatted: '€0.00' },
    },
    ...overrides,
  }
}

function hubEntry(overrides: Record<string, unknown> = {}) {
  const none = { count: 0, items: [] }

  return {
    property_id: 'prp_1',
    property: { id: 'prp_1', name: 'Yellow Room', city: 'Porto', status: 'active' },
    name: 'Clara',
    initial: 'C',
    avatar: null,
    avatar_url: null,
    enabled: true,
    automatic_replies: false,
    auto_send: [],
    replies_on_its_own: false,
    auto_reply_blocker: null,
    provider: { key: 'echo', name: 'Echo', is_default: true },
    status: 'drafting_only',
    notable: { held: none, errors: none, handoffs: none, approvals: none, total: 0 },
    ...overrides,
  }
}

function answer(reply: string) {
  return {
    data: {
      answer: {
        reply,
        intent: 'operator_question',
        confidence: 0.9,
        would_auto_send: false,
        held_because: null,
        withheld: [],
        used_facts: [],
        is_simulated: false,
        simulation_reason: null,
        provider: 'echo',
        model: null,
        tokens: 0,
      },
      was_sent: false,
    },
  }
}

function renderCards({
  permissions = ['*'],
  rows = [booking()],
  agents = [hubEntry()],
}: { permissions?: string[]; rows?: Record<string, unknown>[]; agents?: Record<string, unknown>[] } = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET reservations': { body: page(rows) },
    'GET listings': { body: page([]) },
    'GET agents': { body: { data: agents, meta: { inbox_items_visible: true, switches: [] } } },
  })

  renderWithProviders(<ReservationsPage />)

  return server
}

describe('reservations as cards', () => {
  it('shows each booking’s guest, dates, status and the place’s photo', async () => {
    renderCards({
      rows: [
        booking(),
        booking({
          id: 'res_2',
          property_id: 'prp_2',
          property: { id: 'prp_2', name: 'Blue House' },
          cover_photo_url: null,
          guest: { display_name: 'Rui Example' },
          status: 'cancelled',
          status_label: 'Cancelled',
          status_colour: 'red',
          stay: { check_in_date: '2027-04-02', check_out_date: '2027-04-03', nights: 1 },
          guests: { total: null },
        }),
      ],
    })

    const marta = await screen.findByRole('article', { name: 'Marta Example' })
    expect(within(marta).getByRole('heading', { name: 'Marta Example' })).toBeInTheDocument()
    expect(within(marta).getByText(formatDateRange('2027-03-12', '2027-03-16'))).toBeInTheDocument()
    expect(within(marta).getByText('Confirmed')).toBeInTheDocument()
    expect(within(marta).getByText('Yellow Room')).toBeInTheDocument()
    expect(within(marta).getByText(/4 nights/)).toBeInTheDocument()
    expect(within(marta).getByText(/3 guests/)).toBeInTheDocument()
    expect(within(marta).getByRole('img', { name: 'Photo of Yellow Room' })).toHaveAttribute(
      'src',
      'https://images.example.test/yellow-room.jpg',
    )
    expect(within(marta).getByText('Paid')).toBeInTheDocument()

    // No photo: a placeholder with the place's initial, never a broken image.
    const rui = screen.getByRole('article', { name: 'Rui Example' })
    expect(within(rui).queryByRole('img')).not.toBeInTheDocument()
    expect(within(rui).getByText('B')).toBeInTheDocument()
    expect(within(rui).getByText('Cancelled')).toBeInTheDocument()
    expect(within(rui).getByText(/1 night\b/)).toBeInTheDocument()
    expect(within(rui).getByText('Guests not given')).toBeInTheDocument()
  })

  it('falls back to the placeholder when the photo will not load', async () => {
    renderCards()

    const photo = await screen.findByRole('img', { name: 'Photo of Yellow Room' })
    act(() => {
      photo.dispatchEvent(new Event('error'))
    })

    const card = screen.getByRole('article', { name: 'Marta Example' })
    expect(within(card).queryByRole('img')).not.toBeInTheDocument()
    expect(within(card).getByText('Y')).toBeInTheDocument()
  })

  it('keeps the table one choice away', async () => {
    renderCards()

    await screen.findByRole('article', { name: 'Marta Example' })
    await userEvent.click(screen.getByRole('radio', { name: 'Table' }))

    const table = screen.getByRole('table')
    expect(within(table).getByText('Marta Example')).toBeInTheDocument()
    expect(screen.queryByRole('article')).not.toBeInTheDocument()
  })
})

describe('asking the property’s agent about a booking', () => {
  it('shows the agent on the card and says what pressing it does', async () => {
    renderCards()

    const card = await screen.findByRole('article', { name: 'Marta Example' })
    const agent = await within(card).findByRole('button', { name: 'Ask Clara about Marta Example’s booking' })
    expect(within(agent).getByText('Clara')).toBeInTheDocument()

    await userEvent.hover(agent)
    expect(screen.getByRole('tooltip')).toHaveTextContent('Ask Clara about this booking')
    expect(screen.getByRole('tooltip')).toHaveTextContent('Nothing is sent to the guest')

    await userEvent.unhover(agent)
    expect(screen.queryByRole('tooltip')).not.toBeInTheDocument()

    // Keyboard focus says the same as pointing.
    act(() => agent.focus())
    expect(screen.getByRole('tooltip')).toHaveTextContent('Ask Clara about this booking')
  })

  it('opens a private chat about the booking and asks as the manager', async () => {
    const server = renderCards()
    server.on('POST properties/prp_1/agent/ask', { body: answer('She lands at 15:00 and asked for a cot.') })
    const user = userEvent.setup()

    const agent = await screen.findByRole('button', { name: 'Ask Clara about Marta Example’s booking' })
    await user.click(agent)

    const chat = screen.getByRole('dialog', { name: 'Ask Clara about Marta Example’s booking' })
    expect(within(chat).getByText('Only you see this; nothing is sent to the guest.')).toBeInTheDocument()
    const box = within(chat).getByRole('textbox', { name: 'Your question for Clara' })
    expect(box).toHaveFocus()

    await user.type(box, 'When does the guest arrive?{Enter}')

    expect(await within(chat).findByText('She lands at 15:00 and asked for a cot.')).toBeInTheDocument()
    expect(server.callsTo('POST', 'properties/prp_1/agent/ask')[0]?.body).toEqual({
      question: 'When does the guest arrive?',
      audience: 'operator',
      reservation_id: 'res_1',
      history: [],
    })
  })

  it('carries the conversation into a follow-up question', async () => {
    const server = renderCards()
    server.on('POST properties/prp_1/agent/ask', { body: answer('She lands at 15:00.') })
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Ask Clara about Marta Example’s booking' }))
    const chat = screen.getByRole('dialog')
    const box = within(chat).getByRole('textbox')

    await user.type(box, 'When does the guest arrive?{Enter}')
    await within(chat).findByText('She lands at 15:00.')

    await user.type(box, 'Did we answer her?')
    await user.click(within(chat).getByRole('button', { name: 'Send' }))

    await waitFor(() => expect(server.callsTo('POST', 'properties/prp_1/agent/ask')).toHaveLength(2))
    expect(server.callsTo('POST', 'properties/prp_1/agent/ask')[1]?.body).toMatchObject({
      question: 'Did we answer her?',
      audience: 'operator',
      reservation_id: 'res_1',
      history: [
        { role: 'guest', body: 'When does the guest arrive?' },
        { role: 'host', body: 'She lands at 15:00.' },
      ],
    })
  })

  it('closes on Escape and returns to the card', async () => {
    renderCards()
    const user = userEvent.setup()

    const agent = await screen.findByRole('button', { name: 'Ask Clara about Marta Example’s booking' })
    await user.click(agent)
    expect(screen.getByRole('dialog')).toBeInTheDocument()

    await user.keyboard('{Escape}')

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(agent).toHaveFocus()
  })

  it('shows no agent on a booking whose property has none', async () => {
    renderCards({
      rows: [
        booking(),
        booking({
          id: 'res_2',
          property_id: 'prp_2',
          property: { id: 'prp_2', name: 'Blue House' },
          guest: { display_name: 'Ines Example' },
        }),
      ],
      agents: [
        hubEntry(),
        // Never named and switched off: not an agent anybody set up.
        hubEntry({ property_id: 'prp_2', name: null, initial: null, enabled: false }),
      ],
    })

    // Once Yellow Room's agent is on its card, the list has arrived.
    await screen.findByRole('button', { name: 'Ask Clara about Marta Example’s booking' })

    const card = screen.getByRole('article', { name: 'Ines Example' })
    expect(within(card).queryByRole('button', { name: /^Ask / })).not.toBeInTheDocument()
    expect(within(card).queryByText('Agent')).not.toBeInTheDocument()
  })

  it('offers no agent to somebody who may not change the property', async () => {
    const server = renderCards({ permissions: ['reservations.view', 'properties.view'] })

    const card = await screen.findByRole('article', { name: 'Marta Example' })
    expect(within(card).queryByRole('button', { name: /^Ask / })).not.toBeInTheDocument()
    expect(within(card).queryByText('Clara')).not.toBeInTheDocument()
    // Not even asked for.
    expect(server.callsTo('GET', 'agents')).toHaveLength(0)
  })
})
