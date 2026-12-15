import { describe, expect, it } from 'vitest'
import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { PricingPage } from './PricingPage'
import { AppLayout } from '@/components/AppLayout'
import type {
  PricingDraftPreview,
  PricingNight,
  PricingPreview,
  PricingPropertyDetail,
  StrategyKey,
  StrategyStrip,
  StrategyStripNight,
} from '@/api/pricing'
import { formatMoney } from '@/lib/format'
import { money, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { currentToasts } from '@/lib/toast'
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

function dateAt(offset: number): string {
  return new Date(Date.UTC(2026, 11, 10 + offset)).toISOString().slice(0, 10)
}

function night(offset: number, overrides: Partial<PricingNight> = {}): PricingNight {
  const date = dateAt(offset)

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

/** A strategy card's 14 nights: unchanged at €100 unless said otherwise. */
function strip(enabled: boolean, nights: (offset: number) => Partial<StrategyStripNight> = () => ({})): StrategyStrip {
  return {
    enabled,
    nights: Array.from({ length: 14 }, (_, offset) => ({
      date: dateAt(offset),
      available: true,
      manual: false,
      held: false,
      base: money(10000),
      price: money(10000),
      change: money(0),
      change_basis_points: 0,
      basis_points: 0,
      floor_applied: false,
      label: null,
      detail: null,
      ...nights(offset),
    })),
  }
}

/** The live preview of a page's settings: its own nights, no example from the calendar, flat strips. */
function draftPreview(page: PricingPropertyDetail, overrides: Partial<PricingDraftPreview> = {}): PricingDraftPreview {
  return {
    nights: page.nights,
    notes: [],
    floor: page.settings.floor,
    examples: Object.fromEntries(STRATEGY_KEYS.map((key) => [key, { night: null, notes: [] }])),
    strategies: Object.fromEntries(STRATEGY_KEYS.map((key) => [key, strip(page.settings.strategies[key].enabled)])),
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
    expect(within(nth(rows, 3)).getByText('Manual price')).toBeInTheDocument()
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

describe('PricingPage strategy cards, night by night', () => {
  const MANAGE = ['revenue.view', 'revenue.manage']
  const DRAFT = `pricing/properties/${PROPERTY}/draft-preview`

  /** Decay's strip as the server would draw it for a first step of `first` percent. */
  function decayStrip(first: number): StrategyStrip {
    return strip(true, (offset) =>
      offset === 0
        ? { price: money(10000 - first * 100), change: money(-first * 100), change_basis_points: -first * 100, basis_points: -first * 100, label: 'Last-minute decay' }
        : offset === 3
          ? { available: false }
          : offset === 4
            ? { manual: true, price: money(15000) }
            : offset === 6
              ? { price: money(9000), change: money(-1000), change_basis_points: -1000, basis_points: -2000, floor_applied: true }
              : {},
    )
  }

  it('gives each card its own next 14 nights, and redraws them from one request after a value is typed', async () => {
    const page = detail()
    const api = stub(MANAGE, page, {
      [`GET ${DRAFT}`]: (call) => {
        const typed = JSON.parse(call.query.get('settings') ?? '{}') as { strategies: { last_minute_decay: { steps_percent: number[] } } }
        const first = typed.strategies.last_minute_decay.steps_percent[0] ?? 0

        return { body: { data: draftPreview(page, { strategies: { ...draftPreview(page).strategies, last_minute_decay: decayStrip(first) } }) } }
      },
    })
    renderWithProviders(<PricingPage />)

    const card = await screen.findByTestId('strategy-nights-last_minute_decay')
    const strip = await within(card).findByRole('figure', { name: /Next 14 nights, this strategy alone · EUR/ })
    const cells = within(strip).getAllByRole('listitem')

    expect(cells).toHaveLength(14)
    expect(nth(cells, 0)).toHaveTextContent('Thu 10 Dec 2026: €95, 5% lower')
    expect(nth(cells, 0)).toHaveAttribute('data-kind', 'down')
    expect(nth(cells, 3)).toHaveTextContent('booked or closed')
    expect(nth(cells, 3)).toHaveAttribute('data-kind', 'booked')
    expect(nth(cells, 4)).toHaveTextContent('manual price €150, left alone')
    expect(nth(cells, 4)).toHaveAttribute('data-kind', 'manual')
    expect(nth(cells, 6)).toHaveTextContent('held at the floor (10% lower)')
    expect(strip).toHaveAccessibleDescription(
      'With only this strategy: 0 higher, 2 lower, 10 unchanged, 1 booked or closed, 1 with a manual price; 1 held at the floor.',
    )
    // On, so not labelled as what it would do.
    expect(within(card).queryByText('Switched off: what it would do')).not.toBeInTheDocument()

    await waitFor(() => expect(screen.getByTestId('pricing-preview-summary')).not.toHaveTextContent('Updating'))
    const before = api.callsTo('GET', DRAFT).length

    // A burst of typing in this card's settings…
    const step = screen.getByRole('spinbutton', { name: 'Night 1 drop' })
    await userEvent.clear(step)
    await userEvent.type(step, '12')

    // …redraws its strip, before anything is saved…
    await waitFor(() => expect(nth(within(card).getAllByRole('listitem'), 0)).toHaveTextContent('Thu 10 Dec 2026: €88, 12% lower'))

    // …from one request for the whole page, not one per keystroke or card.
    expect(api.callsTo('GET', DRAFT)).toHaveLength(before + 1)
    const last = api.callsTo('GET', DRAFT).at(-1)
    expect(last !== undefined && (JSON.parse(last.query.get('settings') ?? '{}') as { strategies: { last_minute_decay: { steps_percent: number[] } } }).strategies.last_minute_decay.steps_percent[0]).toBe(12)
    expect(api.calls.filter((call) => call.method !== 'GET')).toHaveLength(0)
  })

  it('shows a switched-off strategy’s nights as what it would do, and says so', async () => {
    const page = detail()
    const weekend = strip(false, (offset) =>
      offset === 1 || offset === 2 ? { price: money(11500), change: money(1500), change_basis_points: 1500, basis_points: 1500, label: 'Weekend' } : {},
    )
    stub(MANAGE, page, {
      [`GET ${DRAFT}`]: { body: { data: draftPreview(page, { strategies: { ...draftPreview(page).strategies, weekday_premiums: weekend } }) } },
    })
    renderWithProviders(<PricingPage />)

    const card = await screen.findByTestId('strategy-nights-weekday_premiums')
    const figure = await within(card).findByRole('figure')

    expect(within(card).getByText('Switched off: what it would do')).toBeInTheDocument()
    expect(figure).toHaveAccessibleDescription('Off. Switched on alone it would make 2 higher, 0 lower, 12 unchanged.')
    expect(nth(within(figure).getAllByRole('listitem'), 1)).toHaveTextContent('Fri 11 Dec 2026: €115, 15% higher')

    await userEvent.click(screen.getByRole('switch', { name: 'Weekend and weekday premiums' }))

    expect(within(card).queryByText('Switched off: what it would do')).not.toBeInTheDocument()
    expect(figure).toHaveAccessibleDescription('With only this strategy: 2 higher, 0 lower, 12 unchanged.')
  })
})

describe('PricingPage manual prices, on the spot', () => {
  const MANUAL = ['revenue.view', 'revenue.manage', 'calendar.update', 'listings.update']
  const DAYS = 'calendar/listings/lst_1/days'
  const BUTTON = /^Manual price €120 on Sat 12 Dec 2026: change or remove$/

  function held(answer: { status?: number; body?: unknown }) {
    let release = () => {}
    const handler = () =>
      new Promise<{ status?: number; body?: unknown }>((resolve) => {
        release = () => resolve(answer)
      })

    return { handler, release: () => release() }
  }

  async function manualRow() {
    const table = await screen.findByRole('table', { name: 'Next 30 nights' })

    return nth(within(table).getAllByRole('row'), 3)
  }

  it('changes a night’s manual price from the 30-night table at once, through the calendar’s endpoint', async () => {
    const after = detail()
    after.nights[2] = night(2, { override: money(13500), final: money(13500), current: money(13500) })
    const patch = held({ body: { message: '1 date(s) updated.', updated: 1 } })
    const api = stub(MANUAL, detail(), { [`PATCH ${DAYS}`]: patch.handler })
    renderWithProviders(<PricingPage />)

    const row = await manualRow()
    await userEvent.click(within(row).getByRole('button', { name: BUTTON }))

    const editor = await screen.findByRole('dialog', { name: 'Manual price' })
    expect(editor).toHaveAccessibleDescription('Sat 12 Dec 2026')
    const input = within(editor).getByLabelText('Price for the night')
    expect(input).toHaveValue('120.00')
    await userEvent.clear(input)
    await userEvent.type(input, '135')
    await userEvent.click(within(editor).getByRole('button', { name: 'Save price' }))

    // Shown at once, while the server has not answered yet.
    expect(screen.queryByRole('dialog', { name: 'Manual price' })).not.toBeInTheDocument()
    await waitFor(() => expect(within(row).getByText(formatMoney(money(13500)))).toBeInTheDocument())
    expect(within(row).getByText('Saving…')).toBeInTheDocument()
    await waitFor(() => expect(api.callsTo('PATCH', DAYS)).toHaveLength(1))
    expect(nth(api.callsTo('PATCH', DAYS), 0).body).toEqual({ from: '2026-12-12', to: '2026-12-12', rate_override: 13500 })

    // Once it has, the page asks again and shows the server's numbers.
    const asked = api.callsTo('GET', `pricing/properties/${PROPERTY}`).length
    api.on(`GET pricing/properties/${PROPERTY}`, { body: { data: after } })
    patch.release()

    await waitFor(() => expect(api.callsTo('GET', `pricing/properties/${PROPERTY}`).length).toBeGreaterThan(asked))
    await waitFor(() => expect(within(row).queryByText('Saving…')).not.toBeInTheDocument())
    expect(within(row).getByRole('button', { name: /^Manual price €135 on Sat 12 Dec 2026/ })).toBeInTheDocument()
    expect(api.callsTo('GET', `pricing/properties/${PROPERTY}/draft-preview`).length).toBeGreaterThan(1)
  })

  it('refuses a price below the minimum before sending anything', async () => {
    const page = detail()
    page.settings.floor = money(8000)
    page.settings.minimum_nightly_rate = money(8000)
    const api = stub(MANUAL, page)
    renderWithProviders(<PricingPage />)

    await userEvent.click(within(await manualRow()).getByRole('button', { name: BUTTON }))
    const editor = await screen.findByRole('dialog', { name: 'Manual price' })
    expect(editor).toHaveTextContent('Not below the minimum nightly price, €80.')

    const input = within(editor).getByLabelText('Price for the night')
    await userEvent.clear(input)
    await userEvent.type(input, '70')
    await userEvent.click(within(editor).getByRole('button', { name: 'Save price' }))

    expect(within(editor).getByRole('alert')).toHaveTextContent('below this property’s minimum nightly price of €80')
    expect(input).toHaveAttribute('aria-invalid', 'true')
    expect(api.callsTo('PATCH', DAYS)).toHaveLength(0)
  })

  it('removes a manual price after confirming, and puts it back with the reason when the server refuses', async () => {
    const patch = held({ status: 403, body: { message: 'This action is unauthorized.' } })
    const api = stub(MANUAL, detail(), { [`PATCH ${DAYS}`]: patch.handler })
    renderWithProviders(<PricingPage />)

    const row = await manualRow()
    await userEvent.click(within(row).getByRole('button', { name: BUTTON }))
    const editor = await screen.findByRole('dialog', { name: 'Manual price' })

    await userEvent.click(within(editor).getByRole('button', { name: 'Remove manual price' }))
    expect(editor).toHaveTextContent(
      'Remove the manual price of €120 on Sat 12 Dec 2026? The night goes back to following the pricing rules.',
    )
    // Asked, not done.
    expect(api.callsTo('PATCH', DAYS)).toHaveLength(0)

    await userEvent.click(within(editor).getByRole('button', { name: 'Remove manual price' }))

    await waitFor(() => expect(within(row).getByText('Back to the rules…')).toBeInTheDocument())
    await waitFor(() => expect(api.callsTo('PATCH', DAYS)).toHaveLength(1))
    expect(nth(api.callsTo('PATCH', DAYS), 0).body).toEqual({ from: '2026-12-12', to: '2026-12-12', rate_override: null })

    patch.release()

    // Back as it was, with the server's reason next to the night.
    await waitFor(() => expect(within(row).getByRole('button', { name: BUTTON })).toBeInTheDocument())
    expect(within(row).getByText(formatMoney(money(12000)))).toBeInTheDocument()
    expect(within(row).getByRole('alert')).toHaveTextContent('Not removed: This action is unauthorized.')
  })

  it('offers the same editor from the live preview: the diamond under the chart and the night-by-night table', async () => {
    stub(MANUAL)
    renderWithProviders(<PricingPage />)

    const chart = await screen.findByTestId('pricing-preview-chart')
    const figure = chart.closest('figure')
    if (figure === null) throw new Error('No chart.')
    const diamond = within(figure).getByRole('button', { name: BUTTON })

    await userEvent.click(diamond)
    expect(await screen.findByRole('dialog', { name: 'Manual price' })).toHaveAccessibleDescription('Sat 12 Dec 2026')
    await userEvent.keyboard('{Escape}')
    expect(screen.queryByRole('dialog', { name: 'Manual price' })).not.toBeInTheDocument()
    expect(diamond).toHaveFocus()

    await userEvent.click(screen.getByText('Night by night'))
    const nights = screen.getByRole('table', { name: 'Preview, night by night' })
    await userEvent.click(within(nights).getByRole('button', { name: BUTTON }))
    expect(await screen.findByRole('dialog', { name: 'Manual price' })).toBeInTheDocument()
  })

  it('offers nothing to change to somebody who may not change the calendar', async () => {
    // Pricing managed, the calendar not.
    stub(['revenue.view', 'revenue.manage', 'calendar.update'])
    renderWithProviders(<PricingPage />)

    const row = await manualRow()
    expect(within(row).getByText('Manual price')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /change or remove/ })).not.toBeInTheDocument()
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

describe('a link to one property', () => {
  const OTHER = 'prop_2'
  const list = {
    body: {
      data: [
        { id: PROPERTY, name: 'Harbour Flat', currency: 'EUR', timezone: 'Europe/Lisbon', mode: 'off', floor: null },
        { id: OTHER, name: 'Old Mill', currency: 'EUR', timezone: 'Europe/Lisbon', mode: 'off', floor: null },
      ],
    },
  }

  // The calendar's month view links its Pricing row to the listing's property.
  it('opens the property the address names', async () => {
    const page = detail()
    const server = stub(['revenue.view'], page, {
      'GET pricing/properties': list,
      [`GET pricing/properties/${OTHER}`]: { body: { data: page } },
      [`GET pricing/properties/${OTHER}/changes`]: { body: { data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 } } },
      [`GET pricing/properties/${OTHER}/preview`]: { body: { data: PREVIEW } },
      [`GET pricing/properties/${OTHER}/draft-preview`]: { body: { data: draftPreview(page) } },
    })
    renderWithProviders(<PricingPage />, { route: `/pricing?property=${OTHER}` })

    await waitFor(() => expect(server.callsTo('GET', `pricing/properties/${OTHER}`).length).toBeGreaterThan(0))
    expect(server.callsTo('GET', `pricing/properties/${PROPERTY}`)).toHaveLength(0)
  })

  it('falls back to the first property for one that is not this person’s', async () => {
    const server = stub(['revenue.view'], detail(), { 'GET pricing/properties': list })
    renderWithProviders(<PricingPage />, { route: '/pricing?property=prop_elsewhere' })

    await waitFor(() => expect(server.callsTo('GET', `pricing/properties/${PROPERTY}`).length).toBeGreaterThan(0))
    expect(server.callsTo('GET', 'pricing/properties/prop_elsewhere')).toHaveLength(0)
  })
})

describe('PricingPage nights, edited in place and together', () => {
  const MANUAL = ['revenue.view', 'revenue.manage', 'calendar.update', 'listings.update']
  const DAYS = 'calendar/listings/lst_1/days'
  const SAVED = { body: { message: '1 date(s) updated.', updated: 1 } }

  async function rows() {
    const table = await screen.findByRole('table', { name: 'Next 30 nights' })

    return within(table).getAllByRole('row').slice(1)
  }

  it('edits a night’s price where it stands: Enter saves at once, through the calendar’s endpoint', async () => {
    // Held, so what is on screen before the server answers can be read.
    let release = () => {}
    const api = stub(MANUAL, detail(), {
      [`PATCH ${DAYS}`]: () =>
        new Promise((resolve) => {
          release = () => resolve(SAVED)
        }),
    })
    renderWithProviders(<PricingPage />)

    const row = nth(await rows(), 0)
    await userEvent.click(within(row).getByRole('button', { name: '€100 on Thu 10 Dec 2026: change the price' }))

    const input = within(row).getByRole('textbox', { name: 'Price for Thu 10 Dec 2026, in EUR' })
    expect(input).toHaveFocus()
    expect(input).toHaveValue('100.00')
    await userEvent.clear(input)
    await userEvent.type(input, '110{Enter}')

    // Shown straight away, before the server has answered.
    await waitFor(() => expect(within(row).getByText(formatMoney(money(11000)))).toBeInTheDocument())
    await waitFor(() => expect(api.callsTo('PATCH', DAYS)).toHaveLength(1))
    expect(nth(api.callsTo('PATCH', DAYS), 0).body).toEqual({ from: '2026-12-10', to: '2026-12-10', rate_override: 11000 })
    expect(within(row).getByText('Saving…')).toBeInTheDocument()
    release()
  })

  it('leaves the price as it was on Escape, and sends nothing for a price left unchanged', async () => {
    const api = stub(MANUAL, detail(), { [`PATCH ${DAYS}`]: SAVED })
    renderWithProviders(<PricingPage />)

    const row = nth(await rows(), 0)
    const price = within(row).getByRole('button', { name: /change the price$/ })
    await userEvent.click(price)
    await userEvent.type(within(row).getByRole('textbox'), '5{Escape}')

    expect(within(row).queryByRole('textbox')).not.toBeInTheDocument()
    expect(within(row).getByRole('button', { name: /change the price$/ })).toHaveFocus()

    // In and out again without a change: nothing to send, nothing pinned.
    await userEvent.click(within(row).getByRole('button', { name: /change the price$/ }))
    await userEvent.click(document.body)
    expect(within(row).queryByRole('textbox')).not.toBeInTheDocument()
    expect(api.callsTo('PATCH', DAYS)).toHaveLength(0)
  })

  it('saves on leaving the field, refuses a price below the floor there, and says a refusal in a toast', async () => {
    const page = detail()
    page.settings.floor = money(8000)
    const api = stub(MANUAL, page, { [`PATCH ${DAYS}`]: { status: 422, body: { message: 'Invalid.', errors: { rate_override: ['Below the floor.'] } } } })
    renderWithProviders(<PricingPage />)

    const row = nth(await rows(), 1)
    await userEvent.click(within(row).getByRole('button', { name: /change the price$/ }))
    const input = within(row).getByRole('textbox')
    await userEvent.clear(input)
    await userEvent.type(input, '70{Enter}')

    expect(within(row).getByRole('alert')).toHaveTextContent('below this property’s minimum nightly price of €80')
    expect(input).toHaveAttribute('aria-invalid', 'true')
    expect(api.callsTo('PATCH', DAYS)).toHaveLength(0)

    await userEvent.clear(input)
    await userEvent.type(input, '95')
    fireEvent.blur(input)

    await waitFor(() => expect(api.callsTo('PATCH', DAYS)).toHaveLength(1))
    expect(nth(api.callsTo('PATCH', DAYS), 0).body).toEqual({ from: '2026-12-11', to: '2026-12-11', rate_override: 9500 })

    // Put back, with the reason beside the night and in a toast.
    await waitFor(() => expect(within(row).getByRole('alert')).toHaveTextContent('Not saved: Below the floor.'))
    expect(currentToasts().some((item) => item.tone === 'error' && item.body?.includes('Below the floor.'))).toBe(true)
  })

  it('chooses nights by click, shift-click and drag, and changes them together in one request per run', async () => {
    const api = stub(MANUAL, detail(), { [`PATCH ${DAYS}`]: SAVED })
    renderWithProviders(<PricingPage />)

    const all = await rows()
    // A click on the night, then a shift-click four nights on.
    const user = userEvent.setup()
    await user.click(within(nth(all, 0)).getByText('10 Dec 2026'))
    await user.keyboard('{Shift>}')
    await user.click(within(nth(all, 3)).getByText('13 Dec 2026'))
    await user.keyboard('{/Shift}')

    // Pressed on one night and dragged over two more.
    fireEvent.pointerDown(within(nth(all, 10)).getByText('20 Dec 2026'), { button: 0 })
    fireEvent.pointerOver(within(nth(all, 11)).getByText('21 Dec 2026'))
    fireEvent.pointerOver(within(nth(all, 12)).getByText('22 Dec 2026'))
    fireEvent.pointerUp(window)
    fireEvent.click(within(nth(all, 12)).getByText('22 Dec 2026'))

    // The keyboard can choose too: the night's checkbox.
    within(nth(all, 20)).getByRole('checkbox', { name: 'Choose Wed 30 Dec 2026' }).focus()
    await userEvent.keyboard(' ')

    const chosen = all.filter((row) => row.getAttribute('aria-selected') === 'true')
    expect(chosen).toHaveLength(8)

    const bar = screen.getByRole('region', { name: 'Change the chosen nights' })
    expect(bar).toHaveTextContent('8 nights chosen')
    await userEvent.type(within(bar).getByLabelText('Price per night (EUR)'), '150')
    await userEvent.type(within(bar).getByLabelText('Minimum stay (nights)'), '3')
    await userEvent.click(within(bar).getByRole('button', { name: 'Apply to 8 nights' }))

    await waitFor(() => expect(api.callsTo('PATCH', DAYS)).toHaveLength(3))
    expect(api.callsTo('PATCH', DAYS).map((call) => call.body)).toEqual([
      { from: '2026-12-10', to: '2026-12-13', rate_override: 15000, minimum_nights: 3 },
      { from: '2026-12-20', to: '2026-12-22', rate_override: 15000, minimum_nights: 3 },
      { from: '2026-12-30', to: '2026-12-30', rate_override: 15000, minimum_nights: 3 },
    ])

    // Done: the choice is cleared.
    await waitFor(() => expect(screen.queryByRole('region', { name: 'Change the chosen nights' })).not.toBeInTheDocument())
  })

  it('takes the chosen nights’ manual prices off, and refuses an empty change', async () => {
    const api = stub(MANUAL, detail(), { [`PATCH ${DAYS}`]: SAVED })
    renderWithProviders(<PricingPage />)

    const all = await rows()
    await userEvent.click(within(nth(all, 2)).getByRole('checkbox'))
    await userEvent.click(within(nth(all, 3)).getByRole('checkbox'))

    const bar = screen.getByRole('region', { name: 'Change the chosen nights' })
    await userEvent.click(within(bar).getByRole('button', { name: 'Apply to 2 nights' }))
    expect(within(bar).getByRole('alert')).toHaveTextContent('Type a price, a minimum stay, or both.')
    expect(api.callsTo('PATCH', DAYS)).toHaveLength(0)

    await userEvent.click(within(bar).getByRole('button', { name: 'Remove manual prices' }))
    await waitFor(() => expect(api.callsTo('PATCH', DAYS)).toHaveLength(1))
    expect(nth(api.callsTo('PATCH', DAYS), 0).body).toEqual({ from: '2026-12-12', to: '2026-12-13', rate_override: null })
  })

  it('moves to later nights, with the same editing there', async () => {
    const page = detail({ nights_from: '2026-12-10', nights_latest_from: '2027-11-10' })
    const later = detail({
      nights_from: '2027-01-09',
      nights_latest_from: '2027-11-10',
      nights: Array.from({ length: 30 }, (_, offset) => night(offset + 30)),
    })
    const api = stub(MANUAL, page, {
      [`PATCH ${DAYS}`]: SAVED,
      [`GET pricing/properties/${PROPERTY}`]: (call) => ({ body: { data: call.query.get('from') === null ? page : later } }),
    })
    renderWithProviders(<PricingPage />)

    await screen.findByRole('table', { name: 'Next 30 nights' })
    expect(screen.getByRole('button', { name: 'Earlier 30 nights' })).toBeDisabled()
    await userEvent.click(screen.getByRole('button', { name: 'Later 30 nights' }))

    const table = await screen.findByRole('table', { name: '30 nights from 9 Jan 2027' })
    await waitFor(() => expect(within(table).getAllByRole('row')).toHaveLength(31))
    expect(api.calls.some((call) => call.path === `pricing/properties/${PROPERTY}` && call.query.get('from') === '2027-01-09')).toBe(true)

    const first = nth(within(table).getAllByRole('row'), 1)
    await userEvent.click(within(first).getByRole('button', { name: /on Sat 9 Jan 2027: change the price$/ }))
    await userEvent.clear(within(first).getByRole('textbox'))
    await userEvent.type(within(first).getByRole('textbox'), '180{Enter}')
    await waitFor(() => expect(api.callsTo('PATCH', DAYS)).toHaveLength(1))
    expect(nth(api.callsTo('PATCH', DAYS), 0).body).toEqual({ from: '2027-01-09', to: '2027-01-09', rate_override: 18000 })

    await userEvent.click(screen.getByRole('button', { name: 'Back to the next 30' }))
    expect(await screen.findByRole('table', { name: 'Next 30 nights' })).toBeInTheDocument()
  })

  it('offers no editing or choosing to somebody who may not change the calendar', async () => {
    stub(['revenue.view', 'revenue.manage', 'calendar.update'])
    renderWithProviders(<PricingPage />)

    const row = nth(await rows(), 0)
    expect(within(row).queryByRole('checkbox')).not.toBeInTheDocument()
    expect(within(row).queryByRole('button', { name: /change the price$/ })).not.toBeInTheDocument()
    await userEvent.click(within(row).getByText('10 Dec 2026'))
    expect(screen.queryByRole('region', { name: 'Change the chosen nights' })).not.toBeInTheDocument()
  })
})
