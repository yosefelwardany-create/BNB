import { describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes, useLocation } from 'react-router-dom'
import type { ReportColumn, ReportDefinition, ReportRun, ReportSeries } from '@/api/types'
import { ReportsPage } from '@/pages/ReportsPage'
import { money, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi, type StubbedCall } from '@/test/server'

/**
 * The Reports screen: a chart for every report, figures on hover and focus,
 * drilling into a property or an owner and back, the comparison's deltas,
 * and all of it in the address.
 *
 * The figures are invented and the API is a stub; the server's own tests
 * prove the sums. What is proved here is that the screen draws what it was
 * sent, asks for what it shows, and keeps the view in the URL.
 */

const col = (key: string, label: string, type = 'string'): ReportColumn => ({ key, label, type })

const PROPERTY_DRILL = { param: 'property_ids', field: 'property_id', label: 'property_name', noun: 'property', plural: 'properties' }

const DEFINITIONS: Record<string, ReportDefinition> = {
  occupancy: {
    key: 'occupancy',
    name: 'Occupancy and rate performance',
    description: 'Nights sold, occupancy, ADR and RevPAR per property.',
    category: 'Revenue',
    columns: [
      col('property_name', 'Property'),
      col('nights_sold', 'Nights sold', 'integer'),
      col('nights_available', 'Nights available', 'integer'),
      col('occupancy_rate', 'Occupancy', 'percentage'),
      col('reservations', 'Bookings', 'integer'),
      col('accommodation_revenue', 'Room revenue', 'money'),
      col('adr', 'ADR', 'money'),
      col('revpar', 'RevPAR', 'money'),
    ],
    row_key: ['property_id'],
    directions: { nights_sold: 'up', occupancy_rate: 'up', reservations: 'up', accommodation_revenue: 'up', adr: 'up', revpar: 'up' },
    drill: PROPERTY_DRILL,
    by_property: true,
  },
  source_mix: {
    key: 'source_mix',
    name: 'Booking source mix',
    description: 'Nights, bookings and revenue by source.',
    category: 'Revenue',
    columns: [
      col('source', 'Source'),
      col('reservations', 'Bookings', 'integer'),
      col('nights_sold', 'Nights', 'integer'),
      col('accommodation_revenue', 'Room revenue', 'money'),
      col('adr', 'ADR', 'money'),
      col('share_of_revenue', 'Share of revenue', 'percentage'),
    ],
    row_key: ['source'],
    directions: { reservations: 'up', nights_sold: 'up', accommodation_revenue: 'up', adr: 'up' },
    drill: null,
    by_property: true,
  },
  payment_reconciliation: {
    key: 'payment_reconciliation',
    name: 'Payment reconciliation',
    description: 'Captures, refunds, fees and net settlement by day.',
    category: 'Financials',
    columns: [
      col('date', 'Date', 'date'),
      col('provider', 'Provider'),
      col('method', 'Method'),
      col('payments', 'Payments', 'integer'),
      col('gross_captured', 'Gross captured', 'money'),
      col('processor_fees', 'Processor fees', 'money'),
      col('refunded', 'Refunded', 'money'),
      col('net_settled', 'Net to bank', 'money'),
      col('is_simulated', 'Simulated', 'boolean'),
    ],
    row_key: [],
    directions: { payments: 'up', gross_captured: 'up', net_settled: 'up', processor_fees: 'down', refunded: 'down' },
    drill: null,
    by_property: true,
  },
  tax_liability: {
    key: 'tax_liability',
    name: 'Tax liability',
    description: 'Tax charged per rule.',
    category: 'Financials',
    columns: [
      col('tax_name', 'Tax'),
      col('tax_code', 'Code'),
      col('jurisdiction', 'Jurisdiction'),
      col('bookings', 'Bookings', 'integer'),
      col('collected_by_us', 'We collected', 'money'),
      col('collected_by_channel', 'Channel collected', 'money'),
      col('total_charged', 'Total charged', 'money'),
      col('remittance_reference', 'Remittance reference'),
    ],
    row_key: ['tax_name', 'tax_code', 'jurisdiction'],
    directions: {},
    drill: null,
    by_property: true,
  },
  owner_profit_and_loss: {
    key: 'owner_profit_and_loss',
    name: 'Owner profit and loss',
    description: 'Revenue, deductions and net due per owner.',
    category: 'Owner accounting',
    columns: [
      col('owner_name', 'Owner'),
      col('statements', 'Statements', 'integer'),
      col('nights_sold', 'Nights', 'integer'),
      col('gross_revenue', 'Gross revenue', 'money'),
      col('taxes_collected', 'Tax', 'money'),
      col('channel_commission', 'Channel commission', 'money'),
      col('payment_fees', 'Payment fees', 'money'),
      col('management_fee', 'Management fee', 'money'),
      col('expenses_total', 'Expenses', 'money'),
      col('net_due', 'Net due to owner', 'money'),
      col('paid_out', 'Paid out', 'money'),
    ],
    row_key: ['owner_id'],
    directions: { gross_revenue: 'up', net_due: 'up', management_fee: 'down' },
    drill: { param: 'owner_id', field: 'owner_id', label: 'owner_name', noun: 'owner', plural: 'owners' },
    by_property: false,
  },
  housekeeping: {
    key: 'housekeeping',
    name: 'Housekeeping and maintenance performance',
    description: 'Tasks by kind and assignee.',
    category: 'Operations',
    columns: [
      col('assignee', 'Assigned to'),
      col('kind', 'Kind'),
      col('total', 'Tasks', 'integer'),
      col('completed', 'Completed', 'integer'),
      col('cancelled', 'Cancelled', 'integer'),
      col('outstanding', 'Outstanding', 'integer'),
      col('completed_late', 'Finished late', 'integer'),
      col('on_time_rate', 'On time', 'percentage'),
    ],
    row_key: ['assignee_id', 'kind'],
    directions: { completed: 'up', on_time_rate: 'up', completed_late: 'down', outstanding: 'down' },
    drill: null,
    by_property: true,
  },
  arrivals_departures: {
    key: 'arrivals_departures',
    name: 'Arrivals and departures',
    description: 'Every arrival and departure in the period.',
    category: 'Operations',
    columns: [
      col('date', 'Date', 'date'),
      col('movement', 'Movement'),
      col('property_name', 'Property'),
      col('unit_name', 'Unit'),
      col('confirmation_code', 'Booking'),
      col('guest_name', 'Guest'),
      col('guests', 'Guests', 'integer'),
      col('nights', 'Nights', 'integer'),
      col('source', 'Source'),
      col('balance_due', 'Balance due', 'money'),
      col('online_check_in', 'Checked in online', 'boolean'),
    ],
    row_key: [],
    directions: {},
    drill: PROPERTY_DRILL,
    by_property: true,
  },
}

const PERIOD = { from: '2026-11-11', to: '2026-12-10', filters: {} }
const BEFORE = { from: '2026-10-12', to: '2026-11-10' }

function occupancyRow(id: string, name: string, sold: number, rate: number, revenue: number) {
  return {
    property_id: id,
    property_name: name,
    nights_sold: sold,
    nights_available: 30,
    occupancy_rate: rate,
    reservations: Math.ceil(sold / 4),
    accommodation_revenue: money(revenue),
    adr: money(Math.floor(revenue / Math.max(1, sold))),
    revpar: money(Math.floor(revenue / 30)),
  }
}

function days(columns: ReportColumn[], values: Record<string, unknown>[]): ReportSeries {
  return {
    bucket: 'day',
    columns,
    points: values.map((point, index) => {
      const day = `2026-12-0${index + 1}`

      return { start: day, end: day, values: point }
    }),
  }
}

const OCCUPANCY_SERIES = [
  col('occupancy_rate', 'Occupancy', 'percentage'),
  col('nights_sold', 'Nights sold', 'integer'),
  col('nights_available', 'Nights available', 'integer'),
  col('accommodation_revenue', 'Room revenue', 'money'),
  col('adr', 'ADR', 'money'),
  col('revpar', 'RevPAR', 'money'),
]

/** The occupancy report as the server answers it: filtered, compared and over time as asked. */
function occupancy(call: StubbedCall): ReportRun {
  const property = call.query.get('property_ids[]')
  const all = [occupancyRow('prp_1', 'Casa Example', 20, 66.67, 200000), occupancyRow('prp_2', 'Quinta Example', 12, 40, 96000)]
  const before = [occupancyRow('prp_1', 'Casa Example', 15, 50, 150000), occupancyRow('prp_2', 'Quinta Example', 15, 50, 120000)]
  const rows = all.filter((row) => property === null || row.property_id === property)
  const then = before.filter((row) => property === null || row.property_id === property)
  const total = (list: typeof all, rate: number) => ({
    ...occupancyRow('', '', list.reduce((sum, row) => sum + row.nights_sold, 0), rate, list.reduce((sum, row) => sum + row.accommodation_revenue.amount, 0)),
    property_id: undefined,
    property_name: undefined,
  })
  const series = (scale: number) =>
    days(OCCUPANCY_SERIES, [
      { occupancy_rate: 50 * scale, nights_sold: 1, nights_available: 2, accommodation_revenue: money(10000), adr: money(10000), revpar: money(5000) },
      { occupancy_rate: 100 * scale, nights_sold: 2, nights_available: 2, accommodation_revenue: money(20000), adr: money(10000), revpar: money(10000) },
    ])
  const notes = ['Room revenue excludes fees and tax.']
  const compare = call.query.get('compare')

  return {
    report: DEFINITIONS.occupancy as ReportDefinition,
    rows,
    totals: property === null ? total(rows, 53.33) : total(rows, rows[0]?.occupancy_rate ?? 0),
    notes,
    meta: { currency: 'EUR' },
    parameters: PERIOD,
    ...(call.query.get('series') === '1' ? { series: series(1) } : {}),
    ...(compare !== null
      ? {
          comparison: {
            mode: compare as 'previous_period',
            label: compare === 'previous_period' ? 'Previous period' : 'Same period last year',
            ...BEFORE,
            rows: then,
            totals: property === null ? total(then, 40) : total(then, then[0]?.occupancy_rate ?? 0),
            notes,
            meta: { currency: 'EUR' },
            ...(call.query.get('series') === '1' ? { series: series(0.5) } : {}),
          },
        }
      : {}),
  }
}

function plain(key: string, rows: Record<string, unknown>[], totals: Record<string, unknown>, extra: Partial<ReportRun> = {}): ReportRun {
  return { report: DEFINITIONS[key] as ReportDefinition, rows, totals, notes: [], meta: { currency: 'EUR' }, parameters: PERIOD, ...extra }
}

function owners(call: StubbedCall): ReportRun {
  const owner = (id: string, name: string, gross: number) => ({
    owner_id: id,
    owner_name: name,
    statements: 1,
    nights_sold: 20,
    gross_revenue: money(gross),
    taxes_collected: money(0),
    channel_commission: money(gross * 0.15),
    payment_fees: money(gross * 0.01),
    management_fee: money(gross * 0.2),
    expenses_total: money(10000),
    net_due: money(gross * 0.64 - 10000),
    paid_out: money(50000),
  })
  const all = [owner('own_1', 'Marta Example', 300000), owner('own_2', 'Rui Example', 200000)]
  const only = call.query.get('owner_id')
  const rows = all.filter((row) => only === null || row.owner_id === only)
  const sum = (key: 'gross_revenue' | 'channel_commission' | 'payment_fees' | 'management_fee' | 'expenses_total' | 'net_due' | 'paid_out') =>
    money(rows.reduce((total, row) => total + row[key].amount, 0))

  return plain(
    'owner_profit_and_loss',
    rows,
    {
      statements: rows.length,
      nights_sold: 20 * rows.length,
      gross_revenue: sum('gross_revenue'),
      taxes_collected: money(0),
      channel_commission: sum('channel_commission'),
      payment_fees: sum('payment_fees'),
      management_fee: sum('management_fee'),
      expenses_total: sum('expenses_total'),
      net_due: sum('net_due'),
      paid_out: sum('paid_out'),
    },
    call.query.get('series') === '1'
      ? {
          series: {
            bucket: 'month',
            columns: [col('gross_revenue', 'Gross revenue', 'money'), col('net_due', 'Net due to owner', 'money'), col('paid_out', 'Paid out', 'money')],
            points: [{ start: '2026-11-11', end: '2026-11-30', values: { gross_revenue: sum('gross_revenue'), net_due: sum('net_due'), paid_out: sum('paid_out') } }],
          },
        }
      : {},
  )
}

const RUNS: Record<string, (call: StubbedCall) => ReportRun> = {
  occupancy,
  owner_profit_and_loss: owners,
  source_mix: () =>
    plain(
      'source_mix',
      [
        { source: 'airbnb', reservations: 5, nights_sold: 20, accommodation_revenue: money(200000), adr: money(10000), share_of_revenue: 67.57 },
        { source: 'direct', reservations: 3, nights_sold: 12, accommodation_revenue: money(96000), adr: money(8000), share_of_revenue: 32.43 },
      ],
      { reservations: 8, nights_sold: 32, accommodation_revenue: money(296000), adr: money(9250), share_of_revenue: 100 },
    ),
  payment_reconciliation: () =>
    plain(
      'payment_reconciliation',
      [{ date: '2026-12-01', provider: 'stripe', method: 'card', payments: 2, gross_captured: money(50000), processor_fees: money(1500), refunded: money(0), net_settled: money(48500), is_simulated: true }],
      { payments: 2, gross_captured: money(50000), processor_fees: money(1500), refunded: money(0), net_settled: money(48500) },
      {
        series: days(
          [col('net_settled', 'Net to bank', 'money'), col('processor_fees', 'Processor fees', 'money'), col('refunded', 'Refunded', 'money'), col('gross_captured', 'Gross captured', 'money'), col('payments', 'Payments', 'integer')],
          [{ net_settled: money(48500), processor_fees: money(1500), refunded: money(0), gross_captured: money(50000), payments: 2 }],
        ),
      },
    ),
  tax_liability: () =>
    plain(
      'tax_liability',
      [{ tax_name: 'Tourist tax', tax_code: 'TT', jurisdiction: 'Lisbon', bookings: 4, collected_by_us: money(4000), collected_by_channel: money(2000), total_charged: money(6000), remittance_reference: null }],
      { bookings: 4, collected_by_us: money(4000), collected_by_channel: money(2000), total_charged: money(6000) },
    ),
  housekeeping: () =>
    plain(
      'housekeeping',
      [{ assignee_id: 'usr_2', assignee: 'Joana Example', kind: 'cleaning', total: 10, completed: 8, cancelled: 1, outstanding: 1, completed_late: 2, on_time_rate: 75 }],
      { total: 10, completed: 8, cancelled: 1, outstanding: 1, completed_late: 2, on_time_rate: 75 },
    ),
  arrivals_departures: () =>
    plain(
      'arrivals_departures',
      [{ date: '2026-12-02', movement: 'arrival', property_id: 'prp_1', property_name: 'Casa Example', unit_name: 'Unit 1', confirmation_code: 'HAB-1', guest_name: 'Marta Example', guests: 2, nights: 3, source: 'airbnb', balance_due: money(0), online_check_in: true }],
      { balance_due: money(0) },
      {
        meta: { currency: 'EUR', arrivals: 1, departures: 0, arrivals_with_balance: 0 },
        series: days([col('arrivals', 'Arrivals', 'integer'), col('departures', 'Departures', 'integer'), col('guests', 'Guests', 'integer')], [
          { arrivals: 0, departures: 0, guests: 0 },
          { arrivals: 1, departures: 0, guests: 2 },
        ]),
      },
    ),
}

/** Shows the address the screen is at, so a test can read the view out of it. */
function Address() {
  const location = useLocation()

  return <output data-testid="address">{location.search}</output>
}

function address(): URLSearchParams {
  return new URLSearchParams(screen.getByTestId('address').textContent ?? '')
}

function renderReports(route = '/reports') {
  const routes: Record<string, (call: StubbedCall) => { body: unknown }> = {}
  for (const [key, build] of Object.entries(RUNS)) {
    routes[`GET reports/${key}`] = (call) => ({ body: build(call) })
  }

  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['reports.view', 'reports.export', 'properties.view'] }) },
    'GET reports': { body: { data: Object.values(DEFINITIONS) } },
    'GET properties': {
      body: page([
        { id: 'prp_1', name: 'Casa Example' },
        { id: 'prp_2', name: 'Quinta Example' },
      ]),
    },
    'GET reports/saved': { body: page([]) },
    'GET reports/destinations': { body: { data: [] } },
    'GET reports/occupancy/export': { body: 'property_name\n' },
    ...routes,
  })

  renderWithProviders(
    <Routes>
      <Route
        path="/reports"
        element={
          <>
            <ReportsPage />
            <Address />
          </>
        }
      />
    </Routes>,
    { route },
  )

  return server
}

const lastRun = (server: ReturnType<typeof stubApi>, key: string) => server.callsTo('GET', `reports/${key}`).at(-1)

describe('ReportsPage charts', () => {
  it.each([
    ['occupancy', 'Occupancy by property'],
    ['source_mix', 'Share of room revenue by source'],
    ['payment_reconciliation', 'Payment reconciliation, by day'],
    ['tax_liability', 'Tax by who collected it'],
    ['owner_profit_and_loss', 'From gross revenue to net due'],
    ['housekeeping', 'Tasks by how they ended'],
    ['arrivals_departures', 'Arrivals and departures, by day'],
  ])('draws %s as a chart, with the table still under it', async (key, title) => {
    renderReports(`/reports?report=${key}&compare=none`)

    const figure = await screen.findByRole('figure', { name: title })
    expect(figure).toBeInTheDocument()
    // The chart is a picture of the table, never instead of it.
    expect(screen.getByRole('table')).toBeInTheDocument()
  })

  it('asks for the series only for a report drawn over time', async () => {
    const server = renderReports('/reports?report=payment_reconciliation')
    await screen.findByRole('figure', { name: 'Payment reconciliation, by day' })
    expect(lastRun(server, 'payment_reconciliation')?.query.get('series')).toBe('1')

    await userEvent.click(screen.getByRole('button', { name: 'Occupancy and rate performance' }))
    await screen.findByRole('figure', { name: 'Occupancy by property' })
    expect(lastRun(server, 'occupancy')?.query.get('series')).toBeNull()
  })

  it('draws net due per owner, each owner a way in', async () => {
    renderReports('/reports?report=owner_profit_and_loss&compare=none')

    const owners = await screen.findByRole('figure', { name: 'Net due by owner' })
    expect(within(owners).getByRole('button', { name: /Marta Example.*Open Marta Example/ })).toBeInTheDocument()
  })
})

describe('ReportsPage figures on hover and focus', () => {
  it('shows a bar’s exact figures when the pointer is over it, and hides them when it leaves', async () => {
    renderReports('/reports?report=occupancy')

    const chart = await screen.findByRole('figure', { name: 'Occupancy by property' })
    const bar = within(chart).getByRole('button', { name: /^Casa Example/ })
    expect(screen.queryByTestId('chart-tooltip')).not.toBeInTheDocument()

    await userEvent.hover(bar)
    const tip = screen.getByTestId('chart-tooltip')
    expect(within(tip).getByText('Casa Example')).toBeInTheDocument()
    expect(within(tip).getByText('66.7%')).toBeInTheDocument()
    // The comparison period's figure, beside this one.
    expect(within(tip).getByText('50%')).toBeInTheDocument()

    await userEvent.unhover(bar)
    expect(screen.queryByTestId('chart-tooltip')).not.toBeInTheDocument()
  })

  it('shows the same figures on keyboard focus, and the arrow keys move along the bars', async () => {
    renderReports('/reports?report=occupancy&compare=none')

    const chart = await screen.findByRole('figure', { name: 'Occupancy by property' })
    const [first, second] = within(chart).getAllByRole('button', { name: /Example/ })

    // One tab stop for the whole chart.
    expect(first).toHaveAttribute('tabindex', '0')
    expect(second).toHaveAttribute('tabindex', '-1')

    first?.focus()
    await waitFor(() => expect(within(screen.getByTestId('chart-tooltip')).getByText('Casa Example')).toBeInTheDocument())

    await userEvent.keyboard('{ArrowDown}')
    expect(second).toHaveFocus()
    expect(within(screen.getByTestId('chart-tooltip')).getByText('Quinta Example')).toBeInTheDocument()

    await userEvent.keyboard('{Escape}')
    expect(screen.queryByTestId('chart-tooltip')).not.toBeInTheDocument()
  })

  it('shows a column’s figures over time on focus', async () => {
    renderReports('/reports?report=arrivals_departures&compare=none')

    const chart = await screen.findByRole('figure', { name: 'Arrivals and departures, by day' })
    const columns = within(chart).getAllByRole('img')
    columns[1]?.focus()

    const tip = await screen.findByTestId('chart-tooltip')
    expect(within(tip).getByText('Arrivals')).toBeInTheDocument()
    expect(within(tip).getByText('1')).toBeInTheDocument()
  })
})

describe('ReportsPage drilling in', () => {
  it('opens a property from its table row, draws it over time, and comes back out', async () => {
    const server = renderReports('/reports?report=occupancy')

    await screen.findByRole('figure', { name: 'Occupancy by property' })
    await userEvent.click(screen.getByRole('row', { name: 'Open Casa Example' }))

    // The same report, filtered to the property, over time.
    expect(await screen.findByRole('figure', { name: 'Occupancy, by day' })).toBeInTheDocument()
    expect(address().get('property')).toBe('prp_1')
    const call = lastRun(server, 'occupancy')
    expect(call?.query.get('property_ids[]')).toBe('prp_1')
    expect(call?.query.get('series')).toBe('1')
    expect(screen.getByRole('heading', { name: /Occupancy and rate performance\s*· Casa Example/ })).toBeInTheDocument()
    expect(screen.queryByRole('figure', { name: 'Occupancy by property' })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'All properties' }))

    expect(await screen.findByRole('figure', { name: 'Occupancy by property' })).toBeInTheDocument()
    expect(address().get('property')).toBeNull()
    expect(lastRun(server, 'occupancy')?.query.get('property_ids[]')).toBeNull()
  })

  it('opens a property from its bar in the chart', async () => {
    const server = renderReports('/reports?report=occupancy&compare=none')

    const chart = await screen.findByRole('figure', { name: 'Occupancy by property' })
    await userEvent.click(within(chart).getByRole('button', { name: /^Quinta Example.*Open Quinta Example$/ }))

    await screen.findByRole('figure', { name: 'Occupancy, by day' })
    expect(address().get('property')).toBe('prp_2')
    expect(lastRun(server, 'occupancy')?.query.get('property_ids[]')).toBe('prp_2')
  })

  it('opens an owner by their own filter, not a property', async () => {
    const server = renderReports('/reports?report=owner_profit_and_loss&compare=none')

    await screen.findByRole('figure', { name: 'From gross revenue to net due' })
    await userEvent.click(screen.getByRole('row', { name: 'Open Rui Example' }))

    await screen.findByRole('button', { name: 'All owners' })
    expect(address().get('drill')).toBe('own_2')
    const call = lastRun(server, 'owner_profit_and_loss')
    expect(call?.query.get('owner_id')).toBe('own_2')
    expect(call?.query.get('property_ids[]')).toBeNull()
    expect(await screen.findByRole('figure', { name: 'Owner profit and loss, by month' })).toBeInTheDocument()
  })

  it('drills in with the property picker, for a report whose rows are not properties', async () => {
    const server = renderReports('/reports?report=tax_liability&compare=none')

    await screen.findByRole('figure', { name: 'Tax by who collected it' })
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Property' }), 'prp_2')

    await waitFor(() => expect(lastRun(server, 'tax_liability')?.query.get('property_ids[]')).toBe('prp_2'))
    expect(address().get('property')).toBe('prp_2')
  })

  it('exports the report on screen, drilled in, and never the comparison', async () => {
    const createObjectURL = vi.fn(() => 'blob:report')
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL, revokeObjectURL: vi.fn() }))
    const server = renderReports('/reports?report=occupancy&property=prp_1&compare=previous_period')

    await screen.findByRole('figure', { name: 'Occupancy, by day' })
    await userEvent.click(screen.getByRole('button', { name: 'Export CSV' }))

    await waitFor(() => expect(server.callsTo('GET', 'reports/occupancy/export')).toHaveLength(1))
    const query = server.callsTo('GET', 'reports/occupancy/export')[0]?.query
    expect(query?.get('period')).toBe('last_30_days')
    expect(query?.get('property_ids[]')).toBe('prp_1')
    expect(query?.get('compare')).toBeNull()
    expect(query?.get('series')).toBeNull()
  })
})

describe('ReportsPage comparison', () => {
  it('compares with the previous period by default, and shows the change on totals and rows', async () => {
    const server = renderReports('/reports?report=occupancy')

    await screen.findByRole('figure', { name: 'Occupancy by property' })
    expect(lastRun(server, 'occupancy')?.query.get('compare')).toBe('previous_period')
    expect(screen.getByText(/compared with/)).toBeInTheDocument()

    // The headline: occupancy 53.33% against 40%.
    const tile = screen.getAllByText('Occupancy').map((node) => node.closest('.report-kpi')).find(Boolean) as HTMLElement
    const up = within(tile).getByText(/\+33\.3%/).closest('.delta')
    expect(up).toHaveClass('delta--good')
    expect(within(tile).getByText(/an improvement/)).toBeInTheDocument()

    // A row that fell: Quinta Example, 40% against 50%.
    const row = screen.getByRole('row', { name: 'Open Quinta Example' })
    const occupancyCell = within(row).getAllByRole('cell')[3] as HTMLElement
    const fell = within(occupancyCell).getByText(/−20%/).closest('.delta')
    expect(fell).toHaveClass('delta--bad')
    expect(within(occupancyCell).getByText(/−10 pts/)).toBeInTheDocument()

    // The totals row compares too.
    const totals = screen.getAllByRole('row').find((candidate) => within(candidate).queryByText('Total') !== null) as HTMLElement
    expect(within(totals).getAllByText(/▲/).length).toBeGreaterThan(0)

    // And the chart draws the comparison as a grey tick on each bar.
    const chart = screen.getByRole('figure', { name: 'Occupancy by property' })
    expect(within(chart).getByText('Previous period')).toBeInTheDocument()
    expect(chart.querySelectorAll('.viz-bars__ghost')).toHaveLength(2)
  })

  it('switches to the same period last year, or to nothing, and says so in the address', async () => {
    const server = renderReports('/reports?report=occupancy')

    await screen.findByRole('figure', { name: 'Occupancy by property' })
    const control = screen.getByRole('combobox', { name: 'Compare with' })

    await userEvent.selectOptions(control, 'same_period_last_year')
    await waitFor(() => expect(lastRun(server, 'occupancy')?.query.get('compare')).toBe('same_period_last_year'))
    expect(address().get('compare')).toBe('same_period_last_year')
    const chart = screen.getByRole('figure', { name: 'Occupancy by property' })
    expect(await within(chart).findByText('Same period last year')).toBeInTheDocument()

    await userEvent.selectOptions(control, 'none')
    await waitFor(() => expect(lastRun(server, 'occupancy')?.query.get('compare')).toBeNull())
    expect(address().get('compare')).toBe('none')
    await waitFor(() => expect(document.querySelector('.delta')).toBeNull())
    expect(document.querySelector('.viz-bars__ghost')).toBeNull()
  })

  it('draws the comparison over time as ghost ticks when drilled in', async () => {
    renderReports('/reports?report=occupancy&property=prp_1')

    const chart = await screen.findByRole('figure', { name: 'Occupancy, by day' })
    expect(chart.querySelectorAll('.viz-columns__ghost')).toHaveLength(2)
    expect(within(chart).getByText(/Grey ticks: previous period, lined up day for day/)).toBeInTheDocument()
  })

  it('says when the comparison period could not be added up, instead of showing zeros', async () => {
    const server = renderReports('/reports?report=occupancy')
    server.on('GET reports/occupancy', (call) => ({
      body: {
        ...occupancy(call),
        comparison: { mode: 'previous_period', label: 'Previous period', ...BEFORE, rows: null, totals: null, error: 'Those bookings are in more than one currency.' },
      },
    }))

    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Period' }), 'last_month')

    expect(await screen.findByText(/Not compared with previous period: Those bookings are in more than one currency\./)).toBeInTheDocument()
    expect(document.querySelector('.delta')).toBeNull()
  })
})

describe('ReportsPage address', () => {
  it('opens the view the address describes: report, period, comparison and drill-in', async () => {
    const server = renderReports('/reports?report=owner_profit_and_loss&period=last_month&compare=same_period_last_year&drill=own_1')

    expect(await screen.findByRole('button', { name: 'All owners' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: /Owner profit and loss\s*· Marta Example/ })).toBeInTheDocument()
    expect(screen.getByRole('combobox', { name: 'Period' })).toHaveValue('last_month')
    expect(screen.getByRole('combobox', { name: 'Compare with' })).toHaveValue('same_period_last_year')
    expect(screen.getByRole('button', { name: 'Owner profit and loss' })).toHaveAttribute('aria-current', 'page')

    const call = lastRun(server, 'owner_profit_and_loss')
    expect(call?.query.get('period')).toBe('last_month')
    expect(call?.query.get('compare')).toBe('same_period_last_year')
    expect(call?.query.get('owner_id')).toBe('own_1')
    expect(call?.query.get('series')).toBe('1')
  })

  it('falls back to the defaults for anything in the address it does not recognise', async () => {
    const server = renderReports('/reports?report=occupancy&period=forever&compare=yesterday&property=%3Cscript%3E')

    await screen.findByRole('figure', { name: 'Occupancy by property' })
    const call = lastRun(server, 'occupancy')
    expect(call?.query.get('period')).toBe('last_30_days')
    expect(call?.query.get('compare')).toBe('previous_period')
    expect(call?.query.get('property_ids[]')).toBeNull()
  })

  it('keeps the period in the address and drops the drill-in when another report is chosen', async () => {
    renderReports('/reports?report=owner_profit_and_loss&drill=own_1&period=this_year')

    await screen.findByRole('button', { name: 'All owners' })
    await userEvent.click(screen.getByRole('button', { name: 'Housekeeping and maintenance performance' }))

    await screen.findByRole('figure', { name: 'Tasks by how they ended' })
    expect(address().get('report')).toBe('housekeeping')
    expect(address().get('period')).toBe('this_year')
    expect(address().get('drill')).toBeNull()
  })
})
