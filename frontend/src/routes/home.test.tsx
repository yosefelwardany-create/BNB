import { afterEach, describe, expect, it, vi } from 'vitest'
import { screen, within } from '@testing-library/react'
import { App } from '@/App'
import { session } from '@/test/fixtures'
import { homeDay, homeRoom } from '@/test/homeFixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'

/**
 * Which screen the front door opens on.
 *
 * Habitat Home is switched on for an account on the server. Until it is, or
 * where the server does not mention it, the dashboard is what it always was.
 */
function openAt(route: string, overrides: Parameters<typeof session>[0]) {
  stubApi({
    'GET auth/me': { body: session({ permissions: ['*'], ...overrides }) },
    'GET platform/organizations': { body: page([]) },
    'GET home/room': { body: { data: homeRoom() } },
    'GET home/today': { body: { data: homeDay() } },
    'POST home/visit': { body: { data: null } },
  })

  return renderWithProviders(<App />, { route })
}

// Each screen is fetched when it is first opened, which on a busy machine takes longer than a second.
const LOADING = { timeout: 5_000 }
const atHome = () => screen.findByPlaceholderText('Ask Habitat or tell it what to do…', undefined, LOADING)
const atDashboard = () => screen.findByRole('heading', { level: 1, name: /^(Good|Hello|Dashboard)/ }, LOADING)

afterEach(() => vi.unstubAllGlobals())

describe('the homepage', () => {
  it('is Home where Home is on, with the dashboard a click away', async () => {
    openAt('/', { home: 'on' })

    expect(await atHome()).toBeInTheDocument()
    const nav = screen.getAllByRole('navigation')[0]!
    expect(within(nav).getByRole('link', { name: /^Home/ })).toHaveAttribute('href', '/')
    expect(within(nav).getByRole('link', { name: 'Dashboard' })).toHaveAttribute('href', '/dashboard')
  })

  it('stays the dashboard where Home is only available, and Home has its own address', async () => {
    openAt('/', { home: 'available' })

    expect(await atDashboard()).toBeInTheDocument()
    const nav = screen.getAllByRole('navigation')[0]!
    expect(within(nav).getByRole('link', { name: /^Home/ })).toHaveAttribute('href', '/home')
    expect(within(nav).getByRole('link', { name: 'Dashboard' })).toHaveAttribute('href', '/')
  })

  it.each(['on', 'available'] as const)('opens Home at its own address when it is %s', async (home) => {
    openAt('/home', { home })

    expect(await atHome()).toBeInTheDocument()
  })

  it.each([['off', 'off' as const], ['not mentioned', undefined]])('is the dashboard, with no sign of Home, when Home is %s', async (_, home) => {
    openAt('/home', { home })

    expect(await atDashboard()).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: /^Home/ })).not.toBeInTheDocument()
  })

  it('always opens the dashboard at the dashboard’s address', async () => {
    openAt('/dashboard', { home: 'on' })

    expect(await atDashboard()).toBeInTheDocument()
  })
})
