import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { PricingPage } from './PricingPage'
import { AppLayout } from '@/components/AppLayout'
import type { PricingNight, PricingPreview, PricingPropertyDetail } from '@/api/pricing'
import { formatMoney } from '@/lib/format'
import { money, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi, type StubbedResponse } from '@/test/server'

/**
 * Manage > Pricing.
 *
 * Off by default, the 30 nights the engine would price, and a confirmation
 * before Automatic that says how many nights change and by how much. Without
 * `revenue.manage` the page reads but offers nothing to press.
 */

const PROPERTY = 'prop_1'

function nth<T>(items: T[], index: number): T {
  const item = items[index]
  if (item === undefined) throw new Error(`Nothing at ${index}.`)
  return item
}

function night(offset: number, overrides: Partial<PricingNight> = {}): PricingNight {
  const date = new Date(Date.UTC(2026, 11, 10 + offset)).toISOString().slice(0, 10)

  return {
    listing_id: 'lst_1',
    date,
    available: true,
    base: money(10000),
    adjustment_basis_points: 0,
    adjustment: money(0),
    strategies: [],
    floor: null,
    floor_applied: false,
    override: null,
    held: false,
    current: money(10000),
    final: money(10000),
    changes: false,
    ...overrides,
  }
}

function detail(overrides: Partial<PricingPropertyDetail> = {}): PricingPropertyDetail {
  return {
    property: { id: PROPERTY, name: 'Harbour Flat', currency: 'EUR', timezone: 'Europe/Lisbon' },
    settings: {
      mode: 'off',
      minimum_nightly_rate: null,
      fixed_costs_per_night: null,
      floor: null,
      strategies: {
        seasonal: { enabled: false, windows: [] },
        weekday_premiums: { enabled: false, weekend_days: [5, 6], weekend_percent: 10, weekday_percent: 0 },
        early_booking: { enabled: false, days_ahead: 60, percent: 10 },
        occupancy_pacing: { enabled: false, window_days: 30, target_percent: 60, band_percent: 10, raise_percent: 10, lower_percent: 10 },
        gap_fill: { enabled: false, max_gap_nights: 3, gap_percent: 10, orphan_percent: 20 },
        last_minute_decay: { enabled: true, window_days: 14, steps_percent: [5, 5, 5, 10, 15, 20, 25, 30] },
      },
      activated_at: null,
      activated_by: null,
      last_run_at: null,
    },
    strategies: [
      { key: 'seasonal', label: 'Seasons and events', group: 'market', description: 'Named date windows.' },
      { key: 'last_minute_decay', label: 'Last-minute decay', group: 'fill', description: 'First unbooked nights drop.' },
    ],
    horizon_days: 180,
    listings: [{ id: 'lst_1', name: 'Harbour Flat', is_primary: true }],
    listing_id: 'lst_1',
    nights: Array.from({ length: 30 }, (_, offset) =>
      offset === 2
        ? night(offset, { override: money(12000), final: money(12000), current: money(12000) })
        : offset === 5
          ? night(offset, { available: false })
          : night(offset),
    ),
    notes: [],
    channels: [{ name: 'Channex', channel: 'channex', receives_rates: true }],
    can_manage: true,
    ...overrides,
  }
}

const PREVIEW: PricingPreview = {
  currency: 'EUR',
  nights: 12,
  total_change: money(-8400),
  higher: 0,
  lower: 12,
  from: '2026-12-10',
  to: '2027-06-07',
  notes: [],
  changes: [{ listing_id: 'lst_1', listing_name: 'Harbour Flat', date: '2026-12-10', old: money(10000), new: money(9500), reason: 'Last-minute decay -5%' }],
}

function stub(permissions: string[], page: PricingPropertyDetail = detail(), extra: Record<string, StubbedResponse> = {}) {
  return stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET pricing/properties': {
      body: { data: [{ id: PROPERTY, name: 'Harbour Flat', currency: 'EUR', timezone: 'Europe/Lisbon', mode: page.settings.mode, floor: null }] },
    },
    [`GET pricing/properties/${PROPERTY}`]: { body: { data: page } },
    [`GET pricing/properties/${PROPERTY}/changes`]: {
      body: { data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 } },
    },
    [`GET pricing/properties/${PROPERTY}/preview`]: { body: { data: PREVIEW } },
    ...extra,
  })
}

describe('PricingPage', () => {
  it('is Off by default and shows the next 30 nights with base, adjustment, floor and final', async () => {
    stub(['revenue.view', 'revenue.manage'])
    renderWithProviders(<PricingPage />)

    const table = await screen.findByRole('table', { name: 'Next 30 nights' })
    const rows = within(table).getAllByRole('row')

    // A header and thirty nights.
    expect(rows).toHaveLength(31)
    for (const heading of ['Night', 'Base', 'Strategy adjustment', 'Floor', 'Final']) {
      expect(within(nth(rows, 0)).getByRole('columnheader', { name: heading })).toBeInTheDocument()
    }

    expect(screen.getByRole('radio', { name: /^Off/ })).toBeChecked()
    expect(screen.getByRole('radio', { name: /^Suggest only/ })).not.toBeChecked()
    expect(screen.getByRole('radio', { name: /^Automatic/ })).not.toBeChecked()

    // The manual price is marked and is the final price.
    expect(within(nth(rows, 3)).getByText('Override')).toBeInTheDocument()
    expect(within(nth(rows, 3)).getByText(formatMoney(money(12000)))).toBeInTheDocument()
    expect(within(nth(rows, 6)).getByText('Booked or closed')).toBeInTheDocument()
  })

  it('shows what Suggest only would set without offering to apply it', async () => {
    const page = detail()
    page.settings.mode = 'suggest'
    page.nights[0] = night(0, { adjustment_basis_points: -500, adjustment: money(-500), final: money(9500), changes: true, strategies: [{ key: 'last_minute_decay', kind: 'last_minute', label: 'Last-minute decay', basis_points: -500, detail: '' }] })
    page.nights[9] = night(9, { adjustment_basis_points: -3000, adjustment: money(-3000), floor: money(8000), floor_applied: true, final: money(8000), changes: true })
    stub(['revenue.view', 'revenue.manage'], page)
    renderWithProviders(<PricingPage />)

    const table = await screen.findByRole('table', { name: 'Next 30 nights' })
    const rows = within(table).getAllByRole('row')

    expect(screen.getByRole('radio', { name: /^Suggest only/ })).toBeChecked()
    expect(within(nth(rows, 1)).getByText('(-5%)')).toBeInTheDocument()
    expect(within(nth(rows, 10)).getByText('At floor')).toBeInTheDocument()
    expect(within(nth(rows, 10)).getByText(formatMoney(money(8000)), { selector: 'strong' })).toBeInTheDocument()
  })

  it('asks for confirmation stating how many nights and how much change before turning Automatic on', async () => {
    const after = detail()
    after.settings.mode = 'automatic'
    const api = stub(['revenue.view', 'revenue.manage'], detail(), {
      [`POST pricing/properties/${PROPERTY}/activate`]: {
        body: { data: after, run: { nights: 12, total_change: money(-8400), run_id: 'run_1' } },
      },
    })
    renderWithProviders(<PricingPage />)

    await userEvent.click(await screen.findByRole('radio', { name: /^Automatic/ }))

    const dialog = await screen.findByRole('dialog', { name: 'Turn on Automatic pricing' })
    const summary = await within(dialog).findByTestId('pricing-confirm-summary')

    expect(summary).toHaveTextContent('12 nights will change')
    expect(summary).toHaveTextContent(formatMoney(money(-8400)))
    expect(api.callsTo('POST', `pricing/properties/${PROPERTY}/activate`)).toHaveLength(0)

    await userEvent.click(within(dialog).getByRole('button', { name: 'Turn on Automatic and change 12 nights' }))

    await waitFor(() => expect(api.callsTo('POST', `pricing/properties/${PROPERTY}/activate`)).toHaveLength(1))
    expect(nth(api.callsTo('POST', `pricing/properties/${PROPERTY}/activate`), 0).body).toEqual({
      confirm: true,
      nights: 12,
      total_change: -8400,
      listing_id: null,
    })
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
  })

  it('cancelling the confirmation changes nothing', async () => {
    const api = stub(['revenue.view', 'revenue.manage'])
    renderWithProviders(<PricingPage />)

    await userEvent.click(await screen.findByRole('radio', { name: /^Automatic/ }))
    const dialog = await screen.findByRole('dialog', { name: 'Turn on Automatic pricing' })
    await within(dialog).findByTestId('pricing-confirm-summary')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }))

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(screen.getByRole('radio', { name: /^Off/ })).toBeChecked()
    expect(api.calls.filter((call) => call.method !== 'GET')).toHaveLength(0)
  })

  it('saves the minimum nightly price in minor units and edited decay steps', async () => {
    const api = stub(['revenue.view', 'revenue.manage'], detail(), {
      [`PUT pricing/properties/${PROPERTY}`]: { body: { data: detail() } },
    })
    renderWithProviders(<PricingPage />)

    const minimum = await screen.findByLabelText(/Minimum nightly price/)
    await userEvent.type(minimum, '80')
    const first = screen.getByRole('spinbutton', { name: 'Night 1 drop' })
    await userEvent.clear(first)
    await userEvent.type(first, '7')
    await userEvent.click(screen.getByRole('button', { name: 'Save' }))

    await waitFor(() => expect(api.callsTo('PUT', `pricing/properties/${PROPERTY}`)).toHaveLength(1))
    const body = nth(api.callsTo('PUT', `pricing/properties/${PROPERTY}`), 0).body as Record<string, unknown>
    expect(body.minimum_nightly_rate).toBe(8000)
    expect(body.fixed_costs_per_night).toBeNull()
    expect(body.mode).toBe('off')
    expect((body.strategies as { last_minute_decay: { steps_percent: number[] } }).last_minute_decay.steps_percent).toEqual([7, 5, 5, 10, 15, 20, 25, 30])
  })

  it('reads without the manage permission but offers nothing to change', async () => {
    const page = detail({ can_manage: false })
    page.settings.mode = 'automatic'
    stub(['revenue.view'], page, {
      [`GET pricing/properties/${PROPERTY}/changes`]: {
        body: {
          data: [{
            id: 'chg_1', listing: { id: 'lst_1', name: 'Harbour Flat' }, night: '2026-12-12', kind: 'automatic', trigger: 'midnight',
            old: money(10000), new: money(9500), change: money(-500), reason: 'Last-minute decay -5%', run_id: 'run_1',
            by: null, created_at: '2026-12-10T00:05:00Z', reverted_at: null, reverted_by: null, revertible: true, not_revertible_because: null,
          }],
          meta: { current_page: 1, last_page: 1, per_page: 25, total: 1 },
        },
      },
    })
    renderWithProviders(<PricingPage />)

    await screen.findByRole('table', { name: 'Next 30 nights' })
    await screen.findByRole('table', { name: 'Change log' })

    expect(screen.queryByRole('button', { name: 'Save' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Revert' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Preview and apply now' })).not.toBeInTheDocument()
    for (const radio of screen.getAllByRole('radio')) expect(radio).toBeDisabled()
    expect(screen.getByLabelText(/Minimum nightly price/)).toBeDisabled()
  })

  it('reverts an automatic change in one click', async () => {
    const page = detail()
    page.settings.mode = 'automatic'
    const api = stub(['revenue.view', 'revenue.manage'], page, {
      [`GET pricing/properties/${PROPERTY}/changes`]: {
        body: {
          data: [{
            id: 'chg_1', listing: { id: 'lst_1', name: 'Harbour Flat' }, night: '2026-12-12', kind: 'automatic', trigger: 'midnight',
            old: money(10000), new: money(9500), change: money(-500), reason: 'Last-minute decay -5%', run_id: 'run_1',
            by: null, created_at: '2026-12-10T00:05:00Z', reverted_at: null, reverted_by: null, revertible: true, not_revertible_because: null,
          }],
          meta: { current_page: 1, last_page: 1, per_page: 25, total: 1 },
        },
      },
      'POST pricing/changes/chg_1/revert': { body: { data: { id: 'chg_2', night: '2026-12-12', old: money(9500), new: money(10000), reverts_change_id: 'chg_1' } } },
    })
    renderWithProviders(<PricingPage />)

    await userEvent.click(await screen.findByRole('button', { name: 'Revert' }))

    await waitFor(() => expect(api.callsTo('POST', 'pricing/changes/chg_1/revert')).toHaveLength(1))
  })
})

describe('Pricing in the navigation', () => {
  async function layout(permissions: string[]) {
    stubApi({ 'GET auth/me': { body: session({ permissions }) } })
    renderWithProviders(
      <AppLayout>
        <p>content</p>
      </AppLayout>,
    )
    await screen.findByText('Demo Hospitality Group', { selector: 'strong' })
  }

  it('shows under Manage with revenue.view', async () => {
    await layout(['revenue.view'])

    expect(screen.getByRole('link', { name: 'Pricing' })).toHaveAttribute('href', '/pricing')
  })

  it('is hidden without it', async () => {
    await layout(['properties.view', 'pricing.view'])

    expect(screen.queryByRole('link', { name: 'Pricing' })).not.toBeInTheDocument()
  })
})
