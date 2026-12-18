import { describe, expect, it } from 'vitest'
import { configure, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { PricingPage } from '@/pages/PricingPage'
import type { PricingNight, PricingPropertyDetail } from '@/api/pricing'
import type {
  AssistantMessage,
  PricingSuggestion,
  PropertyInsight,
  SuggestionBatch,
  SuggestionRun,
} from '@/api/pricingAssistant'
import { currentToasts } from '@/lib/toast'
import { money, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi, type StubbedCall, type StubbedResponse } from '@/test/server'
import { describeBatchChange, describeChange, textBlocks } from './format'

/**
 * Manage > Pricing > Pricing bot.
 *
 * Driven through the Pricing page, the way it is reached: the chat, the
 * figures, the suggestions with Select all and Accept (which applies the
 * ticked ones and only those), Undo with the server's conflicts, and the
 * history of accepted batches. The prices underneath are read again after
 * every Accept and Undo.
 */

// Every test renders the whole Pricing page with the bot over it. Alone that
// takes about a second; in the full suite, with every file running at once,
// it can take several. The waits get room for that (each still ends as soon
// as what it waits for is there) and so does each test.
configure({ asyncUtilTimeout: 5_000 })
const ROOM = { timeout: 30_000 }

const HARBOUR = 'prop_1'
const MILL = 'prop_2'
const EVERYTHING = ['revenue.view', 'revenue.manage', 'calendar.update', 'listings.update']

function nth<T>(items: T[], index: number): T {
  const item = items[index]
  if (item === undefined) throw new Error(`Nothing at ${index}.`)
  return item
}

// ---------- The prices underneath ----------

function night(date: string): PricingNight {
  return {
    listing_id: 'lst_1',
    date,
    available: true,
    base: money(12000),
    adjustment_basis_points: 0,
    adjustment: money(0),
    strategies: [],
    floor: null,
    floor_applied: false,
    override: null,
    held: false,
    current: money(12000),
    final: money(12000),
    changes: false,
  }
}

function pricingDetail(): PricingPropertyDetail {
  return {
    property: { id: HARBOUR, name: 'Harbour Flat', currency: 'EUR', timezone: 'Europe/Lisbon' },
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
        last_minute_decay: { enabled: false, window_days: 14, steps_percent: [5, 5, 5, 10, 15, 20, 25, 30] },
      },
      activated_at: null,
      activated_by: null,
      last_run_at: null,
    },
    strategies: [],
    horizon_days: 180,
    listings: [{ id: 'lst_1', name: 'Harbour Flat', is_primary: true }],
    listing_id: 'lst_1',
    nights: ['2026-12-18', '2026-12-19', '2026-12-20'].map(night),
    notes: [],
    channels: [{ name: 'Channex', channel: 'channex', receives_rates: true }],
    can_manage: true,
  }
}

// ---------- The bot ----------

function suggestion(overrides: Partial<PricingSuggestion> = {}): PricingSuggestion {
  return {
    id: 'sug_1',
    property_id: HARBOUR,
    property_name: 'Harbour Flat',
    currency: 'EUR',
    kind: 'weekend_adjustment',
    title: 'Raise Fri 8 and Sat 9 Jan by 12%',
    reason: 'Your last 12 weekends booked 9 days earlier than weekdays, at 18% more a night.',
    dates: { from: '2027-01-08', to: '2027-01-09' },
    changes: [
      { type: 'nightly_price', date: '2027-01-08', from: 120, to: 134 },
      { type: 'nightly_price', date: '2027-01-09', from: 120, to: 134 },
    ],
    effect: { price_change_pct: 12, occupancy_change_pts: -2, revenue_change: 28, confidence: 'medium', basis: 'From 12 past weekends at this property.' },
    data_missing: null,
    priority: 1,
    ...overrides,
  }
}

const GAP = suggestion({
  id: 'sug_2',
  kind: 'gap_night',
  title: 'Cut the 2-night gap on 14 and 15 Jan by 20%',
  reason: 'Two nights sit between stays and no stay that short has booked here in 90 days.',
  dates: { from: '2027-01-14', to: '2027-01-15' },
  changes: [
    { type: 'nightly_price', date: '2027-01-14', from: 110, to: 88 },
    { type: 'nightly_price', date: '2027-01-15', from: 110, to: 88 },
    { type: 'min_stay', date: '2027-01-14', from: 3, to: 2 },
    { type: 'min_stay', date: '2027-01-15', from: null, to: 2 },
  ],
  effect: null,
  data_missing: 'No bookings from last January to compare with.',
  priority: 2,
})

const DECAY = suggestion({
  id: 'sug_3',
  property_id: MILL,
  property_name: 'Old Mill',
  kind: 'setting',
  title: 'Turn on last-minute decay',
  reason: 'Old Mill has 6 empty nights in the next 14 and books 3 days ahead on average.',
  dates: null,
  changes: [{ type: 'setting', key: 'last_minute_decay.enabled', label: 'Last-minute decay', from: false, to: true }],
  effect: { price_change_pct: null, occupancy_change_pts: null, revenue_change: null, confidence: 'low', basis: 'Only 3 past bookings.' },
  priority: 3,
})

const RUN: SuggestionRun = {
  run_id: 'run_1',
  generated_at: '2026-12-18T10:00:00Z',
  suggestions: [suggestion(), GAP, DECAY],
  notes: ['Seasonality not estimated: under a year of bookings.'],
}

function batch(overrides: Partial<SuggestionBatch> = {}): SuggestionBatch {
  return {
    id: 'bat_1',
    created_at: '2026-12-18T10:05:00Z',
    created_by: { id: 'usr_1', name: 'Ana Ferreira' },
    status: 'applied',
    undone_at: null,
    undone_by: null,
    summary: '3 changes on 2 properties',
    suggestions: [
      { id: 'sug_1', title: 'Raise Fri 8 and Sat 9 Jan by 12%', property_id: HARBOUR, property_name: 'Harbour Flat', kind: 'weekend_adjustment' },
      { id: 'sug_3', title: 'Turn on last-minute decay', property_id: MILL, property_name: 'Old Mill', kind: 'setting' },
    ],
    changes_count: 3,
    can_undo: true,
    undo_blocked_reason: null,
    ...overrides,
  }
}

const INSIGHTS: PropertyInsight[] = [
  {
    property_id: HARBOUR,
    property_name: 'Harbour Flat',
    currency: 'EUR',
    metrics: {
      occupancy_next_30: 0.64,
      occupancy_next_90: 0.41,
      occupancy_last_90: 0.72,
      adr_last_90: 128,
      revpar_last_90: 92.16,
      avg_lead_time_days: 21,
      avg_length_of_stay: 3.2,
      weekend_premium_observed: 0.18,
      gap_nights_next_60: 4,
    },
    data_notes: [],
  },
  {
    property_id: MILL,
    property_name: 'Old Mill',
    currency: 'EUR',
    metrics: {
      occupancy_next_30: 0.2,
      occupancy_next_90: null,
      occupancy_last_90: null,
      adr_last_90: null,
      revpar_last_90: null,
      avg_lead_time_days: null,
      avg_length_of_stay: null,
      weekend_premium_observed: null,
      gap_nights_next_60: null,
    },
    data_notes: ['Only 3 past bookings: seasonality not estimated.'],
  },
]

let said = 0

/** A question and the bot's answer, as the server saves them. */
function exchange(question: string, answer: string, reply: Partial<AssistantMessage> = {}): AssistantMessage[] {
  said += 1

  return [
    { id: `msg_${said}_q`, role: 'user', content: question, created_at: '2026-12-18T10:00:00Z', run_id: null, suggestions: null },
    { id: `msg_${said}_a`, role: 'assistant', content: answer, created_at: '2026-12-18T10:00:04Z', run_id: null, suggestions: null, ...reply },
  ]
}

type Routes = NonNullable<Parameters<typeof stubApi>[0]>

function stub(permissions: string[] = EVERYTHING, extra: Routes = {}) {
  const detail = pricingDetail()

  return stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET pricing/properties': {
      body: {
        data: [
          { id: HARBOUR, name: 'Harbour Flat', currency: 'EUR', timezone: 'Europe/Lisbon', mode: 'off', floor: null },
          { id: MILL, name: 'Old Mill', currency: 'EUR', timezone: 'Europe/Lisbon', mode: 'off', floor: null },
        ],
      },
    },
    [`GET pricing/properties/${HARBOUR}`]: { body: { data: detail } },
    [`GET pricing/properties/${HARBOUR}/changes`]: { body: { data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 } } },
    [`GET pricing/properties/${HARBOUR}/draft-preview`]: {
      body: { data: { nights: detail.nights, notes: [], floor: null, examples: {}, strategies: {} } },
    },
    'GET pricing/assistant/insights': (call: StubbedCall) => ({
      body: { data: INSIGHTS.filter((insight) => call.query.get('property_id') === null || insight.property_id === call.query.get('property_id')) },
    }),
    'GET pricing/assistant/chat': { body: { data: { messages: [] } } },
    'GET pricing/assistant/batches': { body: { data: [] } },
    'POST pricing/assistant/suggestions': { body: { data: RUN } },
    ...extra,
  })
}

/** The bot, as the Pricing page opens it from the address. */
async function openBot(scope = 'all') {
  renderWithProviders(<PricingPage />, { route: `/pricing?bot=${scope}` })

  return screen.findByRole('textbox', { name: 'Message the pricing bot' })
}

async function suggestionsShown() {
  await userEvent.click(await screen.findByRole('button', { name: 'Get suggestions' }))

  return screen.findByTestId('suggestion-sug_1')
}

/**
 * Settles once the session is in, for a test about what somebody without a
 * permission is not offered: the prices underneath (hidden behind the bot)
 * offer Save to whoever may manage pricing.
 */
async function signedIn() {
  await screen.findByRole('button', { name: 'Save', hidden: true })
}

/** The suggestion's row. */
function row(id: string): HTMLElement {
  return screen.getByTestId(`suggestion-${id}`)
}

describe('the pricing bot, reached from the Pricing page', ROOM, () => {
  it('opens from the Pricing bot tab for every property, and from a property for that one', async () => {
    const api = stub()
    renderWithProviders(<PricingPage />)

    await screen.findByRole('table', { name: 'Next 30 nights' })
    expect(screen.getByRole('tab', { name: /Prices/ })).toHaveAttribute('aria-selected', 'true')

    await userEvent.click(screen.getByRole('tab', { name: /Pricing bot/ }))
    expect(await screen.findByRole('combobox', { name: 'Ask about' })).toHaveValue('all')
    expect(screen.getByRole('tab', { name: /Pricing bot/ })).toHaveAttribute('aria-selected', 'true')
    await waitFor(() => expect(api.callsTo('GET', 'pricing/assistant/chat')).toHaveLength(1))
    expect(nth(api.callsTo('GET', 'pricing/assistant/chat'), 0).query.get('property_id')).toBeNull()

    // Back to the prices, which were never taken down.
    await userEvent.click(screen.getByRole('tab', { name: /Prices/ }))
    expect(screen.getByRole('table', { name: 'Next 30 nights' })).toBeVisible()

    await userEvent.click(screen.getByRole('button', { name: 'Ask the pricing bot about Harbour Flat' }))
    expect(await screen.findByRole('combobox', { name: 'Ask about' })).toHaveValue(HARBOUR)
    await waitFor(() => expect(api.callsTo('GET', 'pricing/assistant/chat').some((call) => call.query.get('property_id') === HARBOUR)).toBe(true))
    expect(screen.getByRole('button', { name: 'How is Harbour Flat doing?' })).toBeInTheDocument()

    // The scope can be changed in place.
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Ask about' }), MILL)
    await waitFor(() => expect(api.callsTo('GET', 'pricing/assistant/chat').some((call) => call.query.get('property_id') === MILL)).toBe(true))
    expect(await screen.findByRole('button', { name: 'How is Old Mill doing?' })).toBeInTheDocument()
  })

  it('falls back to every property when the address names one this person cannot see', async () => {
    const api = stub()
    renderWithProviders(<PricingPage />, { route: '/pricing?bot=prop_elsewhere' })

    expect(await screen.findByRole('combobox', { name: 'Ask about' })).toHaveValue('all')
    await waitFor(() => expect(api.callsTo('GET', 'pricing/assistant/chat')).toHaveLength(1))
    expect(api.calls.some((call) => call.query.get('property_id') === 'prop_elsewhere')).toBe(false)
  })
})

describe('chatting with the pricing bot', ROOM, () => {
  it('sends with Enter, keeps Shift+Enter as a new line, shows it thinking, and draws bullets as a list', async () => {
    let release: (answer: StubbedResponse) => void = () => {}
    const api = stub(EVERYTHING, {
      'POST pricing/assistant/chat': () =>
        new Promise<StubbedResponse>((resolve) => {
          release = resolve
        }),
    })
    const box = await openBot(HARBOUR)

    await userEvent.type(box, 'How is it doing?{Shift>}{Enter}{/Shift}And weekends')
    expect(box).toHaveValue('How is it doing?\nAnd weekends')
    expect(api.callsTo('POST', 'pricing/assistant/chat')).toHaveLength(0)

    await userEvent.type(box, '{Enter}')
    await waitFor(() => expect(api.callsTo('POST', 'pricing/assistant/chat')).toHaveLength(1))
    expect(nth(api.callsTo('POST', 'pricing/assistant/chat'), 0).body).toEqual({
      message: 'How is it doing?\nAnd weekends',
      property_id: HARBOUR,
    })

    // Sent at once, with the bot at work on it.
    const log = screen.getByRole('log', { name: 'Conversation with the pricing bot' })
    expect(box).toHaveValue('')
    expect(await within(log).findByText('Looking at your numbers')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Send' })).toBeDisabled()

    release({
      body: {
        data: {
          messages: exchange(
            'How is it doing?\nAnd weekends',
            'Harbour Flat is 64% booked for the next 30 nights.\nWeekends:\n- Fri 8 Jan is still open\n- Sat 9 Jan is still open',
          ),
        },
      },
    })

    expect(await within(log).findByText('Harbour Flat is 64% booked for the next 30 nights.', { exact: false })).toBeInTheDocument()
    await waitFor(() => expect(within(log).queryByText('Looking at your numbers')).not.toBeInTheDocument())
    const bullets = within(log).getAllByRole('listitem')
    expect(bullets.map((item) => item.textContent)).toEqual(['Fri 8 Jan is still open', 'Sat 9 Jan is still open'])
    // The question once, as the server saved it.
    expect(within(log).getAllByText('How is it doing?', { exact: false })).toHaveLength(1)
  })

  it('sends a quick question in one tap', async () => {
    const api = stub(EVERYTHING, {
      'POST pricing/assistant/chat': { body: { data: { messages: exchange('Any gap nights?', 'Two: 14 and 15 Jan at Harbour Flat.') } } },
    })
    await openBot()

    await userEvent.click(within(screen.getByRole('group', { name: 'Quick questions' })).getByRole('button', { name: 'Any gap nights?' }))

    await waitFor(() => expect(api.callsTo('POST', 'pricing/assistant/chat')).toHaveLength(1))
    expect(nth(api.callsTo('POST', 'pricing/assistant/chat'), 0).body).toEqual({ message: 'Any gap nights?', property_id: null })
    expect(await screen.findByText('Two: 14 and 15 Jan at Harbour Flat.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'How are my properties doing?' })).toBeInTheDocument()
  })

  it('puts a message that could not be sent back in the box', async () => {
    stub(EVERYTHING, { 'POST pricing/assistant/chat': { status: 503, body: { message: 'The bot is busy.' } } })
    const box = await openBot()

    await userEvent.type(box, 'Weekend prices?{Enter}')

    expect(await screen.findByRole('alert')).toHaveTextContent('Not sent: The bot is busy.')
    await waitFor(() => expect(box).toHaveValue('Weekend prices?'))
  })

  it('shows the saved thread, and clears it only once confirmed', async () => {
    const api = stub(EVERYTHING, {
      'GET pricing/assistant/chat': { body: { data: { messages: exchange('Weekend prices?', 'Weekends book 18% higher here.') } } },
      'DELETE pricing/assistant/chat': { body: { data: { messages: [] } } },
    })
    await openBot(HARBOUR)

    const log = screen.getByRole('log', { name: 'Conversation with the pricing bot' })
    expect(await within(log).findByText('Weekends book 18% higher here.')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Clear chat' }))
    const dialog = await screen.findByRole('alertdialog', { name: 'Clear this chat?' })
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }))
    expect(api.callsTo('DELETE', 'pricing/assistant/chat')).toHaveLength(0)
    expect(within(log).getByText('Weekends book 18% higher here.')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Clear chat' }))
    await userEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Clear chat' }))

    await waitFor(() => expect(api.callsTo('DELETE', 'pricing/assistant/chat')).toHaveLength(1))
    expect(nth(api.callsTo('DELETE', 'pricing/assistant/chat'), 0).query.get('property_id')).toBe(HARBOUR)
    await waitFor(() => expect(within(log).queryByText('Weekends book 18% higher here.')).not.toBeInTheDocument())
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument())
  })

  it('puts the suggestions a reply carries in the list, ready to accept from that run', async () => {
    const api = stub(EVERYTHING, {
      'POST pricing/assistant/chat': {
        body: {
          data: {
            messages: exchange('What should I change this month?', 'Two things are worth doing:\n- Raise the 8 and 9 Jan weekend\n- Fill the gap on 14 Jan', {
              run_id: 'run_chat',
              suggestions: [suggestion(), GAP],
            }),
          },
        },
      },
      'POST pricing/assistant/batches': { status: 201, body: { data: batch({ id: 'bat_chat' }) } },
    })
    await openBot()

    await userEvent.click(screen.getByRole('button', { name: 'What should I change this month?' }))

    const log = screen.getByRole('log', { name: 'Conversation with the pricing bot' })
    expect(await within(log).findByText('2 suggestions')).toBeInTheDocument()
    expect(within(log).getByText('Raise Fri 8 and Sat 9 Jan by 12%')).toBeInTheDocument()

    // Already in the list beside the chat.
    expect(await screen.findByTestId('suggestion-sug_2')).toHaveTextContent('Cut the 2-night gap on 14 and 15 Jan by 20%')
    expect(screen.getByText(/From the chat/)).toBeInTheDocument()
    await userEvent.click(within(log).getByRole('button', { name: 'Show in the list' }))

    await userEvent.click(await screen.findByRole('checkbox', { name: 'Cut the 2-night gap on 14 and 15 Jan by 20%' }))
    await userEvent.click(screen.getByRole('button', { name: 'Accept' }))

    await waitFor(() => expect(api.callsTo('POST', 'pricing/assistant/batches')).toHaveLength(1))
    expect(nth(api.callsTo('POST', 'pricing/assistant/batches'), 0).body).toEqual({ run_id: 'run_chat', suggestion_ids: ['sug_2'] })
    expect(api.callsTo('POST', 'pricing/assistant/suggestions')).toHaveLength(0)
  })
})

describe('suggestions from an earlier chat', ROOM, () => {
  it('says they have expired, and offers fresh ones instead of Accept', async () => {
    const api = stub(EVERYTHING, {
      'GET pricing/assistant/chat': {
        body: {
          data: {
            messages: exchange('What should I change?', 'Raise the weekend.', {
              author: 'Pricing bot',
              run_id: 'run_old',
              run_expires_at: '2026-12-17T10:00:00Z',
              run_expired: true,
              suggestions: [suggestion()],
            }),
          },
        },
      },
    })
    await openBot()

    const log = screen.getByRole('log', { name: 'Conversation with the pricing bot' })
    expect(await within(log).findByText(/These have expired/)).toBeInTheDocument()
    await userEvent.click(within(log).getByRole('button', { name: 'Show them' }))

    // Read, not chosen: nothing to tick and no Accept.
    expect(await screen.findByTestId('suggestion-sug_1')).toHaveTextContent('Raise Fri 8 and Sat 9 Jan by 12%')
    expect(screen.getByText(/more than a day old/)).toBeInTheDocument()
    expect(screen.queryByRole('checkbox')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Accept' })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Get fresh suggestions' }))
    await waitFor(() => expect(api.callsTo('POST', 'pricing/assistant/suggestions')).toHaveLength(1))
    expect(await screen.findByRole('checkbox', { name: 'Turn on last-minute decay' })).toBeInTheDocument()
    expect(screen.queryByText(/more than a day old/)).not.toBeInTheDocument()
  })
})

describe('the figures the bot reasons from', ROOM, () => {
  it('shows the figures for each property, says what is missing, and asks about one property from its card', async () => {
    stub()
    await openBot()

    const harbour = await screen.findByTestId(`insight-${HARBOUR}`)
    for (const text of ['64%', '41%', '72%', '\u20ac128', '\u20ac92.16', '21 days', '3.2 nights', '+18%']) {
      expect(harbour).toHaveTextContent(text)
    }
    expect(within(harbour).getByText('Booked, next 30 nights')).toBeInTheDocument()
    expect(within(harbour).getByText('Gap nights, next 60 days').nextElementSibling).toHaveTextContent('4')

    const mill = screen.getByTestId(`insight-${MILL}`)
    expect(within(mill).getAllByText('No data')).toHaveLength(8)
    expect(within(mill).getByRole('list', { name: 'About these figures' })).toHaveTextContent('Only 3 past bookings: seasonality not estimated.')

    await userEvent.click(within(mill).getByRole('button', { name: 'Ask the bot about Old Mill' }))
    expect(await screen.findByRole('combobox', { name: 'Ask about' })).toHaveValue(MILL)
  })
})

describe('choosing and accepting suggestions', ROOM, () => {
  it('lists each suggestion with its reason, changes and expected effect, or says there is not enough data', async () => {
    const api = stub()
    await openBot()
    await suggestionsShown()

    expect(nth(api.callsTo('POST', 'pricing/assistant/suggestions'), 0).body).toEqual({ property_ids: null, horizon_days: 90 })
    expect(screen.getByText('Seasonality not estimated: under a year of bookings.')).toBeInTheDocument()

    const weekend = row('sug_1')
    expect(weekend).toHaveTextContent('Raise Fri 8 and Sat 9 Jan by 12%')
    expect(weekend).toHaveTextContent('Harbour Flat')
    expect(weekend).toHaveTextContent('Weekends')
    expect(weekend).toHaveTextContent('Your last 12 weekends booked 9 days earlier than weekdays, at 18% more a night.')
    expect(weekend).toHaveTextContent('Price +12%')
    expect(weekend).toHaveTextContent('Occupancy -2 pts')
    expect(weekend).toHaveTextContent('Revenue +\u20ac28')
    expect(weekend).toHaveTextContent('Medium confidence')
    expect(weekend).toHaveTextContent('From 12 past weekends at this property.')
    expect(within(weekend).getByRole('list', { name: 'What Accept changes: 2 changes' })).toHaveTextContent('Fri 8 Jan 2027: \u20ac120 to \u20ac134')

    // No estimate at all: said so, with what is missing. Long change lists fold.
    const gap = row('sug_2')
    expect(gap).toHaveTextContent('Not enough data to estimate')
    expect(gap).not.toHaveTextContent('confidence')
    expect(gap).toHaveTextContent('Missing data: No bookings from last January to compare with.')
    const changes = within(gap).getByRole('list', { name: 'What Accept changes: 4 changes' })
    expect(within(changes).getAllByRole('listitem')).toHaveLength(3)
    await userEvent.click(within(gap).getByRole('button', { name: 'Show all 4 changes' }))
    expect(within(changes).getAllByRole('listitem')).toHaveLength(4)
    expect(changes).toHaveTextContent('Thu 14 Jan 2027, minimum stay: 3 nights to 2 nights')
    expect(changes).toHaveTextContent('Fri 15 Jan 2027, minimum stay: None to 2 nights')

    // An estimate with no figures in it is not enough data either, and keeps its confidence and basis.
    const decay = row('sug_3')
    expect(decay).toHaveTextContent('Not enough data to estimate')
    expect(decay).toHaveTextContent('Low confidence')
    expect(decay).toHaveTextContent('Only 3 past bookings.')
    expect(decay).toHaveTextContent('Last-minute decay: Off to On')
    expect(decay).toHaveTextContent('Old Mill')

    // The reason can be folded away (it is, on a phone).
    const why = within(weekend).getByRole('button', { name: 'Why' })
    expect(why).toHaveAttribute('aria-expanded', 'false')
    await userEvent.click(why)
    expect(within(weekend).getByRole('button', { name: 'Hide why' })).toHaveAttribute('aria-expanded', 'true')
  })

  it('looks as far ahead as asked, for the property in scope', async () => {
    const api = stub()
    await openBot(MILL)

    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Look ahead' }), '30')
    await userEvent.click(screen.getByRole('button', { name: 'Get suggestions' }))

    await waitFor(() => expect(api.callsTo('POST', 'pricing/assistant/suggestions')).toHaveLength(1))
    expect(nth(api.callsTo('POST', 'pricing/assistant/suggestions'), 0).body).toEqual({ property_ids: [MILL], horizon_days: 30 })
  })

  it('selects all, some or none, and Accept sends nothing while none is chosen', async () => {
    const api = stub()
    await openBot()
    await suggestionsShown()

    const all = await screen.findByRole('checkbox', { name: 'Select all' })
    const accept = screen.getByRole('button', { name: 'Accept' })
    expect(all).not.toBeChecked()
    expect(screen.getByText('0 of 3 selected')).toBeInTheDocument()
    expect(accept).toBeDisabled()
    await userEvent.click(accept)
    expect(api.callsTo('POST', 'pricing/assistant/batches')).toHaveLength(0)

    await userEvent.click(all)
    for (const id of ['sug_1', 'sug_2', 'sug_3']) expect(within(row(id)).getByRole('checkbox')).toBeChecked()
    expect(all).toBeChecked()
    expect(screen.getByText('3 of 3 selected')).toBeInTheDocument()
    expect(accept).toBeEnabled()

    // One taken out: some, not all.
    await userEvent.click(screen.getByRole('checkbox', { name: 'Cut the 2-night gap on 14 and 15 Jan by 20%' }))
    expect(all).toBePartiallyChecked()
    expect(screen.getByText('2 of 3 selected')).toBeInTheDocument()

    // Select all again from there takes in the rest; once more clears.
    await userEvent.click(all)
    expect(screen.getByText('3 of 3 selected')).toBeInTheDocument()
    await userEvent.click(all)
    expect(screen.getByText('0 of 3 selected')).toBeInTheDocument()
    expect(accept).toBeDisabled()

    // The title chooses too.
    await userEvent.click(screen.getByText('Turn on last-minute decay'))
    expect(within(row('sug_3')).getByRole('checkbox')).toBeChecked()
    expect(screen.getByText('1 selected')).toBeInTheDocument()
  })

  it('applies the chosen suggestions and only those, locks them, and reads the prices again', async () => {
    const api = stub(EVERYTHING, {
      'POST pricing/assistant/batches': { status: 201, body: { data: batch() } },
    })
    await openBot()
    await suggestionsShown()
    const reads = api.callsTo('GET', `pricing/properties/${HARBOUR}`).length

    await userEvent.click(await screen.findByRole('checkbox', { name: 'Raise Fri 8 and Sat 9 Jan by 12%' }))
    await userEvent.click(screen.getByRole('checkbox', { name: 'Turn on last-minute decay' }))
    await userEvent.click(screen.getByRole('button', { name: 'Accept' }))

    await waitFor(() => expect(api.callsTo('POST', 'pricing/assistant/batches')).toHaveLength(1))
    expect(nth(api.callsTo('POST', 'pricing/assistant/batches'), 0).body).toEqual({ run_id: 'run_1', suggestion_ids: ['sug_1', 'sug_3'] })

    const notice = await screen.findByText(/Applied\./)
    expect(notice.closest('.notice')).toHaveTextContent('2 suggestions: 3 changes on 2 properties.')

    // Applied rows cannot be chosen again; the other one still can.
    for (const id of ['sug_1', 'sug_3']) {
      expect(within(row(id)).queryByRole('checkbox')).not.toBeInTheDocument()
      expect(within(row(id)).getByText('Applied')).toBeInTheDocument()
    }
    expect(within(row('sug_2')).getByRole('checkbox')).not.toBeChecked()
    expect(screen.getByText('0 of 1 selected')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('checkbox', { name: 'Select all' }))
    expect(within(row('sug_2')).getByRole('checkbox')).toBeChecked()

    // The nights, the preview and the bot's figures and history are asked for again.
    await waitFor(() => expect(api.callsTo('GET', `pricing/properties/${HARBOUR}`).length).toBeGreaterThan(reads))
    await waitFor(() => expect(api.callsTo('GET', 'pricing/assistant/batches').length).toBeGreaterThan(1))
    await waitFor(() => expect(api.callsTo('GET', `pricing/properties/${HARBOUR}/draft-preview`).length).toBeGreaterThan(1))
  })

  it('applies nothing when prices moved since, says what moved, and works the list out again', async () => {
    const api = stub(EVERYTHING, {
      'POST pricing/assistant/batches': {
        status: 409,
        body: { message: 'Prices changed since these suggestions were made.', conflicts: ['Harbour Flat, Fri 8 Jan: now \u20ac150, not \u20ac120.'], can_force: false },
      },
    })
    await openBot()
    await suggestionsShown()

    await userEvent.click(await screen.findByRole('checkbox', { name: 'Raise Fri 8 and Sat 9 Jan by 12%' }))
    await userEvent.click(screen.getByRole('button', { name: 'Accept' }))

    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('Prices changed since these suggestions were made. Nothing was applied.')
    expect(alert).toHaveTextContent('Harbour Flat, Fri 8 Jan: now \u20ac150, not \u20ac120.')
    // Still chosen, still choosable: nothing was applied.
    expect(screen.getByRole('checkbox', { name: 'Raise Fri 8 and Sat 9 Jan by 12%' })).toBeChecked()

    await userEvent.click(within(alert).getByRole('button', { name: 'Refresh suggestions' }))
    await waitFor(() => expect(api.callsTo('POST', 'pricing/assistant/suggestions')).toHaveLength(2))
    await waitFor(() => expect(screen.queryByRole('alert')).not.toBeInTheDocument())
  })

  it('offers fresh suggestions when the run has expired', async () => {
    const api = stub(EVERYTHING, {
      'POST pricing/assistant/batches': { status: 422, body: { message: 'These suggestions have expired.', errors: { run_id: ['These suggestions have expired.'] } } },
    })
    await openBot()
    await suggestionsShown()

    await userEvent.click(await screen.findByRole('checkbox', { name: 'Turn on last-minute decay' }))
    await userEvent.click(screen.getByRole('button', { name: 'Accept' }))

    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('Nothing was applied: These suggestions have expired.')
    await userEvent.click(within(alert).getByRole('button', { name: 'Get fresh suggestions' }))
    await waitFor(() => expect(api.callsTo('POST', 'pricing/assistant/suggestions')).toHaveLength(2))
  })

  it('shows suggestions but offers nothing to accept without permission to change prices', async () => {
    // Pricing managed, the calendar's prices not.
    stub(['revenue.view', 'revenue.manage'])
    await openBot()
    await signedIn()
    await suggestionsShown()

    expect(screen.getByText('You can read these suggestions. Accepting them needs permission to change calendar prices.')).toBeInTheDocument()
    expect(screen.queryByRole('checkbox')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Accept' })).not.toBeInTheDocument()
  })
})

describe('what this person may accept', ROOM, () => {
  it('offers no suggested setting without the pricing settings permission, and accepts the rest', async () => {
    const api = stub(['revenue.view', 'calendar.update', 'listings.update'], {
      'POST pricing/assistant/batches': { status: 201, body: { data: batch() } },
    })
    await openBot()
    await suggestionsShown()

    // Nights can be chosen; the setting is shown, with why it cannot be.
    expect(await screen.findByRole('checkbox', { name: 'Raise Fri 8 and Sat 9 Jan by 12%' })).toBeInTheDocument()
    expect(within(row('sug_3')).queryByRole('checkbox')).not.toBeInTheDocument()
    expect(row('sug_3')).toHaveTextContent('Accepting a setting needs permission to manage pricing settings.')

    await userEvent.click(screen.getByRole('checkbox', { name: 'Select all' }))
    expect(screen.getByText('2 of 2 selected')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Accept' }))

    await waitFor(() => expect(api.callsTo('POST', 'pricing/assistant/batches')).toHaveLength(1))
    expect(nth(api.callsTo('POST', 'pricing/assistant/batches'), 0).body).toEqual({ run_id: 'run_1', suggestion_ids: ['sug_1', 'sug_2'] })
  })

  it('says what the server refused in its own words, and applies nothing', async () => {
    stub(EVERYTHING, {
      'POST pricing/assistant/batches': { status: 403, body: { message: 'You may not change prices on Old Mill.' } },
    })
    await openBot()
    await suggestionsShown()

    await userEvent.click(await screen.findByRole('checkbox', { name: 'Turn on last-minute decay' }))
    await userEvent.click(screen.getByRole('button', { name: 'Accept' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Nothing was applied: You may not change prices on Old Mill.')
    expect(screen.getByRole('checkbox', { name: 'Turn on last-minute decay' })).toBeChecked()
  })
})

describe('undoing an accepted batch', ROOM, () => {
  it('undoes from the notice after Accept, frees the suggestions and reads the prices again', async () => {
    let history: SuggestionBatch[] = []
    const api = stub(EVERYTHING, {
      'GET pricing/assistant/batches': () => ({ body: { data: history } }),
      'POST pricing/assistant/batches': () => {
        history = [batch()]
        return { status: 201, body: { data: batch() } }
      },
      'POST pricing/assistant/batches/bat_1/undo': () => {
        history = [batch({ status: 'undone', undone_at: '2026-12-18T10:09:00Z', undone_by: { id: 'usr_1', name: 'Ana Ferreira' }, can_undo: false })]
        return { body: { data: nth(history, 0) } }
      },
    })
    await openBot()
    await suggestionsShown()
    const before = api.callsTo('GET', `pricing/properties/${HARBOUR}`).length

    await userEvent.click(await screen.findByRole('checkbox', { name: 'Raise Fri 8 and Sat 9 Jan by 12%' }))
    await userEvent.click(screen.getByRole('checkbox', { name: 'Turn on last-minute decay' }))
    await userEvent.click(screen.getByRole('button', { name: 'Accept' }))

    const notice = (await screen.findByText(/Applied\./)).closest('.notice')
    if (!(notice instanceof HTMLElement)) throw new Error('No notice.')
    // What Accept read again is in before Undo is pressed.
    await waitFor(() => expect(api.callsTo('GET', 'pricing/assistant/batches').length).toBeGreaterThan(1))
    await waitFor(() => expect(api.callsTo('GET', `pricing/properties/${HARBOUR}`).length).toBeGreaterThan(before))
    const reads = api.callsTo('GET', `pricing/properties/${HARBOUR}`).length
    const lastToast = currentToasts().at(-1)?.id ?? 0

    await userEvent.click(within(notice).getByRole('button', { name: 'Undo' }))

    await waitFor(() => expect(api.callsTo('POST', 'pricing/assistant/batches/bat_1/undo')).toHaveLength(1))
    expect(nth(api.callsTo('POST', 'pricing/assistant/batches/bat_1/undo'), 0).body).toEqual({ force: false })
    expect(await screen.findByText('Undone. The prices and settings are back to what they were.')).toBeInTheDocument()
    await waitFor(() => expect(currentToasts().some((item) => item.id > lastToast && item.title === 'Undone')).toBe(true))

    // The suggestions can be chosen again, the prices are read again, and the history says so.
    expect(await within(row('sug_1')).findByRole('checkbox')).not.toBeChecked()
    expect(within(row('sug_3')).getByRole('checkbox')).toBeInTheDocument()
    await waitFor(() => expect(api.callsTo('GET', `pricing/properties/${HARBOUR}`).length).toBeGreaterThan(reads))
    const entry = screen.getByTestId('batch-bat_1')
    await waitFor(() => expect(within(entry).getByText('Undone')).toBeInTheDocument())
    expect(entry).toHaveTextContent('Undone by Ana Ferreira')
    expect(within(entry).queryByRole('button', { name: /Undo/ })).not.toBeInTheDocument()
  })

  it('lists the accepted batches with who, when, what and whether each can still be undone', async () => {
    stub(EVERYTHING, {
      'GET pricing/assistant/batches': {
        body: {
          data: [
            batch({ id: 'bat_3', summary: '2 changes on Harbour Flat', can_undo: false, undo_blocked_reason: 'A later batch changed the same nights. Undo that one first.' }),
            batch({
              id: 'bat_2',
              summary: '1 change on Old Mill',
              status: 'undone',
              undone_at: '2026-12-18T11:00:00Z',
              undone_by: { id: 'usr_2', name: 'Rui Costa' },
              can_undo: false,
              undo_blocked_reason: 'Already undone.',
              undo_forced: true,
              undo_notes: ['Thu 17 Dec was already over and kept its price.'],
            }),
            batch({
              changes: [
                { type: 'nightly_price', property_id: HARBOUR, property_name: 'Harbour Flat', date: '2027-01-08', key: null, label: null, from: 120, to: 134, currency: 'EUR' },
                { type: 'nightly_price', property_id: HARBOUR, property_name: 'Harbour Flat', date: '2027-01-09', key: null, label: null, from: 120, to: 134, currency: 'EUR' },
                { type: 'setting', property_id: MILL, property_name: 'Old Mill', date: null, key: 'last_minute_decay.enabled', label: 'Last-minute decay', from: false, to: true, currency: null },
              ],
            }),
          ],
        },
      },
    })
    await openBot()

    const list = await screen.findByRole('list', { name: 'Accepted batches' })
    const entries = within(list).getAllByRole('listitem').filter((item) => item.dataset.testid?.startsWith('batch-') === true)
    expect(entries.map((item) => item.dataset.testid)).toEqual(['batch-bat_3', 'batch-bat_2', 'batch-bat_1'])

    const first = screen.getByTestId('batch-bat_1')
    expect(await within(first).findByRole('button', { name: 'Undo: 3 changes on 2 properties' })).toBeEnabled()
    expect(first).toHaveTextContent('3 changes on 2 properties')
    expect(first).toHaveTextContent('Accepted by Ana Ferreira')
    expect(first).toHaveTextContent('Raise Fri 8 and Sat 9 Jan by 12%')
    expect(first).toHaveTextContent('Old Mill, setting')
    expect(within(first).getByText('Applied')).toBeInTheDocument()

    const blocked = screen.getByTestId('batch-bat_3')
    expect(blocked).toHaveTextContent('A later batch changed the same nights. Undo that one first.')
    expect(within(blocked).queryByRole('button', { name: /Undo/ })).not.toBeInTheDocument()

    const undone = screen.getByTestId('batch-bat_2')
    expect(undone).toHaveTextContent('Undone by Rui Costa')
    expect(undone).toHaveTextContent('It put back what was there over changes made by hand since.')
    expect(within(undone).getByRole('list', { name: 'About this undo' })).toHaveTextContent('Thu 17 Dec was already over and kept its price.')
    expect(undone).not.toHaveTextContent('Already undone.')
    expect(within(undone).queryByRole('button', { name: /Undo/ })).not.toBeInTheDocument()

    // What a batch changed, folded until asked for.
    await userEvent.click(within(first).getByRole('button', { name: 'What it changed (3)' }))
    const changes = within(first).getByRole('list', { name: 'What it changed' })
    expect(within(changes).getAllByRole('listitem')).toHaveLength(3)
    expect(changes).toHaveTextContent('Harbour Flat, Fri 8 Jan 2027: \u20ac120 to \u20ac134')
    expect(changes).toHaveTextContent('Old Mill, Last-minute decay: Off to On')
  })

  it('reads the history again when the batch was undone elsewhere first', async () => {
    let history = [batch()]
    const api = stub(EVERYTHING, {
      'GET pricing/assistant/batches': () => ({ body: { data: history } }),
      'POST pricing/assistant/batches/bat_1/undo': () => {
        history = [batch({ status: 'undone', can_undo: false, undone_at: '2026-12-18T10:09:00Z', undone_by: { id: 'usr_2', name: 'Rui Costa' } })]
        return { status: 422, body: { message: 'This batch is already undone.', errors: { batch: ['This batch is already undone.'] } } }
      },
    })
    await openBot()

    const entry = await screen.findByTestId('batch-bat_1')
    await userEvent.click(await within(entry).findByRole('button', { name: 'Undo: 3 changes on 2 properties' }))

    // Read again, the entry says who undid it; there is nothing left to undo.
    await waitFor(() => expect(api.callsTo('POST', 'pricing/assistant/batches/bat_1/undo')).toHaveLength(1))
    await waitFor(() => expect(api.callsTo('GET', 'pricing/assistant/batches').length).toBeGreaterThan(1))
    await waitFor(() => expect(within(screen.getByTestId('batch-bat_1')).getByText('Undone')).toBeInTheDocument())
    expect(screen.getByTestId('batch-bat_1')).toHaveTextContent('Undone by Rui Costa')
    expect(within(screen.getByTestId('batch-bat_1')).queryByRole('button', { name: /Undo/ })).not.toBeInTheDocument()
  })

  it('shows what changed by hand since, and undoes anyway only when asked', async () => {
    let tries = 0
    let history = [batch()]
    const api = stub(EVERYTHING, {
      'GET pricing/assistant/batches': () => ({ body: { data: history } }),
      'POST pricing/assistant/batches/bat_1/undo': (call) => {
        tries += 1
        if (!(call.body as { force: boolean }).force) {
          return {
            status: 409,
            body: {
              message: 'Some of these nights changed by hand since.',
              conflicts: ['Harbour Flat, Fri 8 Jan: \u20ac150 set by Rui Costa.'],
              can_force: true,
            },
          }
        }
        history = [batch({ status: 'undone', can_undo: false, undone_at: '2026-12-18T10:09:00Z', undone_by: { id: 'usr_1', name: 'Ana Ferreira' } })]
        return { body: { data: nth(history, 0) } }
      },
    })
    await openBot()

    const entry = await screen.findByTestId('batch-bat_1')
    await userEvent.click(await within(entry).findByRole('button', { name: 'Undo: 3 changes on 2 properties' }))

    const alert = await within(entry).findByRole('alert')
    expect(alert).toHaveTextContent('Some of these nights changed by hand since.')
    expect(alert).toHaveTextContent('Harbour Flat, Fri 8 Jan: \u20ac150 set by Rui Costa.')
    expect(tries).toBe(1)

    // Kept as it is: nothing more is sent.
    await userEvent.click(within(alert).getByRole('button', { name: 'Keep it as it is' }))
    expect(within(entry).queryByRole('alert')).not.toBeInTheDocument()
    expect(tries).toBe(1)

    await userEvent.click(within(entry).getByRole('button', { name: 'Undo: 3 changes on 2 properties' }))
    await userEvent.click(within(await within(entry).findByRole('alert')).getByRole('button', { name: 'Undo anyway' }))

    await waitFor(() => expect(api.callsTo('POST', 'pricing/assistant/batches/bat_1/undo')).toHaveLength(3))
    expect(api.callsTo('POST', 'pricing/assistant/batches/bat_1/undo').map((call) => call.body)).toEqual([
      { force: false },
      { force: false },
      { force: true },
    ])
    await waitFor(() => expect(within(entry).getByText('Undone')).toBeInTheDocument())
  })

  it('offers no Undo anyway when a later batch is in the way', async () => {
    stub(EVERYTHING, {
      'GET pricing/assistant/batches': { body: { data: [batch()] } },
      'POST pricing/assistant/batches/bat_1/undo': {
        status: 409,
        body: { message: 'A later batch changed the same nights.', conflicts: ['Batch of 18 Dec, 10:30.'], can_force: false },
      },
    })
    await openBot()

    const entry = await screen.findByTestId('batch-bat_1')
    await userEvent.click(await within(entry).findByRole('button', { name: 'Undo: 3 changes on 2 properties' }))

    const alert = await within(entry).findByRole('alert')
    expect(alert).toHaveTextContent('A later batch changed the same nights.')
    expect(alert).toHaveTextContent('Undo that one first.')
    expect(within(alert).queryByRole('button', { name: 'Undo anyway' })).not.toBeInTheDocument()
  })

  it('offers no Undo without permission to change prices', async () => {
    stub(['revenue.view', 'revenue.manage'], { 'GET pricing/assistant/batches': { body: { data: [batch()] } } })
    await openBot()
    await signedIn()

    const entry = await screen.findByTestId('batch-bat_1')
    expect(entry).toHaveTextContent('3 changes on 2 properties')
    expect(within(entry).queryByRole('button', { name: /Undo/ })).not.toBeInTheDocument()
  })
})

describe('what the bot writes', () => {
  it('keeps line breaks and makes lists of "- " and numbered lines', () => {
    expect(textBlocks('Two things:\n- Raise weekends\n- Fill the gap\n\nThen:\n1. Check again\n2) Tell me')).toEqual([
      { type: 'p', lines: ['Two things:'] },
      { type: 'ul', items: ['Raise weekends', 'Fill the gap'] },
      { type: 'p', lines: ['Then:'] },
      { type: 'ol', items: ['Check again', 'Tell me'] },
    ])
    expect(textBlocks('One line\nanother line')).toEqual([{ type: 'p', lines: ['One line', 'another line'] }])
    expect(textBlocks('  \n\n')).toEqual([])
  })

  it('says a minimum nightly price as an amount, and a batch change with its property', () => {
    expect(
      describeChange({ type: 'setting', key: 'minimum_nightly_rate', label: 'Minimum nightly price', from: null, to: 95 }, 'EUR'),
    ).toEqual({ what: 'Minimum nightly price', from: 'Not set', to: '\u20ac95' })
    expect(
      describeChange({ type: 'setting', key: 'strategies.gap_fill.enabled', label: 'Gap fill', from: false, to: true }, 'EUR'),
    ).toEqual({ what: 'Gap fill', from: 'Off', to: 'On' })
    expect(
      describeBatchChange({ type: 'min_stay', property_id: HARBOUR, property_name: 'Harbour Flat', date: '2027-01-14', key: null, label: null, from: 3, to: 2, currency: null }),
    ).toEqual({ what: 'Harbour Flat, Thu 14 Jan 2027, minimum stay', from: '3 nights', to: '2 nights' })
  })
})
