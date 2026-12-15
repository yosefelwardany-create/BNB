import { describe, expect, it } from 'vitest'
import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { CurrenciesResponse } from '@/api/currencies'
import { CalendarPage } from '@/pages/CalendarPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import { addCalendarDays, toDateInput } from '@/lib/format'

/**
 * The calendar's rows and what the gear beside the dates changes on them.
 *
 * Every row carries a photo to know it by, or the property's initials when
 * there is none or it fails to load: never an empty box. The gear chooses
 * which details the rows and nights show, how dense the rows are, whether
 * weekends stand out and which currencies the price switch offers; the
 * choice is kept per person in this browser.
 */
function dates(): string[] {
  const from = toDateInput(new Date())

  return Array.from({ length: 5 }, (_, index) => addCalendarDays(from, index))
}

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
    minimum_nights: 3,
    maximum_nights: null,
    closed_to_arrival: false,
    closed_to_departure: false,
    rate_override: null,
    rate: 12500,
    note: null,
    reservation_ids: [],
    block_ids: [],
    ...overrides,
  }
}

function currencies(): CurrenciesResponse {
  return {
    data: [
      { id: 'cur_cad', code: 'CAD', name: 'Canadian dollar', symbol: 'CA$', is_base: true, listings: 1, properties: 1 },
      { id: 'cur_usd', code: 'USD', name: 'US dollar', symbol: 'US$', is_base: false, listings: 0, properties: 0 },
      { id: 'cur_eur', code: 'EUR', name: 'Euro', symbol: '€', is_base: false, listings: 0, properties: 0 },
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
      rates: [],
      overrides: [],
      catalogue: [],
    },
  }
}

function row(id: string, property: string, photo: string | null, days: ReturnType<typeof day>[]) {
  return {
    listing_id: id,
    listing_name: property,
    listing_status: 'published',
    property_id: `prp_${id}`,
    property_name: property,
    photo_url: photo,
    timezone: 'America/Toronto',
    currency: 'CAD',
    inventory_scope: 'property',
    days,
    summary: { nights: 5, sold: 2, blocked: 0, occupancy_rate: 40 },
  }
}

function renderCalendar() {
  const all = dates()
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['*'] }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET properties': { body: { data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 } } },
    'GET currencies': { body: currencies() },
    'GET calendar': {
      body: {
        from: all[0],
        to: all[4],
        listings: [
          row(
            'lst_1',
            'Harbour Loft',
            'https://images.example.com/loft.jpg',
            all.map((date, index) => day(date, index < 2 ? { sold_units: 1, available: false, reservation_ids: ['res_1'] } : {})),
          ),
          row('lst_2', 'Attic Room', null, all.map((date) => day(date))),
        ],
        reservations: [
          {
            id: 'res_1',
            confirmation_code: 'HB-000001',
            property_id: 'prp_lst_1',
            listing_id: 'lst_1',
            unit_id: null,
            status: 'confirmed',
            status_colour: 'emerald',
            guest_name: 'Ana Silva',
            check_in_date: all[0],
            check_out_date: all[2],
            nights: 2,
            guests: 2,
            source: 'direct',
            channel: 'airbnb',
            balance_due: 0,
            currency: 'CAD',
          },
        ],
        blocks: [],
      },
    },
  })

  const view = renderWithProviders(<CalendarPage />)

  return { server, view, all }
}

async function openGear() {
  const gear = await screen.findByRole('button', { name: 'Display options' })
  await userEvent.click(gear)

  return { gear, panel: screen.getByRole('dialog', { name: 'Calendar display options' }) }
}

describe('a photo on every row', () => {
  it('shows the photo where there is one and the initials where there is none', async () => {
    const { view } = renderCalendar()

    await screen.findAllByText('Attic Room')
    const image = view.container.querySelector('img.calendar__photo')
    expect(image).toHaveAttribute('src', 'https://images.example.com/loft.jpg')
    expect(image).toHaveAttribute('referrerpolicy', 'no-referrer')

    const fallbacks = screen.getAllByTestId('listing-photo-fallback')
    expect(fallbacks).toHaveLength(1)
    expect(fallbacks[0]).toHaveTextContent('AR')
  })

  it('falls back to the initials when the picture fails to load', async () => {
    const { view } = renderCalendar()

    await screen.findAllByText('Attic Room')
    fireEvent.error(view.container.querySelector('img.calendar__photo')!)

    expect(view.container.querySelector('img.calendar__photo')).toBeNull()
    expect(screen.getAllByTestId('listing-photo-fallback').map((element) => element.textContent)).toEqual(['HL', 'AR'])
  })
})

describe('the display options gear', () => {
  it('turns details on and off at once, and remembers them', async () => {
    const { all, view } = renderCalendar()

    const firstFree = await screen.findAllByTitle(new RegExp(`^${all[3]} · `))
    expect(within(firstFree[0]!).getByText('125')).toBeInTheDocument()
    expect(screen.queryByTestId('calendar-min-stay')).not.toBeInTheDocument()
    expect(screen.queryByTestId('calendar-guest')).not.toBeInTheDocument()
    expect(screen.getAllByText('40% occupied')).toHaveLength(2)

    const { panel } = await openGear()
    await userEvent.click(within(panel).getByLabelText('Nightly price'))
    await userEvent.click(within(panel).getByLabelText('Minimum stay'))
    await userEvent.click(within(panel).getByLabelText('Guest name on booked nights'))
    await userEvent.click(within(panel).getByLabelText('Occupancy'))
    await userEvent.click(within(panel).getByLabelText('Property photo'))
    await userEvent.click(within(panel).getByLabelText('Compact'))

    expect(screen.queryByText('125')).not.toBeInTheDocument()
    expect(screen.getAllByTestId('calendar-min-stay').length).toBeGreaterThan(0)
    // Once per stay in view, on its first night.
    expect(screen.getAllByTestId('calendar-guest')).toHaveLength(1)
    expect(screen.getByTestId('calendar-guest')).toHaveTextContent('Ana')
    expect(screen.queryByText('40% occupied')).not.toBeInTheDocument()
    expect(view.container.querySelector('.calendar__photo')).toBeNull()
    expect(view.container.querySelector('.calendar')).toHaveClass('calendar--compact')

    view.unmount()
    renderCalendar()

    await screen.findAllByText('Attic Room')
    expect(screen.queryByText('125')).not.toBeInTheDocument()
    expect(screen.getAllByTestId('calendar-min-stay').length).toBeGreaterThan(0)
  })

  it('stops highlighting weekends when asked', async () => {
    const { view } = renderCalendar()
    await screen.findAllByText('Attic Room')
    // The grid spans a fortnight or more, so a weekend is always in view.
    expect(view.container.querySelector('.calendar__day--weekend')).not.toBeNull()

    const { panel } = await openGear()
    await userEvent.click(within(panel).getByLabelText('Weekends highlighted'))

    expect(view.container.querySelector('.calendar__day--weekend')).toBeNull()
  })

  it('chooses which currencies the price switch offers', async () => {
    renderCalendar()

    const prices = await screen.findByRole('radiogroup', { name: 'Show prices in' })
    expect(within(prices).getByRole('radio', { name: 'USD' })).toBeInTheDocument()
    await userEvent.click(within(prices).getByRole('radio', { name: 'USD' }))

    const { panel } = await openGear()
    await userEvent.click(within(panel).getByRole('checkbox', { name: /USD/ }))

    const after = screen.getByRole('radiogroup', { name: 'Show prices in' })
    expect(within(after).queryByRole('radio', { name: 'USD' })).not.toBeInTheDocument()
    expect(within(after).getByRole('radio', { name: 'EUR' })).toBeInTheDocument()
    // The currency put away was the one chosen: back to each listing's own.
    expect(within(after).getByRole('radio', { name: 'Listing’s own' })).toHaveAttribute('aria-checked', 'true')

    await userEvent.click(within(panel).getByRole('checkbox', { name: /USD/ }))
    expect(within(screen.getByRole('radiogroup', { name: 'Show prices in' })).getByRole('radio', { name: 'USD' })).toBeInTheDocument()
  })

  it('closes on Escape with focus back on the gear, and resets to the defaults', async () => {
    renderCalendar()
    await screen.findAllByText('Attic Room')

    const { gear, panel } = await openGear()
    expect(gear).toHaveAttribute('aria-expanded', 'true')
    await userEvent.click(within(panel).getByLabelText('Nightly price'))
    expect(screen.queryByText('125')).not.toBeInTheDocument()

    await userEvent.click(within(panel).getByRole('button', { name: 'Reset to defaults' }))
    expect(screen.getAllByText('125').length).toBeGreaterThan(0)

    await userEvent.keyboard('{Escape}')
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Calendar display options' })).not.toBeInTheDocument())
    expect(gear).toHaveFocus()
    expect(gear).toHaveAttribute('aria-expanded', 'false')
  })
})
