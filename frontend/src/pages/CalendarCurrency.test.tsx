import { describe, expect, it } from 'vitest'
import { fireEvent, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { CurrenciesResponse, DisplayRate } from '@/api/currencies'
import { CalendarPage } from '@/pages/CalendarPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import { addCalendarDays, toDateInput } from '@/lib/format'

/**
 * Showing the calendar's prices in another currency.
 *
 * For reading only: a converted figure carries "≈", the rate and the rate's
 * date, and each listing's own currency stays what a price is typed in, saved
 * in and sent to channels. Until somebody picks, every listing shows its own.
 */
function dates(): string[] {
  const from = toDateInput(new Date())

  return Array.from({ length: 5 }, (_, index) => addCalendarDays(from, index))
}

function day(date: string, rate: number) {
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
    rate,
    note: null,
    reservation_ids: [],
    block_ids: [],
  }
}

function rate(overrides: Partial<DisplayRate> = {}): DisplayRate {
  return {
    from: 'CAD',
    to: 'USD',
    known: true,
    rate: '0.7012',
    rate_date: '2026-12-08',
    source: 'bank_of_canada',
    source_label: 'Bank of Canada',
    manual: false,
    override_id: null,
    ...overrides,
  }
}

function currencies(rates: DisplayRate[] = [rate()]): CurrenciesResponse {
  return {
    data: [
      { id: 'cur_cad', code: 'CAD', name: 'Canadian dollar', symbol: 'CA$', is_base: true, listings: 1, properties: 1 },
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
      rates,
      overrides: [],
      catalogue: [],
    },
  }
}

function renderCalendar(rates?: DisplayRate[]) {
  const all = dates()
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['*'] }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET properties': { body: { data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 } } },
    'GET currencies': { body: currencies(rates) },
    'GET calendar': {
      body: {
        from: all[0],
        to: all[4],
        listings: [
          {
            listing_id: 'lst_1',
            listing_name: 'Harbour Loft',
            listing_status: 'published',
            property_id: 'prp_1',
            property_name: 'Old Port',
            timezone: 'America/Toronto',
            currency: 'CAD',
            inventory_scope: 'property',
            days: all.map((date) => day(date, 12500)),
            summary: { nights: 5, sold: 0, blocked: 0, occupancy_rate: 0 },
          },
        ],
        reservations: [],
        blocks: [],
      },
    },
  })

  const view = renderWithProviders(<CalendarPage />)

  return { server, view, all }
}

describe('showing prices in another currency', () => {
  it('shows each listing in its own currency until somebody picks', async () => {
    const { all } = renderCalendar()

    const cell = await screen.findByTitle(new RegExp(`^${all[0]} · .*Price 125\\.00 CAD$`))
    expect(within(cell).getByText('125')).toBeInTheDocument()
    expect(await screen.findByRole('radio', { name: 'Listing’s own' })).toHaveAttribute('aria-checked', 'true')
    expect(screen.queryByText(/≈/)).not.toBeInTheDocument()
  })

  it('converts to whole numbers with no prefix, keeping the rate, its date and the own price in the tooltip', async () => {
    const { all } = renderCalendar()

    await userEvent.click(await screen.findByRole('radio', { name: 'USD' }))

    // 125.00 CAD × 0.7012 = 87.65 USD.
    const cell = screen.getByTitle(new RegExp(`^${all[0]} · `))
    expect(cell.title).toContain('Price 125.00 CAD · In USD: US$87.65 at 0.7012 (8 Dec 2026)')
    expect(within(cell).getByText('88')).toHaveClass('calendar__price--approx')
    expect(screen.queryByText(/[≈~]\d/)).not.toBeInTheDocument()

    expect(screen.getByTestId('calendar-row-currency')).toHaveTextContent('CAD shown in USD at 0.7012 (8 Dec 2026)')
    expect(screen.getByTestId('calendar-currency-note')).toHaveTextContent(/for reading only/)
  })

  it('remembers the choice for this person', async () => {
    const first = renderCalendar()
    await userEvent.click(await screen.findByRole('radio', { name: 'USD' }))
    first.view.unmount()

    renderCalendar()
    expect(await screen.findByRole('radio', { name: 'USD' })).toHaveAttribute('aria-checked', 'true')
    expect((await screen.findAllByText('88')).length).toBeGreaterThan(0)
  })

  it('says a typed rate is manual', async () => {
    renderCalendar([rate({ rate: '0.75', rate_date: '2026-12-09', source: 'manual', source_label: 'Manual', manual: true, override_id: 'ovr_1' })])

    await userEvent.click(await screen.findByRole('radio', { name: 'USD' }))

    expect(screen.getByTestId('calendar-row-currency')).toHaveTextContent('at 0.7500 (manual, 9 Dec 2026)')
    // 125.00 CAD × 0.75 = 93.75, shown whole.
    expect(screen.getAllByText('94').length).toBeGreaterThan(0)
  })

  it('keeps the listing’s own price, and says so, when no rate is known', async () => {
    const { all } = renderCalendar([rate({ known: false, rate: null, rate_date: null, source: null, source_label: null })])

    await userEvent.click(await screen.findByRole('radio', { name: 'USD' }))

    expect(screen.getByTestId('calendar-row-currency')).toHaveTextContent('No CAD→USD rate yet: shown in CAD')
    const cell = screen.getByTitle(new RegExp(`^${all[0]} · .*Price 125\\.00 CAD$`))
    expect(within(cell).getByText('125')).toBeInTheDocument()
  })

  it('still sends a changed price in the listing’s own currency', async () => {
    const { server } = renderCalendar()
    server.on('PATCH calendar/listings/lst_1/days', { body: { message: '1 date(s) updated.', updated: 1 } })

    await userEvent.click(await screen.findByRole('radio', { name: 'USD' }))
    await userEvent.click(screen.getByRole('button', { name: /Change nights/ }))

    expect(screen.getByText(/In the listing’s own currency, not USD/)).toBeInTheDocument()

    await userEvent.selectOptions(screen.getByLabelText(/^Listing/), 'lst_1')
    fireEvent.change(screen.getByLabelText(/^First night/), { target: { value: '2026-12-20' } })
    fireEvent.change(screen.getByLabelText(/^Last night/), { target: { value: '2026-12-20' } })
    await userEvent.type(screen.getByLabelText('Price per night'), '150')
    await userEvent.click(screen.getByRole('button', { name: 'Save these nights' }))

    expect(server.callsTo('PATCH', 'calendar/listings/lst_1/days')[0]?.body).toEqual({
      from: '2026-12-20',
      to: '2026-12-20',
      rate_override: 15000,
    })
  })
})
