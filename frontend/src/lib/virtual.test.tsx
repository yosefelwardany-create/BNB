import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { ThreadList } from '@/components/inbox/ThreadList'
import { CalendarPage } from '@/pages/CalendarPage'
import { InboxPage } from '@/pages/InboxPage'
import { ReservationsPage } from '@/pages/ReservationsPage'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import { addCalendarDays, toDateInput } from '@/lib/format'

/**
 * Long lists draw only the rows in view.
 *
 * jsdom lays nothing out, so every size here is given: the inbox list is 460px
 * tall, a window 768px, a thread row 112px, a table row 60px and a row of
 * booking cards 420px. With those, a list of hundreds must draw a screenful
 * (plus a margin), draw others as they are scrolled to, and still find any row
 * by search.
 */

const THREAD_ROW = 112
const TABLE_ROW = 60
const CARD_ROW = 420

beforeEach(() => {
  vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockImplementation(function (this: HTMLElement) {
    return this.classList.contains('inbox__list') ? 320 : 0
  })
  vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockImplementation(function (this: HTMLElement) {
    if (this.classList.contains('inbox__list')) return 460
    if (this.classList.contains('inbox__row')) return THREAD_ROW
    if (this.tagName === 'TR') return TABLE_ROW
    if (this.classList.contains('res-grid__row')) return CARD_ROW

    return 0
  })
})

afterEach(() => {
  vi.restoreAllMocks()
  scrollWindowTo(0)
})

function scrollWindowTo(y: number) {
  Object.defineProperty(window, 'scrollY', { value: y, configurable: true, writable: true })
  fireEvent.scroll(window)
}

function threads(count: number) {
  return Array.from({ length: count }, (_, index) =>
    conversation({ id: `con_${index}`, title: `Guest ${index}`, unread_count: 0, last_message_preview: `Hello from ${index}` }),
  )
}

describe('the inbox thread list', () => {
  it('draws the threads in view and the rest as they are scrolled to', () => {
    const list = threads(300)

    render(
      <ThreadList
        conversations={list}
        activeId="con_0"
        onSelect={() => {}}
        isLoading={false}
        error={null}
        term=""
        total={300}
        hasNextPage={false}
        isFetchingNextPage={false}
        fetchNextPage={() => Promise.resolve()}
      />,
    )

    const drawn = screen.getAllByRole('button')
    expect(screen.getByText('Guest 0')).toBeInTheDocument()
    // 460px of 112px rows is five at most, plus six either side.
    expect(drawn.length).toBeGreaterThanOrEqual(5)
    expect(drawn.length).toBeLessThanOrEqual(17)
    expect(screen.queryByText('Guest 250')).not.toBeInTheDocument()

    const scroller = document.querySelector<HTMLElement>('.inbox__list')!
    Object.defineProperty(scroller, 'scrollTop', { value: 250 * THREAD_ROW, configurable: true })
    fireEvent.scroll(scroller)

    expect(screen.getByText('Guest 250')).toBeInTheDocument()
    expect(screen.queryByText('Guest 0')).not.toBeInTheDocument()
    expect(screen.getAllByRole('button').length).toBeLessThanOrEqual(17)
  })

  it('finds a thread far down the list by search, and opens it', async () => {
    const list = threads(200)
    const api = stubApi({
      'GET auth/me': { body: session({ permissions: ['*'] }) },
      'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
      'GET conversations/summary': { body: { data: { all: 200 } } },
      'GET properties': { body: page([]) },
      'GET conversations': (call) => {
        const term = call.query.get('search')
        const found = term === null ? list : list.filter((item) => item.title === term)

        return { body: page(found, { total: found.length }) }
      },
      'GET conversations/con_187': {
        body: { data: { ...list[187], messages: [message({ body: 'Is there parking?' })] } },
      },
      'GET conversations/con_0': { body: { data: { ...list[0], messages: [] } } },
      'GET conversations/con_187/scheduled': { body: { data: [] } },
      'GET conversations/con_0/scheduled': { body: { data: [] } },
    })
    const user = userEvent.setup()

    renderWithProviders(<InboxPage />, { route: '/inbox' })

    expect(await screen.findByRole('button', { name: /Guest 0/ })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Guest 187/ })).not.toBeInTheDocument()

    await user.type(screen.getByRole('searchbox', { name: 'Search conversations' }), 'Guest 187')
    await user.click(await screen.findByRole('button', { name: /Guest 187/ }))

    expect(await screen.findByText('Is there parking?')).toBeInTheDocument()
    expect(api.callsTo('GET', 'conversations').at(-1)?.query.get('search')).toBe('Guest 187')
  })
})

function booking(index: number) {
  return {
    id: `res_${index}`,
    confirmation_code: `HB${String(index).padStart(6, '0')}`,
    source: 'direct',
    status: 'confirmed',
    guest: { display_name: `Guest ${index}` },
    status_label: 'Confirmed',
    status_colour: 'green',
    stay: { check_in_date: '2027-01-12', check_out_date: '2027-01-13', nights: 1 },
    guests: { total: 2 },
    financials: { grand_total: { amount: 12000, currency: 'USD', formatted: '120.00' }, balance_due: null },
  }
}

describe('the reservations table', () => {
  function renderReservations(count: number) {
    const rows = Array.from({ length: count }, (_, index) => booking(index))

    const api = stubApi({
      'GET auth/me': { body: session({ permissions: ['*'] }) },
      'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
      'GET listings': { body: page([]) },
      'GET reservations': (call) => {
        const term = call.query.get('search')
        const found = term === null ? rows : rows.filter((row) => row.guest.display_name === term)

        return { body: page(found, { total: found.length }) }
      },
    })

    renderWithProviders(<ReservationsPage />)

    return api
  }

  // Cards are the page's first view; the table is one choice away.
  async function showTable() {
    await userEvent.click(await screen.findByRole('radio', { name: 'Table' }))
  }

  it('draws a screenful of rows and keeps the height of the others', async () => {
    renderReservations(200)
    await showTable()

    expect(await screen.findByText('Guest 0')).toBeInTheDocument()

    const body = document.querySelector('tbody')!
    const drawn = within(body).getAllByRole('row')
    // A 768px window of 60px rows is thirteen, plus eight either side at most.
    expect(drawn.length).toBeLessThanOrEqual(13 + 8 + 1)
    expect(screen.queryByText('Guest 199')).not.toBeInTheDocument()

    // The rows below are stood in for by one spacer as tall as all of them.
    const spacer = body.querySelector<HTMLElement>('.virtual-spacer td')!
    expect(parseInt(spacer.style.height, 10)).toBeGreaterThan(170 * TABLE_ROW)

    // Rows not drawn yet count at an estimate until they are, so scroll past
    // the end rather than to an exact row.
    scrollWindowTo(200 * 100)

    expect(await screen.findByText('Guest 199')).toBeInTheDocument()
    expect(screen.queryByText('Guest 0')).not.toBeInTheDocument()
  })

  it('finds a booking far down the list by search', async () => {
    const api = renderReservations(200)
    const user = userEvent.setup()
    await showTable()

    await screen.findByText('Guest 0')
    await user.type(screen.getByLabelText('Search'), 'Guest 177')

    expect(await screen.findByText('Guest 177')).toBeInTheDocument()
    await waitFor(() => expect(screen.queryByText('Guest 0')).not.toBeInTheDocument())
    expect(api.callsTo('GET', 'reservations').at(-1)?.query.get('search')).toBe('Guest 177')
  })

  it('draws booking cards a row at a time in the same way', async () => {
    renderReservations(200)

    expect(await screen.findByRole('heading', { name: 'Guest 0' })).toBeInTheDocument()
    expect(screen.queryByRole('table')).not.toBeInTheDocument()

    // jsdom has no width, so a row is one card. A 768px window of 420px rows
    // is two, plus eight either side at most.
    expect(document.querySelectorAll('.res-grid__row').length).toBeLessThanOrEqual(2 + 8 + 1)
    expect(screen.queryByText('Guest 199')).not.toBeInTheDocument()

    const spacer = document.querySelector<HTMLElement>('.res-grid > .virtual-spacer')!
    expect(parseInt(spacer.style.height, 10)).toBeGreaterThan(170 * CARD_ROW)

    scrollWindowTo(200 * 500)

    expect(await screen.findByRole('heading', { name: 'Guest 199' })).toBeInTheDocument()
    expect(screen.queryByText('Guest 0')).not.toBeInTheDocument()
  })
})

describe('the calendar grid', () => {
  function renderCalendar(count: number) {
    const today = toDateInput(new Date())
    const nights = Array.from({ length: 9 }, (_, index) => addCalendarDays(today, index))

    stubApi({
      'GET auth/me': { body: session({ permissions: ['*'] }) },
      'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
      'GET properties': { body: page([]) },
      'GET currencies': { body: { data: [], meta: { rates: [] } } },
      'GET calendar': {
        body: {
          from: nights[0],
          to: nights[8],
          listings: Array.from({ length: count }, (_, index) => ({
            listing_id: `lst_${index}`,
            listing_name: `Listing ${index}`,
            listing_status: 'published',
            property_id: `prp_${index}`,
            property_name: `Property ${index}`,
            timezone: 'UTC',
            currency: 'EUR',
            inventory_scope: 'property',
            days: nights.map((date) => ({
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
            })),
            summary: { nights: 9, sold: 0, blocked: 0, occupancy_rate: 0 },
          })),
          reservations: [],
          blocks: [],
        },
      },
    })

    renderWithProviders(<CalendarPage />)

    return nights
  }

  it('draws the listings in view, with the listing column and dates still in place', async () => {
    renderCalendar(120)

    expect(await screen.findByText('Property 0')).toBeInTheDocument()
    expect(screen.queryByText('Property 119')).not.toBeInTheDocument()
    expect(within(document.querySelector('tbody')!).getAllByRole('row').length).toBeLessThanOrEqual(13 + 6 + 1)
    expect(screen.getByRole('columnheader', { name: 'Listing' })).toBeInTheDocument()

    scrollWindowTo(120 * 100)

    expect(await screen.findByText('Property 119')).toBeInTheDocument()
    expect(screen.queryByText('Property 0')).not.toBeInTheDocument()
  })

  it('lights up the column under the pointer without redrawing the grid', async () => {
    const nights = renderCalendar(3)
    const date = nights[4]!

    await screen.findByText('Property 0')
    const cell = document.querySelector<HTMLElement>(`tbody td[data-date="${date}"]`)!
    const before = cell.className

    fireEvent.mouseOver(cell)

    const rule = document.querySelector('.calendar style')?.textContent ?? ''
    expect(rule).toContain(`[data-date="${date}"]`)
    // The cell itself was not touched: the rule does the work.
    expect(cell.className).toBe(before)

    fireEvent.mouseLeave(document.querySelector('.calendar')!)
    expect(document.querySelector('.calendar style')?.textContent).toBe('')
  })
})
