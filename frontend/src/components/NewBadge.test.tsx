import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { SessionUser } from '@/api/types'
import { AppLayout } from '@/components/AppLayout'
import { NewBadge } from '@/components/NewBadge'
import { SuggestListingButton } from '@/components/inbox/SuggestListing'
import { LogChangeRequest } from '@/components/changeRequests/LogChangeRequest'
import { ViewAsCleaner } from '@/components/turnovers/host/ViewAsCleaner'
import { TurnoversTabs } from '@/pages/turnovers/TurnoversTabs'
import { isFresh, NEW_FOR_DAYS, resetSeenFeatures } from '@/lib/newFeatures'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi, type StubbedCall } from '@/test/server'

/**
 * The "New" labels.
 *
 * What matters: a label shows only within its days and only to somebody who
 * has not put it away; using the control it sits on, or its own ×, puts it
 * away at once and tells the account (only that one key, since the server
 * adds it to the rest); and a label put away on another device stays away.
 */

// pinned-nav reached people on 2026-12-10.
const DURING = new Date('2026-12-13T10:00:00')
const AFTER = new Date(Date.parse('2026-12-10T00:00:00') + NEW_FOR_DAYS * 86_400_000 + 60_000)

function userWho(seen: string[]): SessionUser {
  return { ...session().user, display: { date_style: 'medium', clock: '24h', pinned_nav: [], seen_features: seen } }
}

function renderBadge(ui: React.ReactElement, seen: string[] = []) {
  const server = stubApi({
    'GET auth/me': { body: session({ user: userWho(seen) }) },
    'PATCH auth/profile': (call: StubbedCall) => {
      const added = (call.body as { display: { seen_features: string[] } }).display.seen_features

      return { body: { data: userWho([...seen, ...added]) } }
    },
  })

  renderWithProviders(ui)

  return server
}

function sent(server: ReturnType<typeof stubApi>): unknown[] {
  return server.callsTo('PATCH', 'auth/profile').map((call) => call.body)
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(DURING)
  resetSeenFeatures()
})

afterEach(() => {
  vi.useRealTimers()
  resetSeenFeatures()
})

describe('New labels', () => {
  it('lasts its days and no longer', () => {
    expect(isFresh('pinned-nav', DURING.getTime())).toBe(true)
    expect(isFresh('pinned-nav', AFTER.getTime())).toBe(false)
    expect(isFresh('pinned-nav', Date.parse('2026-12-09T12:00:00'))).toBe(false)
  })

  it('shows beside a feature that is new to this person', async () => {
    renderBadge(<h2>Pinned <NewBadge feature="pinned-nav" /></h2>)

    expect(await screen.findByText('New')).toBeInTheDocument()
  })

  it('is not shown once its days are over', async () => {
    vi.setSystemTime(AFTER)
    renderBadge(
      <>
        <p>Loaded</p>
        <NewBadge feature="pinned-nav" />
      </>,
    )

    await screen.findByText('Loaded')
    await waitFor(() => expect(document.querySelector('.new-badge')).toBeNull())
  })

  it('stays away when it was put away on another device', async () => {
    const server = renderBadge(<NewBadge feature="pinned-nav" />, ['pinned-nav'])

    await waitFor(() => expect(server.callsTo('GET', 'auth/me')).toHaveLength(1))
    expect(screen.queryByText('New')).toBeNull()
  })

  it('goes away the first time the control it sits on is used, and tells the account', async () => {
    const user = userEvent.setup()
    const server = renderBadge(
      <button type="button">
        Pinned <NewBadge feature="pinned-nav" />
      </button>,
    )

    await screen.findByText('New')
    // Inside a control it carries no × of its own.
    expect(screen.queryByRole('button', { name: /Hide the New label/ })).toBeNull()

    await user.click(screen.getByRole('button', { name: /Pinned/ }))

    expect(screen.queryByText('New')).toBeNull()
    await waitFor(() => expect(sent(server)).toEqual([{ display: { seen_features: ['pinned-nav'] } }]))
  })

  it('can be put away with its own × where it is not on a control', async () => {
    const user = userEvent.setup()
    const server = renderBadge(
      <h2>
        Pricing <NewBadge feature="pricing-redesign" />
      </h2>,
    )

    await user.click(await screen.findByRole('button', { name: 'Hide the New label on The new Pricing page' }))

    expect(screen.queryByText('New')).toBeNull()
    await waitFor(() => expect(sent(server)).toEqual([{ display: { seen_features: ['pricing-redesign'] } }]))
  })

  it('stays away in this browser even when the account could not be told', async () => {
    const user = userEvent.setup()
    const server = renderBadge(
      <h2>
        Pricing <NewBadge feature="pricing-redesign" />
      </h2>,
    )
    server.on('PATCH auth/profile', { status: 500, body: { message: 'Server Error' } })

    await user.click(await screen.findByRole('button', { name: /Hide the New label/ }))
    await waitFor(() => expect(sent(server)).toHaveLength(1))

    expect(screen.queryByText('New')).toBeNull()
    expect(document.querySelector('[role="status"]')?.textContent ?? '').not.toMatch(/could not/i)
  })

  it('marks the Pricing page New in the sidebar until it is opened', async () => {
    const user = userEvent.setup()
    const server = stubApi({
      'GET auth/me': { body: session({ permissions: ['revenue.view', 'calendar.view'], user: userWho([]) }) },
      'PATCH auth/profile': { body: { data: userWho(['pricing-redesign']) } },
    })
    renderWithProviders(
      <AppLayout>
        <p>content</p>
      </AppLayout>,
    )

    // The label is part of the link's name, so a screen reader hears it too.
    const link = await screen.findByRole('link', { name: /^Pricing\s*New$/ })
    await user.click(link)

    expect(screen.getByRole('link', { name: 'Pricing' })).toBeInTheDocument()
    await waitFor(() => expect(sent(server)).toEqual([{ display: { seen_features: ['pricing-redesign'] } }]))
  })

  it('marks the new dashboard in the sidebar until it is opened', async () => {
    const user = userEvent.setup()
    const server = stubApi({
      'GET auth/me': { body: session({ permissions: ['calendar.view'], user: userWho(['pinned-nav']) }) },
      'PATCH auth/profile': { body: { data: userWho(['pinned-nav', 'dashboard-redesign']) } },
    })
    renderWithProviders(
      <AppLayout>
        <p>content</p>
      </AppLayout>,
      { route: '/calendar' },
    )

    await user.click(await screen.findByRole('link', { name: /^Dashboard\s*New$/ }))

    expect(screen.getByRole('link', { name: 'Dashboard' })).toBeInTheDocument()
    await waitFor(() => expect(sent(server)).toEqual([{ display: { seen_features: ['dashboard-redesign'] } }]))
  })

  it('marks "Suggest listing" in the composer until it is first used', async () => {
    const user = userEvent.setup()
    const opened = vi.fn()
    const server = renderBadge(<SuggestListingButton onOpen={opened} />)

    await user.click(await screen.findByRole('button', { name: /^Suggest listing\s*New$/ }))

    expect(opened).toHaveBeenCalledOnce()
    expect(screen.getByRole('button', { name: 'Suggest listing' })).toBeInTheDocument()
    await waitFor(() => expect(sent(server)).toEqual([{ display: { seen_features: ['inbox-suggest-listing'] } }]))
  })

  it('marks Turnovers in the sidebar until it is opened', async () => {
    const user = userEvent.setup()
    const seen = ['pinned-nav', 'dashboard-redesign']
    const server = stubApi({
      'GET auth/me': { body: session({ permissions: ['tasks.view', 'calendar.view'], user: userWho(seen) }) },
      'PATCH auth/profile': { body: { data: userWho([...seen, 'turnovers-platform']) } },
    })
    renderWithProviders(
      <AppLayout>
        <p>content</p>
      </AppLayout>,
      { route: '/calendar' },
    )

    await user.click(await screen.findByRole('link', { name: /^Turnovers\s*New$/ }))

    expect(screen.getByRole('link', { name: 'Turnovers' })).toBeInTheDocument()
    await waitFor(() => expect(sent(server)).toEqual([{ display: { seen_features: ['turnovers-platform'] } }]))
  })

  it('marks the Cleaners tab on Turnovers until it is opened', async () => {
    const user = userEvent.setup()
    const seen = ['pinned-nav']
    const server = stubApi({
      'GET auth/me': { body: session({ permissions: ['tasks.view', 'users.view', 'tasks.assign'], user: userWho(seen) }) },
      'PATCH auth/profile': { body: { data: userWho([...seen, 'cleaner-accounts']) } },
    })
    renderWithProviders(<TurnoversTabs />, { route: '/turnovers' })

    await user.click(await screen.findByRole('link', { name: /^Cleaners\s*New$/ }))

    expect(screen.getByRole('link', { name: 'Cleaners' })).toBeInTheDocument()
    await waitFor(() => expect(sent(server)).toEqual([{ display: { seen_features: ['cleaner-accounts'] } }]))
  })

  it('marks "View as cleaner" until it is first used', async () => {
    const user = userEvent.setup()
    const server = renderBadge(<ViewAsCleaner />)
    server.on('GET operations/cleaners/options', { body: { data: [] } })

    await user.click(await screen.findByText(/^View as cleaner$/))

    await waitFor(() => expect(sent(server)).toEqual([{ display: { seen_features: ['view-as-cleaner'] } }]))
  })

  it('marks "Log a change request" until it is first used', async () => {
    const user = userEvent.setup()
    const server = renderBadge(<LogChangeRequest reservationId="res_1" />)

    await user.click(await screen.findByRole('button', { name: /^Log a change request\s*New$/ }))

    await waitFor(() => expect(sent(server)).toEqual([{ display: { seen_features: ['change-requests'] } }]))
  })

  it('says how to pin a page until the first one is pinned', async () => {
    const user = userEvent.setup()
    const server = stubApi({
      'GET auth/me': { body: session({ permissions: ['calendar.view'], user: userWho([]) }) },
      'PATCH auth/profile': {
        body: { data: { ...userWho([]), display: { date_style: 'medium', clock: '24h', pinned_nav: ['/calendar'], seen_features: [] } } },
      },
    })
    renderWithProviders(
      <AppLayout>
        <p>content</p>
      </AppLayout>,
    )

    expect(await screen.findByText(/Keep the pages you use most at the top/)).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Pin Calendar' }))

    expect(screen.queryByText(/Keep the pages you use most at the top/)).toBeNull()
    await waitFor(() =>
      expect(sent(server)).toEqual(
        expect.arrayContaining([{ display: { pinned_nav: ['/calendar'] } }, { display: { seen_features: ['pinned-nav'] } }]),
      ),
    )
  })
})
