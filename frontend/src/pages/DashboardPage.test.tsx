import { describe, expect, it } from 'vitest'
import { screen, within } from '@testing-library/react'
import type { DashboardSummary } from '@/api/dashboard'
import { DashboardPage } from '@/pages/DashboardPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'

/**
 * The dashboard, action first: what to start, and each count somebody acts
 * on as a card that opens the very list behind it. A card this person may
 * not see is not drawn; one about something the account does not use is not
 * drawn either; and zero reads as good news, in words.
 */
function summary(overrides: Partial<DashboardSummary> = {}): DashboardSummary {
  return {
    today: '2030-03-10',
    tomorrow: '2030-03-11',
    timezone: 'Europe/Lisbon',
    stays: { arrivals_today: 3, arrivals_tomorrow: 1, departures_today: 2, departures_tomorrow: 0, in_house: 5 },
    held_drafts: { waiting: 2 },
    learning: {
      waiting: 4,
      may_decide: true,
      properties: [
        { id: 'prp_1', name: 'Alfama Terrace', waiting: 3 },
        { id: 'prp_2', name: 'Baixa Loft', waiting: 1 },
      ],
    },
    reviews: { awaiting_response: 1 },
    channels: { connections: 2, accounts_in_error: 0, listings_failing: 1, listings_behind: 3 },
    occupancy: {
      next_7: { nights_sold: 10, nights_available: 14, occupancy_rate: 71.4 },
      next_30: { nights_sold: 30, nights_available: 60, occupancy_rate: 50 },
    },
    pricing: { suggest_only: 1, properties: [{ id: 'prp_1', name: 'Alfama Terrace' }] },
    ...overrides,
  }
}

const NOBODY: DashboardSummary = summary({
  stays: { arrivals_today: 0, arrivals_tomorrow: 0, departures_today: 0, departures_tomorrow: 0, in_house: 0 },
  held_drafts: { waiting: 0 },
  learning: { waiting: 0, may_decide: true, properties: [] },
  reviews: { awaiting_response: 0 },
  channels: { connections: 0, accounts_in_error: 0, listings_failing: 0, listings_behind: 0 },
  occupancy: {
    next_7: { nights_sold: 0, nights_available: 0, occupancy_rate: 0 },
    next_30: { nights_sold: 0, nights_available: 0, occupancy_rate: 0 },
  },
  pricing: { suggest_only: 0, properties: [] },
})

function renderDashboard(
  permissions: string[],
  body: DashboardSummary | { status: number } = summary(),
  inbox = { awaiting_reply: 4, unread: 6 },
) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET dashboard/summary': 'status' in body ? { status: body.status, body: { message: 'Server error' } } : { body: { data: body } },
    'GET dashboard/locations': {
      body: {
        data: { temperature_unit: 'c', temperature_unit_source: 'account', weather_minutes: 20, locations: [], more: 0 },
        meta: { weather_source: { name: 'Open-Meteo', url: 'https://open-meteo.com/' } },
      },
    },
    'GET conversations/summary': {
      body: { data: { ...inbox, attention: 0, needs_help: 0, longest_wait_minutes: null } },
    },
    'GET conversations/attention': { body: { data: [] } },
    'GET reservations': { body: page([]) },
  })

  renderWithProviders(<DashboardPage />)

  return server
}

describe('the status cards', () => {
  it('puts each count somebody acts on in a card that opens the list behind it', async () => {
    renderDashboard(['*'])

    expect(await screen.findByRole('link', { name: '3 arriving today' })).toHaveAttribute(
      'href',
      '/reservations?arriving=2030-03-10',
    )
    expect(screen.getByRole('link', { name: '1 tomorrow' })).toHaveAttribute('href', '/reservations?arriving=2030-03-11')
    expect(screen.getByRole('link', { name: '2 leaving today' })).toHaveAttribute(
      'href',
      '/reservations?departing=2030-03-10',
    )
    expect(screen.getByText(/5 staying tonight/)).toBeInTheDocument()

    expect(await screen.findByRole('link', { name: '4 guests waiting for a reply' })).toHaveAttribute(
      'href',
      '/inbox?filter=awaiting_reply',
    )
    expect(screen.getByRole('link', { name: '6 unread' })).toHaveAttribute('href', '/inbox?filter=unread')
    expect(screen.getByRole('link', { name: /2 replies the agent held/ })).toHaveAttribute('href', '/inbox?filter=needs_help')

    expect(screen.getByRole('link', { name: '4 things the agents propose to learn' })).toHaveAttribute(
      'href',
      '/agent?property=prp_1&section=approvals',
    )
    expect(screen.getByRole('link', { name: 'Baixa Loft 1' })).toHaveAttribute('href', '/agent?property=prp_2&section=approvals')
    expect(screen.getByRole('link', { name: '1 reviews waiting for a reply' })).toHaveAttribute('href', '/reviews')
    expect(screen.getByRole('link', { name: '1 channel sync problems' })).toHaveAttribute('href', '/channels')
    expect(screen.getByText(/3 waiting to sync/)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: '71% booked over the next 7 nights' })).toHaveAttribute('href', '/revenue')
    expect(screen.getByText(/50% next 30 nights · 30 of 60 nights/)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /on Suggest only/ })).toHaveAttribute('href', '/pricing')

    // Problems are marked; the bots' hand-overs keep their own card beside.
    const waiting = screen.getByRole('article', { name: 'Waiting for a reply' })
    expect(waiting).toHaveClass('tile--urgent')
    expect(screen.getByRole('heading', { name: /Stopped by bots: needs staff now/ })).toBeInTheDocument()

    // And the line under the greeting says what today holds.
    expect(screen.getByText('3 arrivals and 2 departures today · 4 guests waiting for a reply.')).toBeInTheDocument()
  })

  it('says plainly when there is nothing to do, and leaves out what the account does not use', async () => {
    renderDashboard(['*'], NOBODY, { awaiting_reply: 0, unread: 0 })

    expect(await screen.findByText('Nobody arrives today or tomorrow')).toBeInTheDocument()
    expect(screen.getByText('Nobody leaves today or tomorrow')).toBeInTheDocument()
    expect(await screen.findByText('Every guest has an answer')).toBeInTheDocument()
    expect(screen.getByText('No draft is waiting')).toBeInTheDocument()
    expect(screen.getByText('Nothing waiting for approval')).toBeInTheDocument()
    expect(screen.getByText('Every review has a reply')).toBeInTheDocument()
    expect(screen.getByRole('article', { name: 'Arrivals' })).toHaveClass('tile--calm')

    // No channel connected, nothing on Suggest only, no nights to sell.
    expect(screen.queryByRole('heading', { name: 'Channel sync' })).not.toBeInTheDocument()
    expect(screen.queryByRole('heading', { name: 'Pricing suggestions' })).not.toBeInTheDocument()
    expect(screen.queryByRole('heading', { name: 'Occupancy' })).not.toBeInTheDocument()
  })

  it('shows only the cards this person may see, and asks for nothing else', async () => {
    const server = renderDashboard(
      ['reservations.view'],
      summary({ held_drafts: null, learning: null, reviews: null, channels: null, occupancy: null, pricing: null }),
    )

    expect(await screen.findByRole('link', { name: '3 arriving today' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Departures' })).toBeInTheDocument()

    for (const hidden of ['Waiting for a reply', 'Held drafts', 'Learning to approve', 'Reviews to answer', 'Channel sync', 'Occupancy']) {
      expect(screen.queryByRole('heading', { name: hidden })).not.toBeInTheDocument()
    }
    expect(screen.queryByRole('heading', { name: /Stopped by bots/ })).not.toBeInTheDocument()
    expect(server.callsTo('GET', 'conversations/summary')).toHaveLength(0)
    expect(server.callsTo('GET', 'conversations/attention')).toHaveLength(0)
  })

  it('keeps what it can show when the summary cannot be had', async () => {
    renderDashboard(['messages.view'], { status: 500 })

    expect(await screen.findByText(/Some status cards could not be loaded/)).toBeInTheDocument()
    expect(await screen.findByRole('link', { name: '4 guests waiting for a reply' })).toBeInTheDocument()
    expect(screen.queryByRole('heading', { name: 'Arrivals' })).not.toBeInTheDocument()
  })
})

describe('the quick actions', () => {
  it('offers each thing a person comes here to start, already in the right state', async () => {
    renderDashboard(['*'])

    const actions = await screen.findByRole('navigation', { name: 'Quick actions' })
    const link = (name: RegExp) => within(actions).getByRole('link', { name })

    expect(link(/^New reservation/)).toHaveAttribute('href', '/reservations?new=1')
    expect(link(/^Block dates/)).toHaveAttribute('href', '/calendar')
    expect(link(/^Pricing/)).toHaveAttribute('href', '/pricing')
    expect(link(/^Today's tasks/)).toHaveAttribute('href', '/operations')
    expect(link(/^Agents/)).toHaveAttribute('href', '/agent')
    expect(link(/^Reports/)).toHaveAttribute('href', '/reports')
    expect(link(/^Open inbox/)).toHaveAttribute('href', '/inbox?filter=awaiting_reply')
    // With how many guests are waiting there.
    expect(await within(actions).findByLabelText('4 waiting')).toHaveTextContent('4')
  })

  it('offers only what this person may do', async () => {
    renderDashboard(['messages.view', 'calendar.view'], summary({ stays: null }))

    const actions = await screen.findByRole('navigation', { name: 'Quick actions' })
    expect(within(actions).getAllByRole('link').map((element) => element.getAttribute('href'))).toEqual([
      '/inbox?filter=awaiting_reply',
    ])
  })

  it('reaches every action from the keyboard, in order', async () => {
    renderDashboard(['*'])

    const actions = await screen.findByRole('navigation', { name: 'Quick actions' })
    for (const element of within(actions).getAllByRole('link')) {
      // Links: in the tab order and opened with Enter, with nothing taken out.
      expect(element.tagName).toBe('A')
      expect(element).not.toHaveAttribute('tabindex', '-1')
    }
  })
})
