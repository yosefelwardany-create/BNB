import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useLocation } from 'react-router-dom'
import type { CurrenciesResponse } from '@/api/currencies'
import { CalendarPage } from '@/pages/CalendarPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi, type StubbedCall } from '@/test/server'
import { addCalendarDays } from '@/lib/format'

/**
 * The calendar's reach and its month view.
 *
 * Twelve months back and twelve ahead and no further, in both views, each
 * asking the server for one window at a time; past nights read-only, with
 * who stayed and the price kept for them; and the month view: one listing
 * at a time, month by month, its stays as bars, its free nights opening the
 * manual price editor, and its rules down the side.
 *
 * Today is pinned to 12 December 2026 in an organization on UTC, so the
 * reach runs from 12 December 2025 to 12 December 2027.
 */
const TODAY = '2026-12-12'

const LISTINGS = [
  {
    listing_id: 'lst_1',
    listing_name: 'Harbour Loft',
    listing_status: 'published',
    property_id: 'prp_1',
    property_name: 'Harbour Loft',
    currency: 'CAD',
    timezone: 'America/Toronto',
    photo_url: '/storage/properties/loft.jpg',
  },
  {
    listing_id: 'lst_2',
    listing_name: 'Attic Room',
    listing_status: 'draft',
    property_id: 'prp_2',
    property_name: 'Old Mill',
    currency: 'CAD',
    timezone: 'America/Toronto',
    photo_url: null,
  },
]

function stay(overrides: { id: string; check_in_date: string; check_out_date: string; [key: string]: unknown }) {
  return {
    property_id: 'prp_1',
    listing_id: 'lst_1',
    unit_id: null,
    status: 'confirmed',
    status_colour: 'emerald',
    guests: 2,
    source: 'direct',
    balance_due: 0,
    currency: 'CAD',
    ...overrides,
  }
}

const STAYS = [
  stay({
    id: 'res_1',
    confirmation_code: 'HB-000101',
    guest_name: 'Marta Quill',
    check_in_date: '2026-12-15',
    check_out_date: '2026-12-22',
    nights: 7,
  }),
  stay({
    id: 'res_0',
    confirmation_code: 'HB-000100',
    guest_name: 'Lena Hart',
    status: 'checked_out',
    check_in_date: '2026-12-02',
    check_out_date: '2026-12-05',
    nights: 3,
  }),
]

/** One night of a listing, the way the server sends it. */
function night(date: string, listingId: string) {
  const held = STAYS.find((one) => one.listing_id === listingId && date >= one.check_in_date && date < one.check_out_date)
  const own = listingId === 'lst_1'

  const base: Record<string, unknown> = {
    date,
    available: held === undefined,
    total_units: 1,
    sold_units: held === undefined ? 0 : 1,
    blocked_units: 0,
    remaining_units: held === undefined ? 1 : 0,
    occupancy_rate: held === undefined ? 0 : 100,
    manually_blocked: false,
    minimum_nights: 28,
    maximum_nights: 365,
    closed_to_arrival: false,
    closed_to_departure: false,
    rate_override: null,
    rate: 5600,
    note: null,
    reservation_ids: held === undefined ? [] : [held.id],
    block_ids: [],
  }

  if (own && date === '2026-12-24') {
    Object.assign(base, { available: false, manually_blocked: true, remaining_units: 0 })
  }
  if (own && date === '2026-12-28') {
    Object.assign(base, { rate_override: 7000, rate: 7000 })
  }

  // Before today: the price the night was sold at or set to, where kept.
  if (date < TODAY) {
    if (held !== undefined) Object.assign(base, { past: true, rate: 3900, rate_source: 'booked' })
    else if (own && date === '2026-12-05') Object.assign(base, { past: true, rate_override: 4200, rate: 4200, rate_source: 'manual' })
    else Object.assign(base, { past: true, rate: null, rate_source: null })
  }

  return base
}

function calendar(call: StubbedCall) {
  const from = call.query.get('from')!
  const to = call.query.get('to')!
  const wanted = call.query.get('listing_ids[0]')
  const listings = LISTINGS.filter((listing) => wanted === null || listing.listing_id === wanted)
  const dates: string[] = []

  for (let date = from; date < to; date = addCalendarDays(date, 1)) dates.push(date)

  return {
    body: {
      from,
      to,
      listings: listings.map((listing) => ({
        listing_id: listing.listing_id,
        listing_name: listing.listing_name,
        listing_status: listing.listing_status,
        property_id: listing.property_id,
        property_name: listing.property_name,
        timezone: listing.timezone,
        currency: listing.currency,
        inventory_scope: 'property',
        floor: null,
        automatic_pricing: false,
        days: dates.map((date) => night(date, listing.listing_id)),
        summary: { nights: dates.length, sold: 0, blocked: 0, occupancy_rate: 0 },
      })),
      reservations: STAYS.filter(
        (one) => listings.some((listing) => listing.listing_id === one.listing_id) && one.check_in_date < to && one.check_out_date > from,
      ),
      blocks: [],
      bounds: { earliest: '2025-12-12', latest: '2027-12-12', today: TODAY },
    },
  }
}

function summary(listingId: string, propertyId: string) {
  return {
    body: {
      data: {
        listing_id: listingId,
        property_id: propertyId,
        currency: 'CAD',
        availability: { minimum_nights: 28, maximum_nights: 365, advance_notice_hours: 0, booking_window_days: null },
        discounts: [],
        cancellation: null,
        channel: {
          name: 'Airbnb',
          synced_at: null,
          minimum_nights: 28,
          maximum_nights: 365,
          advance_notice_hours: 0,
          booking_window_days: 365,
          cancellation_policy: 'Firm',
          long_term_cancellation_policy: 'Strict long term',
          discounts: [],
        },
      },
    },
  }
}

function currencies(): CurrenciesResponse {
  return {
    data: [
      { id: 'cur_cad', code: 'CAD', name: 'Canadian dollar', symbol: 'CA$', is_base: true, listings: 2, properties: 2 },
      { id: 'cur_usd', code: 'USD', name: 'US dollar', symbol: 'US$', is_base: false, listings: 0, properties: 0 },
    ],
    meta: {
      base_currency: 'CAD',
      settings: {
        rate_source: 'bank_of_canada',
        rate_source_label: 'Bank of Canada',
        is_live: true,
        last_attempted_at: null,
        last_fetched_at: null,
        last_error: null,
        last_error_at: null,
      },
      rate_sources: [],
      rates: [
        {
          from: 'CAD',
          to: 'USD',
          known: true,
          rate: '0.7012',
          rate_date: '2026-12-08',
          source: 'bank_of_canada',
          source_label: 'Bank of Canada',
          manual: false,
          override_id: null,
        },
      ],
      overrides: [],
      catalogue: [],
    },
  }
}

/** Where the page is, for asserting what the address keeps. */
function Where() {
  const location = useLocation()

  return <output data-testid="where">{`${location.pathname}${location.search}`}</output>
}

function renderCalendar({ route = '/calendar?view=months', permissions = ['*'] }: { route?: string; permissions?: string[] } = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions, organization: { ...session().organization!, timezone: 'UTC' } }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET properties': { body: { data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 } } },
    'GET currencies': { body: currencies() },
    'GET calendar': calendar,
    'GET calendar/listings': { body: { data: LISTINGS, meta: { bounds: { earliest: '2025-12-12', latest: '2027-12-12', today: TODAY } } } },
    'GET calendar/listings/lst_1/summary': summary('lst_1', 'prp_1'),
    'GET calendar/listings/lst_2/summary': summary('lst_2', 'prp_2'),
    'PATCH calendar/listings/lst_1/days': { body: { message: '1 date(s) updated.', updated: 1 } },
  })

  renderWithProviders(
    <>
      <CalendarPage />
      <Where />
    </>,
    { route },
  )

  return server
}

/** The month view's requests: one listing, one window each. */
function monthCalls(server: ReturnType<typeof stubApi>) {
  return server.callsTo('GET', 'calendar').map((call) => ({
    from: call.query.get('from'),
    to: call.query.get('to'),
    listing: call.query.get('listing_ids[0]'),
  }))
}

function nightsBetween(from: string | null, to: string | null): number {
  return Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86_400_000)
}

function cell(date: string): HTMLElement {
  const found = document.querySelector<HTMLElement>(`[data-day="${date}"]`)
  if (found === null) throw new Error(`No night ${date} on screen`)

  return found
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2026-12-12T12:00:00Z'))
})

afterEach(() => {
  vi.useRealTimers()
})

describe('choosing the view', () => {
  it('switches between Timeline and Months, keeping the choice in the address and in this browser', async () => {
    renderCalendar({ route: '/calendar' })

    // The timeline is the default, so nothing changes until somebody picks.
    expect(await screen.findByLabelText('From')).toBeInTheDocument()
    expect(screen.getByRole('radio', { name: 'Timeline' })).toHaveAttribute('aria-checked', 'true')

    await userEvent.click(screen.getByRole('radio', { name: 'Months' }))

    expect(await screen.findByRole('heading', { name: 'December 2026' })).toBeInTheDocument()
    expect(screen.getByTestId('where')).toHaveTextContent('/calendar?view=months')
    expect(localStorage.getItem('habitat.calendar.view')).toBe('months')

    await userEvent.click(screen.getByRole('radio', { name: 'Timeline' }))

    expect(await screen.findByLabelText('From')).toBeInTheDocument()
    expect(screen.getByTestId('where')).toHaveTextContent('/calendar?view=timeline')
    expect(localStorage.getItem('habitat.calendar.view')).toBe('timeline')
  })

  it('opens the view last chosen in this browser', async () => {
    localStorage.setItem('habitat.calendar.view', 'months')
    renderCalendar({ route: '/calendar' })

    expect(await screen.findByRole('heading', { name: 'December 2026' })).toBeInTheDocument()
  })

  it('lets the address win over what this browser remembers', async () => {
    localStorage.setItem('habitat.calendar.view', 'months')
    renderCalendar({ route: '/calendar?view=timeline' })

    expect(await screen.findByLabelText('From')).toBeInTheDocument()
    expect(screen.queryByRole('heading', { name: 'December 2026' })).not.toBeInTheDocument()
  })
})

describe('the month view', () => {
  it('opens at this month and asks for one month of one listing at a time', async () => {
    const server = renderCalendar()

    expect(await screen.findByRole('heading', { name: 'December 2026' })).toBeInTheDocument()
    expect(screen.getByLabelText('Month')).toHaveValue('2026-12-01')

    await waitFor(() =>
      expect(monthCalls(server)).toEqual(
        expect.arrayContaining([
          { from: '2026-11-01', to: '2026-12-01', listing: 'lst_1' },
          { from: '2026-12-01', to: '2027-01-01', listing: 'lst_1' },
          { from: '2027-01-01', to: '2027-02-01', listing: 'lst_1' },
        ]),
      ),
    )
    // Only the months near the screen; never a year in one request.
    expect(monthCalls(server).some((call) => call.from === '2027-02-01')).toBe(false)
    for (const call of monthCalls(server)) expect(nightsBetween(call.from, call.to)).toBeLessThanOrEqual(31)
  })

  it('prices each night in whole units, in the currency chosen, and strikes through a closed night', async () => {
    renderCalendar()

    await waitFor(() => expect(within(cell('2026-12-14')).getByText('CA$56')).toBeInTheDocument())
    expect(cell('2026-12-12')).toHaveClass('cal-night--today')
    expect(cell('2026-12-24')).toHaveClass('cal-night--blocked')
    expect(within(cell('2026-12-24')).queryByRole('button')).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('radio', { name: 'USD' }))

    // 56.00 CAD × 0.7012 = 39.27 USD, drawn whole and with no "~".
    expect(within(cell('2026-12-14')).getByText('US$39')).toBeInTheDocument()
    expect(cell('2026-12-14')).not.toHaveTextContent(/[~≈]/)
  })

  it('shows past nights greyed and read-only, with who stayed and the price kept for them', async () => {
    renderCalendar()

    await waitFor(() => expect(within(cell('2026-12-05')).getByText('CA$42')).toBeInTheDocument())
    expect(screen.getByTestId('calendar-past-note')).toHaveTextContent('Nights before today are read-only')

    // A manual price kept from the night itself: shown, not offered for change.
    const manual = cell('2026-12-05')
    expect(manual).toHaveClass('cal-night--past')
    expect(within(manual).queryByRole('button')).not.toBeInTheDocument()
    expect(manual).toHaveTextContent(/manual price .*42.*past night, read-only/)

    // A night somebody stayed: the guest's bar, and what it was sold at.
    const booked = cell('2026-12-03')
    expect(within(booked).getByText('CA$39')).toBeInTheDocument()
    expect(booked).toHaveTextContent(/booked: Lena Hart.*sold at .*39/)
    const bar = screen.getByRole('button', { name: /^Lena Hart, .*: open the reservation$/ })
    expect(bar).toHaveClass('cal-stay--past')

    // A night with nothing kept says so rather than showing today's price.
    expect(cell('2026-12-10')).toHaveTextContent('no price kept for this night')
    expect(within(cell('2026-12-10')).queryByText('CA$56')).not.toBeInTheDocument()
  })

  it('draws a stay as a bar across week rows, the name on its first only, and opens the booking', async () => {
    renderCalendar()

    // 15 to 22 December: Tuesday to Saturday, then Sunday and Monday.
    const bars = await screen.findAllByRole('button', { name: /^Marta Quill, .*: open the reservation$/ })
    expect(bars).toHaveLength(2)
    expect(bars[0]).toHaveTextContent('MQ')
    expect(bars[0]).toHaveTextContent('Marta Quill')
    expect(bars[1]!.textContent).toBe('')
    expect(cell('2026-12-15')).toContainElement(bars[0]!)
    expect(cell('2026-12-20')).toContainElement(bars[1]!)

    await userEvent.click(bars[1]!)

    const card = await screen.findByRole('dialog', { name: 'Marta Quill' })
    expect(card).toHaveTextContent('7 nights')
    expect(within(card).getByRole('link', { name: /Open the reservation/ })).toHaveAttribute(
      'href',
      '/reservations?search=HB-000101',
    )

    await userEvent.keyboard('{Escape}')
    expect(screen.queryByRole('dialog', { name: 'Marta Quill' })).not.toBeInTheDocument()
  })

  it('opens the price editor from a free night and sends the calendar’s own change', async () => {
    const server = renderCalendar()

    const free = await waitFor(() =>
      within(cell('2026-12-14')).getByRole('button', { name: /^Set a price for .*, Harbour Loft, now / }),
    )
    await userEvent.click(free)

    const editor = await screen.findByRole('dialog', { name: 'Manual price' })
    expect(editor).toHaveTextContent('No manual price on this night yet')
    // Nothing to remove on a night with no manual price.
    expect(within(editor).queryByRole('button', { name: 'Remove manual price' })).not.toBeInTheDocument()

    const input = within(editor).getByLabelText('Price for the night')
    await userEvent.clear(input)
    await userEvent.type(input, '70')
    await userEvent.click(within(editor).getByRole('button', { name: 'Save price' }))

    await waitFor(() => expect(server.callsTo('PATCH', 'calendar/listings/lst_1/days')).toHaveLength(1))
    expect(server.callsTo('PATCH', 'calendar/listings/lst_1/days')[0]?.body).toEqual({
      from: '2026-12-14',
      to: '2026-12-14',
      rate_override: 7000,
    })
  })

  it('pins a free night at the price it has now when saved unchanged', async () => {
    const server = renderCalendar()

    const free = await waitFor(() => within(cell('2026-12-14')).getByRole('button', { name: /^Set a price for / }))
    await userEvent.click(free)
    const editor = await screen.findByRole('dialog', { name: 'Manual price' })
    await userEvent.click(within(editor).getByRole('button', { name: 'Save price' }))

    await waitFor(() => expect(server.callsTo('PATCH', 'calendar/listings/lst_1/days')).toHaveLength(1))
    expect(server.callsTo('PATCH', 'calendar/listings/lst_1/days')[0]?.body).toEqual({
      from: '2026-12-14',
      to: '2026-12-14',
      rate_override: 5600,
    })
  })

  it('offers a manual price for change or removal', async () => {
    renderCalendar()

    const manual = await waitFor(() =>
      within(cell('2026-12-28')).getByRole('button', { name: /^Manual price .* on .*, Harbour Loft: change or remove$/ }),
    )
    await userEvent.click(manual)

    const editor = await screen.findByRole('dialog', { name: 'Manual price' })
    expect(within(editor).getByRole('button', { name: 'Remove manual price' })).toBeInTheDocument()
  })

  it('goes 12 months either way and no further, and says where the ends are', async () => {
    const server = renderCalendar()
    await screen.findByRole('heading', { name: 'December 2026' })

    const month: HTMLSelectElement = screen.getByLabelText('Month')
    expect(month.options).toHaveLength(25)
    expect(month.options[0]).toHaveTextContent('December 2025')
    expect(month.options[24]).toHaveTextContent('December 2027')

    // The far end.
    await userEvent.selectOptions(month, '2027-12-01')
    const next = screen.getByRole('button', { name: 'Next month' })
    expect(next).toHaveAttribute('aria-disabled', 'true')
    expect(next).toHaveAccessibleDescription(/The calendar goes 12 months ahead, to /)
    await waitFor(() => expect(monthCalls(server)).toContainEqual({ from: '2027-12-01', to: '2027-12-13', listing: 'lst_1' }))
    expect(cell('2027-12-13')).toHaveClass('cal-night--beyond')
    expect(cell('2027-12-13')).toHaveTextContent('beyond the calendar’s 12-month reach')

    await userEvent.click(next)
    expect(month).toHaveValue('2027-12-01')

    // Back to today, from wherever the stream is.
    await userEvent.click(screen.getByRole('button', { name: /Back to today/ }))
    expect(month).toHaveValue('2026-12-01')
    expect(screen.queryByRole('button', { name: /Back to today/ })).not.toBeInTheDocument()

    // The near end.
    await userEvent.selectOptions(month, '2025-12-01')
    const previous = screen.getByRole('button', { name: 'Previous month' })
    expect(previous).toHaveAttribute('aria-disabled', 'true')
    expect(previous).toHaveAccessibleDescription(/The calendar goes back 12 months, to /)
    await waitFor(() => expect(monthCalls(server)).toContainEqual({ from: '2025-12-12', to: '2026-01-01', listing: 'lst_1' }))
    expect(cell('2025-12-11')).toHaveClass('cal-night--beyond')

    await userEvent.click(previous)
    expect(month).toHaveValue('2025-12-01')

    await userEvent.click(screen.getByRole('button', { name: 'Next month' }))
    expect(month).toHaveValue('2026-01-01')

    for (const call of monthCalls(server)) {
      expect(call.from! >= '2025-12-12').toBe(true)
      expect(call.to! <= '2027-12-13').toBe(true)
      expect(nightsBetween(call.from, call.to)).toBeLessThanOrEqual(31)
    }
  })

  it('takes a date beyond the reach to the nearest end, and says so', async () => {
    renderCalendar()
    await screen.findByRole('heading', { name: 'December 2026' })

    fireEvent.change(screen.getByLabelText('Go to date'), { target: { value: '2028-03-01' } })
    expect(screen.getByLabelText('Month')).toHaveValue('2027-12-01')
    expect(screen.getByRole('button', { name: 'Next month' })).toHaveAccessibleDescription(/The calendar goes 12 months ahead, to /)

    fireEvent.change(screen.getByLabelText('Go to date'), { target: { value: '2026-03-04' } })
    expect(screen.getByLabelText('Month')).toHaveValue('2026-03-01')
  })

  it('shows one listing at a time from a rail of thumbnails, by pointer or keyboard', async () => {
    const server = renderCalendar()

    const rail = await screen.findByRole('listbox', { name: 'Listings' })
    const options = within(rail).getAllByRole('option')
    expect(options).toHaveLength(2)
    expect(options[0]).toHaveAttribute('aria-selected', 'true')
    expect(options[0]!.querySelector('img')).toHaveAttribute('src', '/storage/properties/loft.jpg')
    // No photo: the property's initials instead.
    expect(options[1]!.querySelector('img')).toBeNull()
    expect(options[1]).toHaveTextContent('OM')
    expect(options[1]).toHaveAccessibleName('Old Mill — Attic Room')

    options[0]!.focus()
    await userEvent.keyboard('{ArrowDown}')
    expect(options[1]).toHaveFocus()
    await userEvent.keyboard('{Enter}')

    expect(options[1]).toHaveAttribute('aria-selected', 'true')
    expect(screen.getByTestId('where')).toHaveTextContent('listing=lst_2')
    await waitFor(() => expect(monthCalls(server)).toContainEqual({ from: '2026-12-01', to: '2027-01-01', listing: 'lst_2' }))
    await waitFor(() => expect(server.callsTo('GET', 'calendar/listings/lst_2/summary')).toHaveLength(1))
  })

  it('opens the listing the address names', async () => {
    const server = renderCalendar({ route: '/calendar?view=months&listing=lst_2' })

    const rail = await screen.findByRole('listbox', { name: 'Listings' })
    expect(within(rail).getAllByRole('option')[1]).toHaveAttribute('aria-selected', 'true')
    await waitFor(() => expect(monthCalls(server)).toContainEqual({ from: '2026-12-01', to: '2027-01-01', listing: 'lst_2' }))
  })

  it('sums up the listing’s pricing, discounts, stay rules and cancellations, each linked to where it is changed', async () => {
    renderCalendar()

    const sidebar = await screen.findByRole('complementary', { name: 'About this listing' })

    // The nights still for sale in the months on screen: 56 a night, 70 with a manual price.
    const pricing = await within(sidebar).findByRole('link', { name: /^Pricing CA\$56 – CA\$70 per night/ })
    expect(pricing).toHaveAttribute('href', '/pricing?property=prp_1')
    expect(pricing).toHaveAccessibleName(/Change pricing on the Pricing page$/)

    expect(await within(sidebar).findByRole('link', { name: /^Discounts None set/ })).toHaveAttribute('href', '/pricing?property=prp_1')

    const availability = within(sidebar).getByRole('link', { name: /^Availability/ })
    expect(availability).toHaveAttribute('href', '/properties')
    expect(availability).toHaveTextContent('28 – 365 night stays')
    expect(availability).toHaveTextContent('Same-day advance notice')
    expect(availability).toHaveTextContent('Airbnb: bookable up to 365 days ahead')

    const cancellations = within(sidebar).getByRole('link', { name: /^Cancellations/ })
    expect(cancellations).toHaveTextContent('Airbnb: Firm for short stays')
    expect(cancellations).toHaveTextContent('Airbnb: Strict long term for long stays')
  })

  it('offers no links, and no price changes, to somebody who may only look at the calendar', async () => {
    renderCalendar({ permissions: ['calendar.view'] })

    const sidebar = await screen.findByRole('complementary', { name: 'About this listing' })
    await within(sidebar).findByText('28 – 365 night stays')
    expect(within(sidebar).queryAllByRole('link')).toHaveLength(0)

    await waitFor(() => expect(within(cell('2026-12-14')).getByText('CA$56')).toBeInTheDocument())
    expect(within(cell('2026-12-14')).queryByRole('button')).not.toBeInTheDocument()
  })
})

describe('the timeline’s reach', () => {
  it('keeps the first night shown within 12 months either way, and says where the ends are', async () => {
    const server = renderCalendar({ route: '/calendar' })

    const from = await screen.findByLabelText('From')
    expect(from).toHaveAttribute('min', '2025-12-12')
    // The last 30-night window ends on 12 December 2027.
    expect(from).toHaveAttribute('max', '2027-11-13')

    fireEvent.change(from, { target: { value: '2024-06-01' } })
    expect(from).toHaveValue('2025-12-12')
    const earlier = screen.getByRole('button', { name: 'Earlier nights' })
    expect(earlier).toHaveAttribute('aria-disabled', 'true')
    expect(earlier).toHaveAccessibleDescription(/The calendar goes back 12 months, to /)
    await waitFor(() =>
      expect(server.callsTo('GET', 'calendar').some((call) => call.query.get('from') === '2025-12-12')).toBe(true),
    )

    await userEvent.click(earlier)
    expect(from).toHaveValue('2025-12-12')

    await userEvent.click(screen.getByRole('button', { name: 'Later nights' }))
    expect(from).toHaveValue('2026-01-11')

    fireEvent.change(from, { target: { value: '2030-01-01' } })
    expect(from).toHaveValue('2027-11-13')
    const later = screen.getByRole('button', { name: 'Later nights' })
    expect(later).toHaveAttribute('aria-disabled', 'true')
    expect(later).toHaveAccessibleDescription(/The calendar goes 12 months ahead, to /)

    await waitFor(() =>
      expect(server.callsTo('GET', 'calendar').some((call) => call.query.get('to') === '2027-12-13')).toBe(true),
    )
    for (const call of server.callsTo('GET', 'calendar')) {
      expect(call.query.get('from')! >= '2025-12-12').toBe(true)
      expect(call.query.get('to')! <= '2027-12-13').toBe(true)
    }
  })

  it('shows past nights greyed and read-only, with the price kept for them', async () => {
    renderCalendar({ route: '/calendar' })

    const from = await screen.findByLabelText('From')
    fireEvent.change(from, { target: { value: '2026-12-01' } })

    const manual = (await screen.findAllByTitle(/^2026-12-05 · /))[0]!
    expect(manual).toHaveClass('calendar__day--past')
    expect(manual.title).toContain('Price 42.00 CAD, set by hand')
    expect(manual.title).toContain('Past night: read-only')
    // A manual price before today is not offered for change.
    expect(within(manual).queryByRole('button')).not.toBeInTheDocument()

    const booked = screen.getAllByTitle(/^2026-12-03 · /)[0]!
    expect(booked.title).toContain('Guest: Lena Hart')
    expect(booked.title).toContain('Sold at 39.00 CAD')

    expect(screen.getAllByTitle(/^2026-12-10 · /)[0]!.title).toContain('No price kept for this night')
    expect(screen.getByTestId('calendar-past-note')).toBeInTheDocument()

    // After today, a manual price still opens its editor.
    const future = screen.getAllByTitle(/^2026-12-28 · /)[0]!
    expect(future).not.toHaveClass('calendar__day--past')
    expect(within(future).getByRole('button', { name: /^Manual price .* change or remove$/ })).toBeInTheDocument()
  })
})

describe('the month view’s display options', () => {
  it('offers only what the month view draws: the minimum stay and the currencies', async () => {
    renderCalendar()

    await waitFor(() => expect(within(cell('2026-12-14')).getByText('CA$56')).toBeInTheDocument())
    expect(within(cell('2026-12-14')).queryByTestId('calendar-min-stay')).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Display options' }))
    const panel = screen.getByRole('dialog', { name: 'Calendar display options' })
    expect(within(panel).queryByLabelText('Nightly price')).not.toBeInTheDocument()
    expect(within(panel).queryByLabelText('Compact')).not.toBeInTheDocument()

    await userEvent.click(within(panel).getByLabelText('Minimum stay'))
    expect(within(cell('2026-12-14')).getByTestId('calendar-min-stay')).toHaveTextContent('28+')

    await userEvent.click(within(panel).getByRole('checkbox', { name: /USD/ }))
    expect(screen.queryByRole('radio', { name: 'USD' })).not.toBeInTheDocument()
  })
})
