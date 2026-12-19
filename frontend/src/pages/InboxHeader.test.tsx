import { afterEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import { InboxPage } from '@/pages/InboxPage'
import type { GuestContext } from '@/api/guestContext'
import type { Conversation, Property } from '@/api/types'
import { conversation, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import { stayFixture, threadTranslation } from '@/test/inboxToolsFixtures'

/**
 * The thread header trimmed to the essentials (round 10): the guest, the
 * booking's status, the dates and the room, in one line, plus whichever
 * extra details the person chose in Settings > Display (the property's local
 * time to begin with). And the channel's label in the list: Airbnb in a dark
 * red, bright red kept for what is urgent.
 *
 * Every name and code here is made up.
 */
const PROPERTY = { id: 'prp_1', name: 'Harbour House', timezone: 'Europe/Lisbon' } as unknown as Property

const CONTEXT = {
  conversation_id: 'con_1',
  guest: { id: 'gst_1', name: 'Marta Silva', first_name: 'Marta', initials: 'MS', language: 'pt', country_code: 'PT', notes: null },
  stay: null,
  money: {
    currency: 'EUR',
    total: { amount: 86000, currency: 'EUR', formatted: '860.00' },
    payout: { amount: 73100, currency: 'EUR', formatted: '731.00' },
    payout_basis: null,
    balance_due: null,
  },
  change_requests: null,
  arrival: null,
  attention: [],
  can: { view_bookings: true, view_guest: true, edit_notes: false },
} satisfies GuestContext

function renderInbox({
  display,
  rows = [conversation({ property: PROPERTY })],
}: { display?: Record<string, unknown>; rows?: Conversation[] } = {}) {
  const me = session({ permissions: ['messages.view', 'messages.send'] })
  const server = stubApi({
    'GET auth/me': { body: display !== undefined ? { ...me, user: { ...me.user, display } } : me },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations/summary': { body: { data: {} } },
    'GET conversations': { body: page(rows) },
    'GET conversations/con_1': {
      body: { data: conversation({ property: PROPERTY, translation: threadTranslation() }) },
    },
    'GET conversations/con_1/scheduled': { body: { data: [] } },
    'GET conversations/con_1/reply-suggestions': { body: { data: null } },
    'GET conversations/con_1/stay': { body: { data: stayFixture() } },
    'GET conversations/con_1/context': { body: { data: CONTEXT } },
  })
  renderWithProviders(<InboxPage />)

  return server
}

/** The header's booking line: the button that opens the guest details. */
const bookingLine = () => screen.findByRole('button', { name: /^Reservation.*Confirmed/ })

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('the thread header', () => {
  it('says only the essentials and the property’s local time to begin with', async () => {
    const server = renderInbox()

    const line = await bookingLine()
    expect(line).toHaveTextContent('Confirmed')
    expect(line).toHaveTextContent(/10\s*–\s*14 Jun 2027/)
    expect(line).toHaveTextContent('Harbour House')
    expect(line).toHaveTextContent('Lisbon time')
    // Said once: no second line repeating the booking.
    const header = line.closest('.inbox__thread-header') as HTMLElement
    expect(header.querySelector('.inbox__thread-meta')).toBeNull()
    // The rest is in the guest details, not here.
    expect(line).not.toHaveTextContent('HMTEST1234')
    expect(line).not.toHaveTextContent('Airbnb')
    expect(line).not.toHaveTextContent('nights')
    // Nothing asks for the guest details just for the header.
    expect(server.callsTo('GET', 'conversations/con_1/context')).toHaveLength(0)
  })

  it('adds the details chosen in Settings, in a fixed order, the channel in its colour', async () => {
    renderInbox({ display: { inbox_header_details: ['guests', 'code', 'channel', 'nights', 'language', 'money'] } })

    const line = await bookingLine()
    await waitFor(() => expect(line).toHaveTextContent('€731.00 payout'))
    // Airbnb as its mark in a dark red circle, still read out as "Airbnb".
    const airbnb = within(line).getByRole('img', { name: 'Airbnb' })
    expect(airbnb).toHaveClass('channel-badge--airbnb')
    expect(airbnb).not.toHaveTextContent('Airbnb')
    expect(line).toHaveTextContent('HMTEST1234')
    expect(line).toHaveTextContent('4 nights')
    expect(line).toHaveTextContent('3 guests')
    expect(line).toHaveTextContent('Portuguese · Portugal')
    expect(line).not.toHaveTextContent('Lisbon time')
    expect(airbnb.compareDocumentPosition(within(line).getByText('HMTEST1234')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
  })

  it('keeps to the essentials alone when nothing extra is chosen', async () => {
    renderInbox({ display: { inbox_header_details: [] } })

    const line = await bookingLine()
    expect(line).toHaveTextContent('Harbour House')
    expect(line).not.toHaveTextContent('Lisbon time')
  })

  it('says the same line on its own while the guest details are open beside the chat', async () => {
    vi.stubGlobal(
      'matchMedia',
      vi.fn((query: string) => ({ matches: /min-width/.test(query), media: query }) as MediaQueryList),
    )
    renderInbox()

    await screen.findByRole('complementary', { name: 'Guest details' })
    const meta = document.querySelector('.inbox__thread-meta') as HTMLElement
    await waitFor(() => expect(meta).toHaveTextContent('Confirmed'))
    expect(meta).toHaveTextContent('Harbour House')
    expect(meta).toHaveTextContent('Lisbon time')
    expect(screen.queryByRole('region', { name: 'Reservation' })).not.toBeInTheDocument()
  })
})

describe('the channel label in the list', () => {
  it('shows Airbnb as its mark in a dark red circle, the rest by name, and bright red stays for what is urgent', async () => {
    renderInbox({
      rows: [
        conversation({ property: PROPERTY, channel: 'hostex', source_channel: 'airbnb' }),
        conversation({
          id: 'con_2',
          title: 'Ines Example',
          channel: 'direct',
          needs_human: { since: '2027-06-01T10:00:00+00:00', reason: null },
        }),
      ],
    })

    await bookingLine()
    const list = document.querySelector('.inbox__list') as HTMLElement
    const airbnb = within(list).getByRole('img', { name: 'Airbnb' })
    expect(airbnb).toHaveClass('channel-badge--airbnb')
    expect(airbnb).not.toHaveClass('chip--rose')
    // The word is gone from the badge; the mark and its label stand for it.
    expect(within(list).queryByText('Airbnb')).toBeNull()
    expect(airbnb.querySelector('svg')).not.toBeNull()
    expect(within(list).getByText('Direct booking')).toHaveClass('chip--slate')
    expect(within(list).getByText('Needs help')).toHaveClass('chip--rose')
  })
})
