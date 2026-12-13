import { describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import { Route, Routes } from 'react-router-dom'
import { AppLayout } from '@/components/AppLayout'
import { HomeRoute } from '@/components/turnovers/HomeRoute'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * Where a cleaner finds Today's turnovers: in the sidebar, and as the page
 * they land on. Everyone else keeps the dashboard.
 */

// The cleaner role: their own turnovers, nothing else.
const CLEANER = ['tasks.view_own', 'tasks.update', 'tasks.complete']

async function renderLayout(permissions: string[]) {
  stubApi({ 'GET auth/me': { body: session({ permissions }) } })

  renderWithProviders(
    <AppLayout>
      <p>content</p>
    </AppLayout>,
  )

  await screen.findByText('Demo Hospitality Group', { selector: 'strong' })
}

function renderHome(permissions: string[]) {
  stubApi({ 'GET auth/me': { body: session({ permissions }) } })

  renderWithProviders(
    <Routes>
      <Route path="/" element={<HomeRoute dashboard={<p>The dashboard</p>} />} />
      <Route path="/turnovers" element={<p>The turnovers</p>} />
    </Routes>,
  )
}

describe('Turnovers in the navigation', () => {
  it('is there for a cleaner, who sees only their own cleans', async () => {
    await renderLayout(CLEANER)

    expect(screen.getByRole('link', { name: 'Turnovers' })).toHaveAttribute('href', '/turnovers')
    // The whole board is not theirs.
    expect(screen.queryByRole('link', { name: 'Operations' })).not.toBeInTheDocument()
  })

  it('gives a cleaner Turnovers and their own account, and nothing else', async () => {
    await renderLayout(CLEANER)

    const nav = screen.getByRole('link', { name: 'Turnovers' }).closest('nav') as HTMLElement
    const links = Array.from(nav.querySelectorAll('a')).map((link) => link.getAttribute('href'))

    expect(links).toEqual(['/turnovers', '/settings'])
    expect(screen.getByRole('link', { name: 'Your account' })).toHaveAttribute('href', '/settings')
    for (const name of ['Dashboard', 'Calendar', 'Reservations', 'Inbox', 'Properties', 'Team']) {
      expect(screen.queryByRole('link', { name })).not.toBeInTheDocument()
    }
    expect(screen.getByRole('button', { name: 'Sign out' })).toBeInTheDocument()
  })

  it('is there for staff who see every task', async () => {
    await renderLayout(['tasks.view', 'reservations.view'])

    expect(screen.getByRole('link', { name: 'Turnovers' })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Operations' })).toBeInTheDocument()
  })

  it('is not there for someone with no task work', async () => {
    await renderLayout(['reservations.view', 'payments.view'])

    expect(screen.queryByRole('link', { name: 'Turnovers' })).not.toBeInTheDocument()
  })
})

describe('Where a cleaner lands', () => {
  it('sends a cleaner from the dashboard to their turnovers', async () => {
    renderHome(CLEANER)

    expect(await screen.findByText('The turnovers')).toBeInTheDocument()
    expect(screen.queryByText('The dashboard')).not.toBeInTheDocument()
  })

  it('leaves the dashboard to everyone whose work is on it', async () => {
    renderHome(['tasks.view_own', 'reservations.view'])

    expect(await screen.findByText('The dashboard')).toBeInTheDocument()
  })

  it('leaves the dashboard to an administrator', async () => {
    renderHome(['*'])

    expect(await screen.findByText('The dashboard')).toBeInTheDocument()
  })
})
