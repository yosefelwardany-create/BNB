import { describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { CalendarPage } from '@/pages/CalendarPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import { addCalendarDays, toDateInput } from '@/lib/format'

/**
 * A booking that exists shows up here, with a name on it.
 *
 * The calendar used to ask the server for published listings only, while the
 * booking engine sold draft ones — so a property added by hand had a paid stay
 * against it and no row at all. What got reported was the simple version of that:
 * there is a reservation and the calendar does not show it.
 *
 * The two things worth pinning are that the row appears whatever the listing's
 * status, and that the guest's name lands on the nights they are actually there.
 */
function day(date: string, overrides: Record<string, unknown> = {}) {
  return {
    date,
    available: true,
    total_units: 1,
    sold_units: 0,
    blocked_units: 0,
    remaining_units: 1,
    occupancy_rate: 0,
    manually_blocked: false,
    minimum_nights: 1,
    maximum_nights: null,
    closed_to_arrival: false,
    closed_to_departure: false,
    rate_override: null,
    note: null,
    reservation_ids: [],
    block_ids: [],
    ...overrides,
  }
}

/** Nine days from today, so the fixture lines up with whatever today is. */
function dates(): string[] {
  const list: string[] = []
  const from = new Date()

  for (let index = 0; index < 9; index++) {
    list.push(addCalendarDays(toDateInput(from), index))
  }

  return list
}

function renderCalendar({
  listingStatus = 'draft',
  listingId = 'lst_1',
  reservationListingId = 'lst_1',
  organizationTimezone = 'UTC',
  sourceBlocked = false,
  night,
  reservation,
  row,
  permissions = ['*'],
}: {
  listingStatus?: string
  listingId?: string
  reservationListingId?: string | null
  organizationTimezone?: string
  sourceBlocked?: boolean
  /** Anything else a night carries, such as its price. */
  night?: (date: string, index: number) => Record<string, unknown>
  /** Anything else the booking carries, such as where it was made. */
  reservation?: Record<string, unknown>
  /** Anything else the listing's row carries, such as its floor. */
  row?: Record<string, unknown>
  permissions?: string[]
} = {}) {
  const all = dates()
  const soldFrom = all[2]!
  const soldTo = all[5]!

  const server = stubApi({
    'GET auth/me': { body: session({ permissions, organization: { ...session().organization!, timezone: organizationTimezone } }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET properties': { body: { data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 } } },
    'GET calendar': {
      body: {
        from: all[0],
        to: all[8],
        listings: [
          {
            listing_id: listingId,
            listing_name: 'Whole flat',
            listing_status: listingStatus,
            property_id: 'prp_1',
            property_name: 'Alfama Terrace',
            timezone: 'Europe/Lisbon',
            currency: 'EUR',
            inventory_scope: 'property',
            days: all.map((date, index) => ({
              ...(date >= soldFrom && date < soldTo
                ? day(date, { available: false, sold_units: 1, occupancy_rate: 100, reservation_ids: ['res_1'] })
                : day(date, sourceBlocked && date === all[6] ? { available: false, blocked_units: 1, remaining_units: 0, source_available: false, source_synced_at: '2026-10-03T00:00:00Z' } : {})),
              ...(night?.(date, index) ?? {}),
            })),
            summary: { nights: 9, sold: 3, blocked: 0, occupancy_rate: 33 },
            ...row,
          },
        ],
        reservations: [
          {
            id: 'res_1',
            confirmation_code: 'HB-000001',
            property_id: 'prp_1',
            listing_id: reservationListingId,
            unit_id: null,
            status: 'confirmed',
            status_colour: 'emerald',
            guest_name: 'Ana Silva',
            check_in_date: soldFrom,
            check_out_date: soldTo,
            nights: 3,
            guests: 2,
            source: 'direct',
            balance_due: 0,
            currency: 'EUR',
            ...reservation,
          },
        ],
        blocks: [],
      },
    },
  })

  renderWithProviders(<CalendarPage />)

  return server
}

describe('the calendar', () => {
  it('shows imported unavailable nights separately from named bookings', async () => {
    renderCalendar({ sourceBlocked: true })
    const blocked = await screen.findByTitle(/Unavailable \(booked or blocked\)/)
    expect(blocked).toHaveTextContent('×')
    expect(blocked).toHaveClass('calendar__day--blocked')
    expect(screen.getAllByTitle(/Guest: Ana Silva/)).toHaveLength(3)
  })
  it('Today returns to the organization day when UTC is still yesterday', async () => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date('2026-10-02T23:30:00Z'))
    try {
      renderCalendar({ organizationTimezone: 'Africa/Cairo' })
      await screen.findByText('Whole flat')
      const from = screen.getByLabelText('From')
      fireEvent.change(from, { target: { value: '2026-09-01' } })
      await userEvent.click(screen.getByRole('button', { name: 'Today' }))
      expect(from).toHaveValue('2026-10-03')
    } finally {
      vi.useRealTimers()
    }
  })

  it('keeps each date and occupied night aligned across daylight saving changes', async () => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date('2026-03-07T15:00:00Z'))
    try {
      renderCalendar()
      const occupied = await screen.findAllByTitle(/Guest: Ana Silva/)
      expect(occupied.map((cell) => cell.title.slice(0, 10))).toEqual(['2026-03-09', '2026-03-10', '2026-03-11'])
      const headings = screen.getAllByRole('columnheader').slice(1, 4)
      expect(headings.map((heading) => heading.querySelector('.strong')?.textContent)).toEqual(['7', '8', '9'])
    } finally {
      vi.useRealTimers()
    }
  })

  it('shows a row for a listing that is only a draft', async () => {
    renderCalendar({ listingStatus: 'draft' })

    // The row exists at all, which is the whole of the original complaint.
    expect(await screen.findByText('Whole flat')).toBeInTheDocument()

    // And says it is not on sale, because a grid that looked the same either way
    // would imply the flat was live to guests when it is not.
    expect(screen.getByText(/not on sale · draft/)).toBeInTheDocument()
  })

  it('does not label a published listing as anything', async () => {
    renderCalendar({ listingStatus: 'published' })

    expect(await screen.findByText('Whole flat')).toBeInTheDocument()
    expect(screen.queryByText(/not on sale/)).not.toBeInTheDocument()
  })

  it('puts the guest’s name on the nights they are there', async () => {
    renderCalendar()

    const cells = await screen.findAllByTitle(/Ana Silva/)

    expect(cells).toHaveLength(3)
  })

  it('still names the guest when the booking carries no listing', async () => {
    // Reachable because the column is nullable. The fallback to the property was
    // written and could never fire, since rows are keyed by listing — a booking
    // like this showed as sold with nobody's name against it.
    renderCalendar({ reservationListingId: null })

    expect(await screen.findAllByTitle(/Ana Silva/)).toHaveLength(3)
  })
})

/**
 * Unblocking dates.
 *
 * `DELETE calendar/blocks/{id}` has always existed and nothing in the interface
 * called it, so blocking dates was a one-way door: the nights stayed shut, every
 * booking across them came back "already booked or blocked", and there was no way
 * to see which block was doing it. What got reported was the short version —
 * still blocked dates.
 */
describe('prices', () => {
  it('shows each night’s price, and which were set by hand', async () => {
    const all = dates()
    renderCalendar({ night: (_date, index) => (index === 7 ? { rate: 17500, rate_override: 17500 } : { rate: 9500 }) })

    const usual = await screen.findByTitle(new RegExp(`^${all[0]} · .*Price 95\\.00 EUR$`))
    expect(within(usual).getByText('95')).not.toHaveClass('calendar__price--set')

    const christmas = screen.getByTitle(new RegExp(`^${all[7]} · .*Price 175\\.00 EUR, set by hand$`))
    expect(within(christmas).getByText('175')).toHaveClass('calendar__price--set')

    // A booked night still says what it was sold at.
    expect(within(screen.getByTitle(new RegExp(`^${all[2]} · `))).getByText('95')).toBeInTheDocument()
  })

  it('marks a night with no price, which channels refuse', async () => {
    const all = dates()
    renderCalendar({ night: (_date, index) => ({ rate: index === 1 ? 0 : 9500 }) })

    const unpriced = await screen.findByTitle(new RegExp(`^${all[1]} · .*No price: channels refuse this night$`))
    expect(within(unpriced).getByText('0')).toHaveClass('calendar__price--none')
  })

  it('shows a price with its pennies when it has them', async () => {
    const all = dates()
    renderCalendar({ night: () => ({ rate: 45623 }) })

    const cell = await screen.findByTitle(new RegExp(`^${all[0]} · .*Price 456\\.23 EUR$`))
    expect(within(cell).getByText('456.23')).toBeInTheDocument()
  })
})

describe('where each booking was made', () => {
  it('marks a booking from Airbnb on its nights, and in the legend', async () => {
    const all = dates()
    renderCalendar({ reservation: { source: 'channex', channel: 'airbnb', channel_name: 'Airbnb' } })

    const night = await screen.findByTitle(new RegExp(`^${all[2]} · .*Guest: Ana Silva · Airbnb`))
    expect(within(night).getByText('A')).toHaveClass('calendar__channel--airbnb')
    expect(screen.getByRole('list', { name: 'Booking channels' })).toHaveTextContent('Airbnb')
  })

  it('marks a booking made on the booking website', async () => {
    const all = dates()
    renderCalendar({ reservation: { source: 'website', channel: 'website' } })

    const night = await screen.findByTitle(new RegExp(`^${all[3]} · .*Guest: Ana Silva · Website`))
    expect(within(night).getByText('W')).toHaveClass('calendar__channel--website')
  })

  it('names a channel it has no letter for', async () => {
    const all = dates()
    renderCalendar({ reservation: { source: 'channex', channel: 'hotels.com', channel_name: 'Hotels.com' } })

    const night = await screen.findByTitle(new RegExp(`^${all[2]} · .*Guest: Ana Silva · Hotels\\.com`))
    expect(within(night).getByText('C')).toHaveClass('calendar__channel--other')
  })
})

describe('blocked dates', () => {
  function withBlock(overrides: Record<string, unknown> = {}) {
    const all = dates()

    return {
      id: 'blk_1',
      property_id: 'prp_1',
      unit_id: null,
      kind: 'maintenance',
      label: 'Boiler replaced',
      start_date: all[2]!,
      end_date: all[5]!,
      nights: 3,
      ...overrides,
    }
  }

  function renderWithBlocks(permissions: string[] = ['*'], blocks = [withBlock()]) {
    const all = dates()
    const server = stubApi({
      'GET auth/me': { body: session({ permissions }) },
      'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
      'GET properties': { body: { data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 } } },
      'GET calendar': {
        body: {
          from: all[0],
          to: all[8],
          listings: [
            {
              listing_id: 'lst_1',
              listing_name: 'Whole flat',
              listing_status: 'published',
              property_id: 'prp_1',
              property_name: 'Alfama Terrace',
              timezone: 'Europe/Lisbon',
              currency: 'EUR',
              inventory_scope: 'property',
              days: all.map((date) => day(date)),
              summary: { nights: 9, sold: 0, blocked: 3, occupancy_rate: 0 },
            },
          ],
          reservations: [],
          blocks,
        },
      },
    })

    renderWithProviders(<CalendarPage />)

    return server
  }

  it('names the block that shut the dates, and which property', async () => {
    renderWithBlocks()

    // A shaded cell does not say which block shut it, and the block payload
    // carries only a property id — not something to ask anybody to recognise.
    expect(await screen.findByText('Boiler replaced')).toBeInTheDocument()
    expect(screen.getByText(/Blocked dates in this range/)).toBeInTheDocument()
    expect(screen.getAllByText('Alfama Terrace').length).toBeGreaterThan(0)
  })

  it('unblocks them', async () => {
    const server = renderWithBlocks()
    server.on('DELETE calendar/blocks/blk_1', { body: { message: 'Block removed.' } })

    await userEvent.click(await screen.findByRole('button', { name: /Unblock/ }))

    expect(server.callsTo('DELETE', 'calendar/blocks/blk_1')).toHaveLength(1)
  })

  it('says nothing when there is nothing blocked', async () => {
    renderWithBlocks(['*'], [])

    expect(await screen.findByText('Whole flat')).toBeInTheDocument()
    expect(screen.queryByText(/Blocked dates in this range/)).not.toBeInTheDocument()
  })

  it('shows the block but not the button to somebody who may only look', async () => {
    renderWithBlocks(['calendar.view'])

    expect(await screen.findByText('Boiler replaced')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Unblock/ })).not.toBeInTheDocument()
  })
})

/**
 * Changing what a night costs and the rules for staying it.
 *
 * The endpoint existed and nothing on any screen called it, so a price for one
 * night, a minimum stay, an arrival rule or a stop-sell could only be set
 * through the API. Channex certifies by watching exactly those changes being
 * made in the product, so this is where they are made.
 */
describe('changing nights', () => {
  it('sends only what was filled in, with the price in minor units', async () => {
    const server = renderCalendar({ listingId: 'lst_1' })
    server.on('PATCH calendar/listings/lst_1/days', { body: { message: '1 date(s) updated.', updated: 1 } })

    // Offered once there is a listing to change.
    await screen.findByText('Whole flat')
    await userEvent.click(screen.getByRole('button', { name: /Change nights/ }))

    await userEvent.selectOptions(screen.getByLabelText(/^Listing/), 'lst_1')
    fireEvent.change(screen.getByLabelText(/^First night/), { target: { value: '2026-11-22' } })
    fireEvent.change(screen.getByLabelText(/^Last night/), { target: { value: '2026-11-22' } })
    await userEvent.type(screen.getByLabelText('Price per night'), '456.23')
    await userEvent.type(screen.getByLabelText('Minimum nights'), '3')
    await userEvent.selectOptions(screen.getByLabelText('Closed to arrival'), 'yes')

    await userEvent.click(screen.getByRole('button', { name: 'Save these nights' }))

    // Nothing left as it was is sent: a price change must not quietly clear
    // an arrival rule somebody set last week.
    expect(server.callsTo('PATCH', 'calendar/listings/lst_1/days')[0]?.body).toEqual({
      from: '2026-11-22',
      to: '2026-11-22',
      rate_override: 45623,
      minimum_nights: 3,
      closed_to_arrival: true,
    })
  })

  it('can lift a restriction as well as set one', async () => {
    const server = renderCalendar({ listingId: 'lst_1' })
    server.on('PATCH calendar/listings/lst_1/days', { body: { message: '3 date(s) updated.', updated: 3 } })

    // Offered once there is a listing to change.
    await screen.findByText('Whole flat')
    await userEvent.click(screen.getByRole('button', { name: /Change nights/ }))

    await userEvent.selectOptions(screen.getByLabelText(/^Listing/), 'lst_1')
    fireEvent.change(screen.getByLabelText(/^First night/), { target: { value: '2026-11-14' } })
    fireEvent.change(screen.getByLabelText(/^Last night/), { target: { value: '2026-11-16' } })
    await userEvent.selectOptions(screen.getByLabelText('Closed to sale (stop sell)'), 'no')

    await userEvent.click(screen.getByRole('button', { name: 'Save these nights' }))

    expect(server.callsTo('PATCH', 'calendar/listings/lst_1/days')[0]?.body).toEqual({
      from: '2026-11-14',
      to: '2026-11-16',
      is_blocked: false,
    })
  })
})

/**
 * A night's manual price, changed or removed from its cell.
 *
 * The same endpoint and body as "Change nights" for one night, so the floor,
 * the permissions and the push to the channels are the calendar's own. The
 * cell changes at once and goes back, with the server's reason, if refused.
 */
describe('a manual price, on the spot', () => {
  const DAYS = 'calendar/listings/lst_1/days'

  function held(answer: { status?: number; body?: unknown }) {
    let release = () => {}
    const handler = () =>
      new Promise<{ status?: number; body?: unknown }>((resolve) => {
        release = () => resolve(answer)
      })

    return { handler, release: () => release() }
  }

  function withManualPrice(permissions?: string[]) {
    return renderCalendar({
      listingStatus: 'published',
      night: (_date, index) => (index === 7 ? { rate: 15000, rate_override: 15000 } : { rate: 9500 }),
      row: { floor: 8000, automatic_pricing: true },
      permissions,
    })
  }

  const BUTTON = /^Manual price €150 on .*, Alfama Terrace — Whole flat: change or remove$/

  it('changes it from the cell at once, and puts it back with the reason when refused', async () => {
    const all = dates()
    const server = withManualPrice()
    const patch = held({
      status: 422,
      body: {
        message: 'Below the minimum.',
        errors: { rate_override: ['That is below this property’s minimum nightly price of 170.00 EUR. Nothing was changed.'] },
      },
    })
    server.on(`PATCH ${DAYS}`, patch.handler)

    const button = await screen.findByRole('button', { name: BUTTON })
    expect(button).toHaveTextContent('150')
    await userEvent.click(button)

    const editor = await screen.findByRole('dialog', { name: 'Manual price' })
    expect(editor).toHaveTextContent('In the listing’s own currency. Not below the minimum nightly price, €80.')
    const input = within(editor).getByLabelText('Price for the night')
    await userEvent.clear(input)
    await userEvent.type(input, '160')
    await userEvent.click(within(editor).getByRole('button', { name: 'Save price' }))

    const cell = screen.getByTitle(new RegExp(`^${all[7]} · `))
    await waitFor(() => expect(within(cell).getByText('160')).toHaveClass('calendar__price--pending'))
    await waitFor(() => expect(server.callsTo('PATCH', DAYS)).toHaveLength(1))
    expect(server.callsTo('PATCH', DAYS)[0]?.body).toEqual({ from: all[7], to: all[7], rate_override: 16000 })

    patch.release()

    await waitFor(() => expect(within(cell).getByRole('button', { name: BUTTON })).toHaveTextContent('150'))
    expect(screen.getByRole('alert')).toHaveTextContent(
      /The manual price was not saved for Alfama Terrace — Whole flat on .*: That is below this property’s minimum nightly price of 170\.00 EUR/,
    )
  })

  it('removes it after confirming, and asks the calendar again', async () => {
    const all = dates()
    const server = withManualPrice()
    const patch = held({ body: { message: '1 date(s) updated.', updated: 1 } })
    server.on(`PATCH ${DAYS}`, patch.handler)

    await userEvent.click(await screen.findByRole('button', { name: BUTTON }))
    const editor = await screen.findByRole('dialog', { name: 'Manual price' })
    await userEvent.click(within(editor).getByRole('button', { name: 'Remove manual price' }))

    // Automatic is on for the property, so it says when the strategies come back.
    expect(editor).toHaveTextContent('with Automatic on, the strategies set it again at the next recompute')
    expect(server.callsTo('PATCH', DAYS)).toHaveLength(0)
    await userEvent.click(within(editor).getByRole('button', { name: 'Remove manual price' }))

    const cell = screen.getByTitle(new RegExp(`^${all[7]} · `))
    await waitFor(() => expect(within(cell).getByText('…')).toBeInTheDocument())
    await waitFor(() => expect(server.callsTo('PATCH', DAYS)).toHaveLength(1))
    expect(server.callsTo('PATCH', DAYS)[0]?.body).toEqual({ from: all[7], to: all[7], rate_override: null })

    const asked = server.callsTo('GET', 'calendar').length
    patch.release()
    await waitFor(() => expect(server.callsTo('GET', 'calendar').length).toBeGreaterThan(asked))
  })

  it('offers nothing to somebody who may not change listings, as the server would refuse them', async () => {
    withManualPrice(['calendar.view', 'calendar.update'])

    const all = dates()
    const cell = await screen.findByTitle(new RegExp(`^${all[7]} · .*set by hand$`))
    expect(within(cell).getByText('150')).toHaveClass('calendar__price--set')
    expect(screen.queryByRole('button', { name: /change or remove/ })).not.toBeInTheDocument()
  })
})
