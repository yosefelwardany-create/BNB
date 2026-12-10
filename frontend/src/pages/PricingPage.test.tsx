import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { PricingPage } from './PricingPage'
import { AppLayout } from '@/components/AppLayout'
import type { PricingDraftPreview, PricingNight, PricingPreview, PricingPropertyDetail, StrategyKey } from '@/api/pricing'
import { formatMoney } from '@/lib/format'
import { money, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi, type StubbedCall } from '@/test/server'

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
      { key: 'weekday_premiums', label: 'Weekend and weekday premiums', group: 'market', description: 'A percentage on weekend nights.' },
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

const STRATEGY_KEYS: StrategyKey[] = ['seasonal', 'weekday_premiums', 'early_booking', 'occupancy_pacing', 'gap_fill', 'last_minute_decay']

/** The live preview of a page's settings: its own nights, and no example from the calendar. */
function draftPreview(page: PricingPropertyDetail, overrides: Partial<PricingDraftPreview> = {}): PricingDraftPreview {
  return {
    nights: page.nights,
    notes: [],
    floor: page.settings.floor,
    examples: Object.fromEntries(STRATEGY_KEYS.map((key) => [key, { night: null, notes: [] }])),
    ...overrides,
  }
}

/** The settings a live preview call asked about. */
function previewed(call: StubbedCall): { minimum_nightly_rate: number | null; strategies: Record<string, { enabled: boolean }> } {
  return JSON.parse(call.query.get('settings') ?? '{}') as { minimum_nightly_rate: number | null; strategies: Record<string, { enabled: boolean }> }
}

function stub(permissions: string[], page: PricingPropertyDetail = detail(), extra: NonNullable<Parameters<typeof stubApi>[0]> = {}) {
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
    [`GET pricing/properties/${PROPERTY}/draft-preview`]: { body: { data: draftPreview(page) } },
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

describe('PricingPage controls and live preview', () => {
  const MANAGE = ['revenue.view', 'revenue.manage']

  it('chooses the mode on large cards with the arrow keys, and Automatic still asks first', async () => {
    const api = stub(MANAGE)
    renderWithProviders(<PricingPage />)

    const off = await screen.findByRole('radio', { name: 'Off' })
    expect(off).toBeChecked()
    expect(off).toHaveAccessibleDescription('Prices stay as you set them. Nothing automatic runs.')
    expect(screen.getByRole('radio', { name: 'Automatic' })).toHaveAccessibleDescription(/send them to your channels/)

    off.focus()
    await userEvent.keyboard('{ArrowRight}')
    const suggest = screen.getByRole('radio', { name: 'Suggest only' })
    expect(suggest).toBeChecked()
    expect(suggest).toHaveFocus()

    await userEvent.keyboard('{ArrowLeft}')
    expect(off).toBeChecked()

    // Round to Automatic: it opens the confirmation instead of being chosen.
    await userEvent.keyboard('{ArrowLeft}')
    const dialog = await screen.findByRole('dialog', { name: 'Turn on Automatic pricing' })
    expect(await within(dialog).findByTestId('pricing-confirm-summary')).toHaveTextContent('12 nights will change')
    expect(screen.getByRole('radio', { name: 'Automatic' })).not.toBeChecked()
    expect(off).toBeChecked()
    expect(api.calls.filter((call) => call.method !== 'GET')).toHaveLength(0)
  })

  it('shows a strategy’s settings only while its switch is on, with weekend nights as chips', async () => {
    const api = stub(MANAGE, detail(), {
      [`PUT pricing/properties/${PROPERTY}`]: { body: { data: detail() } },
    })
    renderWithProviders(<PricingPage />)

    const weekend = await screen.findByRole('switch', { name: 'Weekend and weekday premiums' })
    expect(weekend).not.toBeChecked()
    expect(screen.queryByRole('spinbutton', { name: 'Weekend (%)' })).not.toBeInTheDocument()

    await userEvent.click(weekend)
    expect(weekend).toBeChecked()
    expect(screen.getByRole('spinbutton', { name: 'Weekend (%)' })).toHaveValue(10)
    expect(screen.getByRole('checkbox', { name: 'Fri' })).toBeChecked()
    expect(screen.getByRole('checkbox', { name: 'Sun' })).not.toBeChecked()
    await userEvent.click(screen.getByRole('checkbox', { name: 'Sun' }))
    expect(screen.getByRole('checkbox', { name: 'Sun' })).toBeChecked()

    // Decay is on in the fixture: switching it off folds its steps away.
    const decay = screen.getByRole('switch', { name: 'Last-minute decay' })
    expect(screen.getByRole('spinbutton', { name: 'Night 1 drop' })).toBeInTheDocument()
    await userEvent.click(decay)
    expect(decay).not.toBeChecked()
    expect(screen.queryByRole('spinbutton', { name: 'Night 1 drop' })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Save' }))
    await waitFor(() => expect(api.callsTo('PUT', `pricing/properties/${PROPERTY}`)).toHaveLength(1))
    const strategies = (nth(api.callsTo('PUT', `pricing/properties/${PROPERTY}`), 0).body as { strategies: PricingPropertyDetail['settings']['strategies'] }).strategies
    expect(strategies.weekday_premiums).toMatchObject({ enabled: true, weekend_days: [0, 5, 6] })
    expect(strategies.last_minute_decay.enabled).toBe(false)
  })

  it('gives each strategy an example from the property’s own rates, or a generic one labelled as such', async () => {
    const page = detail()
    stub(MANAGE, page, {
      [`GET pricing/properties/${PROPERTY}/draft-preview`]: {
        body: {
          data: draftPreview(page, {
            examples: {
              ...draftPreview(page).examples,
              weekday_premiums: {
                night: { date: '2026-12-11', base: money(12000), price: money(13800), basis_points: 1500, label: 'Weekend', detail: 'Weekend night', at_floor: false },
                notes: [],
              },
            },
          }),
        },
      },
    })
    renderWithProviders(<PricingPage />)

    const weekend = await screen.findByTestId('strategy-example-weekday_premiums')
    await waitFor(() => expect(weekend).toHaveTextContent('From your calendar'))
    expect(weekend).toHaveTextContent('Fri 11 Dec 2026: €120 → €138')
    expect(weekend).toHaveTextContent('+15%, weekend night')
    // Off, and still described to whoever is deciding whether to switch it on.
    expect(screen.getByRole('switch', { name: 'Weekend and weekday premiums' })).toHaveAccessibleDescription(/Fri 11 Dec 2026: €120 → €138/)

    const seasons = screen.getByTestId('strategy-example-seasonal')
    expect(seasons).toHaveTextContent('Generic example')
    expect(seasons).toHaveTextContent('A festival week at +15%: a €100 night becomes €115.')
  })

  it('redraws the preview from the unsaved settings, saving nothing, and marks booked, manual and floor nights', async () => {
    const page = detail()
    const base = (offset: number, overrides: Partial<PricingNight> = {}) =>
      night(offset, { base: money(12000), current: money(12000), final: money(12000), ...overrides })
    const nights = (weekendOn: boolean) =>
      Array.from({ length: 30 }, (_, offset) =>
        offset === 3
          ? base(offset, { available: false })
          : offset === 4
            ? base(offset, { override: money(15000), final: money(15000) })
            : offset === 6
              ? base(offset, { adjustment_basis_points: -2000, final: money(10000), floor: money(10000), floor_applied: true })
              : weekendOn && (offset === 1 || offset === 2)
                ? base(offset, { adjustment_basis_points: 1500, final: money(13800) })
                : base(offset),
      )

    const api = stub(MANAGE, page, {
      [`GET pricing/properties/${PROPERTY}/draft-preview`]: (call) => ({
        body: { data: draftPreview(page, { nights: nights(previewed(call).strategies.weekday_premiums?.enabled === true) }) },
      }),
    })
    renderWithProviders(<PricingPage />)

    const summary = await screen.findByTestId('pricing-preview-summary')
    await waitFor(() => expect(summary).toHaveTextContent('Next 14 nights: 0 higher, 1 lower, 11 unchanged, 1 booked or closed, 1 with a manual price.'))
    expect(summary).toHaveTextContent('1 held at the floor.')

    const chart = screen.getByRole('img', { name: /^Next 14 nights/ })
    expect(chart.querySelectorAll('[data-kind="booked"]')).toHaveLength(1)
    expect(chart.querySelectorAll('[data-kind="override"]')).toHaveLength(1)
    expect(chart.querySelectorAll('[data-kind="floor"]')).toHaveLength(1)

    await userEvent.click(screen.getByRole('switch', { name: 'Weekend and weekday premiums' }))

    await waitFor(() => expect(summary).toHaveTextContent('Next 14 nights: 2 higher, 1 lower, 9 unchanged'))
    const last = api.callsTo('GET', `pricing/properties/${PROPERTY}/draft-preview`).at(-1)
    expect(last !== undefined && previewed(last).strategies.weekday_premiums?.enabled).toBe(true)
    expect(chart.querySelectorAll('[data-kind="up"]')).toHaveLength(2)

    // Thirty nights on request; the saved 30-night table is still there.
    await userEvent.click(screen.getByRole('button', { name: '30 nights' }))
    expect(screen.getByRole('button', { name: '30 nights' })).toHaveAttribute('aria-pressed', 'true')
    expect(screen.getByTestId('pricing-preview-summary')).toHaveTextContent(/^Next 30 nights: 2 higher/)
    expect(screen.getByRole('table', { name: 'Next 30 nights' })).toBeInTheDocument()

    expect(api.calls.filter((call) => call.method !== 'GET')).toHaveLength(0)
  })

  it('draws the floor in use, which amount sets it, and where the base rate sits', async () => {
    const page = detail()
    page.settings.floor = money(7000)
    page.settings.minimum_nightly_rate = money(7000)
    stub(MANAGE, page)
    renderWithProviders(<PricingPage />)

    const scale = await screen.findByTestId('floor-scale')
    expect(scale).toHaveTextContent('Floor in use: €70 · set by your minimum nightly price')
    expect(scale).toHaveTextContent('Base rate, next 30 nights: €100')
    expect(scale).toHaveTextContent('The lowest base rate is €30 above the floor')

    await userEvent.type(screen.getByLabelText(/Fixed costs per night/), '95')
    expect(scale).toHaveTextContent('Floor after saving: €95 · set by your fixed costs per night (in use now: €70)')
    expect(within(scale).getByRole('img', { name: /Floor at €95, set by your fixed costs per night\. Minimum at €70\. Base rate over the next 30 nights: €100\./ })).toBeInTheDocument()
    expect(scale).toHaveTextContent('Minimum €70, lower, so not the floor')

    const minimum = screen.getByLabelText(/Minimum nightly price/)
    await userEvent.clear(minimum)
    await userEvent.type(minimum, '120')
    expect(scale).toHaveTextContent('Floor after saving: €120 · set by your minimum nightly price')
    // Every night still for sale: not the booked one, nor the manual price.
    expect(scale).toHaveTextContent('28 of the next 30 nights have a base rate below the floor and are charged the floor instead.')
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
