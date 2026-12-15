import { afterEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InboxPage } from '@/pages/InboxPage'
import type { GuestContext, StayUpsells } from '@/api/guestContext'
import type { Conversation } from '@/api/types'
import { alterationRequest, conversation, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import { stayFixture, threadTranslation } from '@/test/inboxToolsFixtures'

/**
 * Round 8 in the inbox: the guest sidebar beside the thread (a column on a
 * wide screen, remembered; a drawer over the conversation on a narrow one),
 * the "Needs attention" queue first among the tabs with its pills, and an
 * offer for the stay drafted into the reply, never sent.
 *
 * Every name and code here is made up.
 */

function contextFixture(overrides: Partial<GuestContext> = {}): GuestContext {
  return {
    conversation_id: 'con_1',
    guest: {
      id: 'gst_1',
      name: 'Marta Silva',
      first_name: 'Marta',
      initials: 'MS',
      language: 'pt',
      country_code: 'PT',
      notes: 'Prefers a quiet room.',
    },
    stay: {
      reservation_id: 'res_1',
      status: 'confirmed',
      status_label: 'Confirmed',
      property: { id: 'prp_1', name: 'Harbour House' },
      listing: { id: 'lst_1', name: 'Harbour Loft' },
      unit: null,
      timezone: 'Pacific/Auckland',
      check_in: { date: '2027-06-10', time: '15:00', at: '2027-06-10T15:00:00+12:00' },
      check_out: { date: '2027-06-14', time: '10:00', at: '2027-06-14T10:00:00+12:00' },
      nights: 4,
      guests: { adults: 2, children: 0, infants: 0, pets: 0, total: 2 },
      channel: 'airbnb',
      channel_label: 'Airbnb',
      confirmation_code: 'HMTEST1234',
      internal_code: 'T-ABC',
    },
    money: {
      currency: 'NZD',
      total: { amount: 84000, currency: 'NZD', formatted: '840.00' },
      payout: { amount: 71400, currency: 'NZD', formatted: '714.00' },
      payout_basis: 'The payout the channel reported for this booking.',
      balance_due: null,
    },
    change_requests: {
      pending: 1,
      latest: {
        id: 'alt_1',
        received_at: '2027-06-01T10:00:00+00:00',
        current: { check_in: '2027-06-10', check_out: '2027-06-14', nights: 4, guests: 2, total: null, nightly_rate: null },
        requested: { check_in: '2027-06-10', check_out: '2027-06-15', nights: 5, guests: 2, total: null, nightly_rate: null },
      },
    },
    arrival: {
      state: 'sent',
      at: '2027-06-09T14:02:00+12:00',
      arrives_in_days: 1,
      withheld: null,
      reasons: [],
      rule: 'Counted as sent when a message from a template that carries the door code went out.',
    },
    attention: [],
    can: { view_bookings: true, view_guest: true, edit_notes: true },
    ...overrides,
  }
}

function upsellsFixture(overrides: Partial<StayUpsells> = {}): StayUpsells {
  return {
    reservation_id: 'res_1',
    language: 'en',
    discount_percent: 10,
    offers: [
      {
        kind: 'extra_night',
        side: 'after',
        dates: ['2027-06-14'],
        nights: 1,
        new_check_in: '2027-06-10',
        new_check_out: '2027-06-15',
        usual: { amount: 12000, currency: 'EUR', formatted: '120.00' },
        price: { amount: 10800, currency: 'EUR', formatted: '108.00' },
        discount_percent: 10,
        discount_applied_percent: 10,
        floor_held: false,
        needs_price: false,
        text: 'Hi Marta, good news: the place is still free for the night of Monday 14 June, right after your stay.',
        price_note: 'The nightly rate from Habitat’s pricing.',
      },
    ],
    none_because: null,
    can_change_discount: false,
    property_id: 'prp_1',
    ...overrides,
  }
}

function renderInbox({
  route = '/',
  rows = [conversation()],
  summary = {},
  context = contextFixture(),
  upsells = upsellsFixture(),
  changeRequests = [],
  thread = {},
}: {
  thread?: Partial<Conversation>
  route?: string
  rows?: Conversation[]
  summary?: Record<string, number>
  context?: GuestContext
  upsells?: StayUpsells
  changeRequests?: ReturnType<typeof alterationRequest>[]
} = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send', 'reservations.view', 'guests.view'] }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations/summary': { body: { data: summary } },
    'GET conversations': { body: page(rows) },
    'GET conversations/con_1': { body: { data: conversation({ translation: threadTranslation(), ...thread }) } },
    'GET conversations/con_1/scheduled': { body: { data: [] } },
    'GET conversations/con_1/reply-suggestions': { body: { data: null } },
    'GET conversations/con_1/stay': { body: { data: stayFixture() } },
    'GET conversations/con_1/context': { body: { data: context } },
    'GET conversations/con_1/upsells': { body: { data: upsells, was_sent: false } },
    'GET reservations/res_1/alteration-requests': { body: { data: changeRequests } },
  })
  renderWithProviders(<InboxPage />, { route })

  return server
}

/** A window this wide: the queries the sidebar asks are answered by it. */
function windowWidth(width: number) {
  vi.stubGlobal(
    'matchMedia',
    vi.fn((query: string) => {
      const min = /min-width:\s*(\d+)px/.exec(query)
      return { matches: min !== null && width >= Number(min[1]), media: query } as MediaQueryList
    }),
  )
}

const composer = () => screen.getByPlaceholderText('Reply to the guest…')

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('the guest sidebar', () => {
  it('opens as a column on a wide screen, in place of the reservation line, and is remembered', async () => {
    windowWidth(1280)
    const user = userEvent.setup()
    renderInbox()

    // Closed to begin with below 1440px: the reservation panel is there.
    expect(await screen.findByRole('region', { name: 'Reservation' })).toBeInTheDocument()
    const toggle = screen.getByRole('button', { name: 'Guest details' })
    expect(toggle).toHaveAttribute('aria-pressed', 'false')

    await user.click(toggle)

    const sidebar = await screen.findByRole('complementary', { name: 'Guest details' })
    expect(toggle).toHaveAttribute('aria-pressed', 'true')
    expect(sidebar.closest('.inbox__thread')).toHaveClass('inbox__thread--context')
    expect(sidebar).not.toHaveClass('guest-sidebar--overlay')
    expect(await within(sidebar).findByText('Marta Silva')).toBeInTheDocument()
    // The same facts are in the sidebar, so the panel gives its height back.
    expect(screen.queryByRole('region', { name: 'Reservation' })).not.toBeInTheDocument()
    expect(localStorage.getItem('habitat.inbox.guest-details:usr_1')).toBe('open')

    // "Translate this chat" moves into the sidebar with it.
    expect(within(sidebar).getByRole('switch', { name: 'Translate this chat' })).toBeInTheDocument()

    await user.click(toggle)

    expect(screen.queryByRole('complementary', { name: 'Guest details' })).not.toBeInTheDocument()
    expect(await screen.findByRole('region', { name: 'Reservation' })).toBeInTheDocument()
    expect(localStorage.getItem('habitat.inbox.guest-details:usr_1')).toBe('closed')
  })

  it('opens from the reservation line, with every detail of the booking, and never pushes the conversation down', async () => {
    windowWidth(1280)
    const user = userEvent.setup()
    renderInbox()

    const line = await screen.findByRole('button', { name: /^Reservation.*Confirmed/ })
    const header = line.closest('.inbox__thread-header') as HTMLElement
    expect(within(header).queryByText('Check-in')).not.toBeInTheDocument()

    await user.click(line)

    const sidebar = await screen.findByRole('complementary', { name: 'Guest details' })
    expect(within(header).queryByText('Check-in')).not.toBeInTheDocument()
    // Grouped (round 10): the stay, the booking and the cancellation each
    // under their own heading, with short labels.
    const stay = await within(sidebar).findByRole('region', { name: 'Stay' })
    for (const label of ['Check-in', 'Check-out', 'Nights', 'Guests', 'Room']) {
      expect(within(stay).getByText(label)).toBeInTheDocument()
    }
    expect(within(stay).getByText('Guests').nextSibling).toHaveTextContent('2 adults, 1 child')
    expect(within(stay).getByText('Room').nextSibling).toHaveTextContent('Harbour Loft')
    const booking = within(sidebar).getByRole('region', { name: 'Booking' })
    for (const label of ['Status', 'Channel', 'Code', 'Booked', 'Total', 'Payout']) {
      expect(within(booking).getByText(label)).toBeInTheDocument()
    }
    expect(within(booking).getByText('HMTEST1234')).toBeInTheDocument()
    expect(within(booking).getByRole('button', { name: 'Copy airbnb confirmation code' })).toBeInTheDocument()
    // Airbnb in its dark red; bright red is for what is urgent.
    expect(within(booking).getByText('Airbnb')).toHaveClass('chip--wine')
    const cancellation = within(sidebar).getByRole('region', { name: 'Cancellation' })
    expect(within(cancellation).getByText('Refund now').nextSibling).toHaveTextContent('Full · €860.00 (100%)')
    expect(within(cancellation).getByText('Policy').nextSibling).toHaveTextContent('Firm')
    // The fine print is kept, folded.
    expect(within(cancellation).getByText('Policy details')).toBeInTheDocument()
    expect(cancellation).toHaveTextContent('Full refund up to 30 days before check-in.')
    expect(localStorage.getItem('habitat.inbox.guest-details:usr_1')).toBe('open')
  })

  it('opens from the reservation line over the conversation on a narrow screen', async () => {
    windowWidth(1024)
    const user = userEvent.setup()
    renderInbox()

    await user.click(await screen.findByRole('button', { name: /^Reservation.*Confirmed/ }))

    const drawer = await screen.findByRole('dialog', { name: 'Guest details' })
    expect(await within(drawer).findByText('Booked')).toBeInTheDocument()
  })

  it('opens where it was left', async () => {
    windowWidth(1280)
    localStorage.setItem('habitat.inbox.guest-details:usr_1', 'open')
    renderInbox()

    expect(await screen.findByRole('complementary', { name: 'Guest details' })).toBeInTheDocument()
    expect(screen.queryByRole('region', { name: 'Reservation' })).not.toBeInTheDocument()
  })

  it('opens to begin with from 1440px when nothing is remembered', async () => {
    windowWidth(1440)
    renderInbox()

    expect(await screen.findByRole('complementary', { name: 'Guest details' })).toBeInTheDocument()
  })

  it('opens over the conversation on a narrow screen, closes with Escape and gives the focus back', async () => {
    windowWidth(1024)
    const user = userEvent.setup()
    renderInbox()

    const toggle = await screen.findByRole('button', { name: 'Guest details' })
    await screen.findByRole('region', { name: 'Reservation' })
    await user.click(toggle)

    const drawer = await screen.findByRole('dialog', { name: 'Guest details' })
    expect(drawer).toHaveClass('guest-sidebar--overlay')
    expect(drawer.closest('.inbox__thread')).toHaveClass('inbox__thread--drawer')
    expect(drawer.closest('.inbox__thread')).not.toHaveClass('inbox__thread--context')
    await waitFor(() => expect(within(drawer).getByRole('button', { name: 'Close guest details' })).toHaveFocus())

    await user.keyboard('{Escape}')

    expect(screen.queryByRole('dialog', { name: 'Guest details' })).not.toBeInTheDocument()
    await waitFor(() => expect(screen.getByRole('button', { name: 'Guest details' })).toHaveFocus())
    // A drawer opened on a narrow screen is not remembered as the column's choice.
    expect(localStorage.getItem('habitat.inbox.guest-details:usr_1')).toBeNull()
  })

  it('shows the stay on the property’s clock, the money in its currency, the change request and the arrival details without the code', async () => {
    windowWidth(1440)
    const user = userEvent.setup()
    renderInbox()

    const sidebar = await screen.findByRole('complementary', { name: 'Guest details' })
    expect(await within(sidebar).findByText(/Times in Auckland time/)).toBeInTheDocument()
    expect(within(sidebar).getByText('NZ$840.00')).toBeInTheDocument()
    expect(within(sidebar).getByText('NZ$714.00')).toBeInTheDocument()
    expect(within(sidebar).getByText('1 change request')).toBeInTheDocument()
    expect(within(sidebar).getByText(/^Code sent /)).toBeInTheDocument()
    expect(within(sidebar).getByLabelText('Internal notes about this guest')).toHaveValue('Prefers a quiet room.')

    await user.click(within(sidebar).getByRole('button', { name: 'Review' }))
    expect(screen.getByRole('button', { name: 'Hide notices' })).toHaveAttribute('aria-expanded', 'true')
  })

  it('takes "Review" to the change request card itself', async () => {
    windowWidth(1440)
    const user = userEvent.setup()
    const scrolled = vi.spyOn(Element.prototype, 'scrollIntoView')
    renderInbox({ changeRequests: [alterationRequest()] })

    const sidebar = await screen.findByRole('complementary', { name: 'Guest details' })
    await screen.findByLabelText("The guest's change requests")
    await user.click(within(sidebar).getByRole('button', { name: 'Review' }))

    await waitFor(() =>
      expect(scrolled.mock.contexts.some((element) => (element as Element).classList.contains('change-requests'))).toBe(true),
    )
    scrolled.mockRestore()
  })

  it('groups who the guest is and how to reach them, leaving out what it does not know', async () => {
    windowWidth(1440)
    renderInbox({
      thread: {
        guest: {
          id: 'gst_1',
          first_name: 'Marta',
          last_name: 'Silva',
          display_name: 'Marta Silva',
          email: 'marta@example.test',
          phone: '+351 900 000 000',
          country_code: 'PT',
          language: 'pt',
          stats: { reservations: 1, nights: 4, lifetime_value: null, first_stay_date: null, last_stay_date: null, is_returning: false },
        },
      },
    })

    const sidebar = await screen.findByRole('complementary', { name: 'Guest details' })
    const guest = await within(sidebar).findByRole('region', { name: 'Guest' })
    expect(within(guest).getByText('Language').nextSibling).toHaveTextContent('Portuguese')
    expect(within(guest).getByText('Country').nextSibling).toHaveTextContent('Portugal')
    expect(within(guest).getByRole('link', { name: 'marta@example.test' })).toHaveAttribute('href', 'mailto:marta@example.test')
    expect(within(guest).getByRole('link', { name: '+351 900 000 000' })).toHaveAttribute('href', 'tel:+351900000000')
    // Every group has a heading, in the order they are looked for.
    expect(within(sidebar).getAllByRole('heading').map((heading) => heading.textContent)).toEqual([
      'Stay',
      'Booking',
      'Cancellation',
      'Arrival details',
      'Guest',
      expect.stringContaining('Internal notes'),
    ])
  })

  it('leaves the guest group out when there is nothing to say', async () => {
    windowWidth(1440)
    renderInbox({ context: contextFixture({ guest: { ...contextFixture().guest!, language: null, country_code: null } }) })

    const sidebar = await screen.findByRole('complementary', { name: 'Guest details' })
    await within(sidebar).findByRole('region', { name: 'Stay' })
    expect(within(sidebar).queryByRole('region', { name: 'Guest' })).not.toBeInTheDocument()
  })

  it('says when the arrival details are held back or not sent yet', async () => {
    windowWidth(1440)
    renderInbox({
      context: contextFixture({
        arrival: { state: 'withheld', at: null, arrives_in_days: 0, withheld: 'balance_unpaid', reasons: [], rule: '' },
      }),
    })

    expect(await screen.findByText('Withheld: balance unpaid')).toBeInTheDocument()
  })
})

describe('the "Needs attention" queue', () => {
  it('is the first tab, with its count from the summary', async () => {
    renderInbox({ summary: { all: 4, needs_attention: 3 } })

    const tabs = await screen.findByRole('group', { name: 'Show' })
    const [first] = within(tabs).getAllByRole('button')
    if (first === undefined) throw new Error('no tabs')
    await waitFor(() => expect(first).toHaveTextContent('Needs attention3'))
    expect(within(first).getByText('3')).toHaveClass('inbox__count--alert')
  })

  it('shows why each thread is there, the wait turning red past an hour, and on the thread header', async () => {
    const server = renderInbox({
      route: '/?filter=needs_attention',
      rows: [
        conversation({
          attention_reasons: [
            { key: 'pending_change', label: 'Change request' },
            { key: 'waiting', label: 'Waiting', minutes: 42, since: '2027-06-01T10:00:00+00:00' },
          ],
        }),
        conversation({
          id: 'con_2',
          title: 'Ines Example',
          attention_reasons: [
            { key: 'arrival', label: 'Arrives today · no code sent' },
            { key: 'waiting', label: 'Waiting', minutes: 75 },
          ],
        }),
      ],
      context: contextFixture({ attention: [{ key: 'needs_help', label: 'Needs help' }] }),
    })

    expect(await screen.findByText('Waiting 42 min')).toHaveClass('chip--amber')
    expect(screen.getByText('Waiting 1 h 15 min')).toHaveClass('chip--rose')
    expect(screen.getAllByText('Change request')[0]).toBeInTheDocument()
    expect(screen.getByText('Arrives today · no code sent')).toBeInTheDocument()
    expect(server.callsTo('GET', 'conversations')[0]?.query.get('filter')).toBe('needs_attention')

    const header = (await screen.findByRole('region', { name: 'Reservation' })).closest('.inbox__thread-header') as HTMLElement
    expect(await within(header).findByText('Needs help')).toHaveClass('chip--rose')
  })
})

describe('offers for the stay', () => {
  it('drafts the offer into the reply in one click, and sends nothing', async () => {
    const user = userEvent.setup()
    const server = renderInbox()

    const chip = await screen.findByRole('button', { name: /^Offer extra night · .* · €108\.00: put the offer in the reply$/ })
    await user.type(composer(), 'Thanks for booking!')
    await user.click(chip)

    expect(composer()).toHaveValue(
      'Thanks for booking!\n\nHi Marta, good news: the place is still free for the night of Monday 14 June, right after your stay.',
    )
    expect(server.calls.filter((call) => call.method !== 'GET')).toHaveLength(0)
    expect(server.callsTo('GET', 'conversations/con_1/upsells')[0]?.query.get('language')).toBe('en')
  })

  it('moves into the guest sidebar while it is open, leaving the composer as it was', async () => {
    windowWidth(1440)
    const user = userEvent.setup()
    const server = renderInbox()

    const offers = await screen.findByRole('region', { name: 'Offers for this stay' })
    expect(screen.queryByRole('button', { name: /: put the offer in the reply$/ })).not.toBeInTheDocument()

    await user.click(within(offers).getByRole('button', { name: /^Offer extra night · .* · €108\.00$/ }))

    expect(composer()).toHaveValue('Hi Marta, good news: the place is still free for the night of Monday 14 June, right after your stay.')
    expect(server.calls.filter((call) => call.method !== 'GET')).toHaveLength(0)
  })

  it('shows nothing when there is nothing to offer', async () => {
    renderInbox({ upsells: upsellsFixture({ offers: [], none_because: 'nothing_free' }) })

    await screen.findByRole('region', { name: 'Reservation' })
    await waitFor(() => expect(screen.queryByRole('button', { name: /^Offer / })).not.toBeInTheDocument())
  })
})
