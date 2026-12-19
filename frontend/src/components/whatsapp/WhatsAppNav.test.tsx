import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import type { SessionUser } from '@/api/types'
import { AppLayout } from '@/components/AppLayout'
import { resetSeenFeatures } from '@/lib/newFeatures'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import { connectedWhatsApp, whatsappConnection } from '@/test/whatsappFixtures'

/**
 * The WhatsApp Inbox in the navigation (round 11): right after the Inbox, for
 * the same people, with the unread WhatsApp conversations on it while a
 * number is connected. The phone's drawer is this same navigation.
 */

type Routes = NonNullable<Parameters<typeof stubApi>[0]>

async function renderLayout(permissions: string[], routes: Routes = {}, user?: SessionUser) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions, ...(user !== undefined ? { user } : {}) }) },
    ...routes,
  })

  renderWithProviders(
    <AppLayout>
      <p>content</p>
    </AppLayout>,
  )

  await screen.findByText('Demo Hospitality Group', { selector: 'strong' })

  return server
}

describe('the WhatsApp Inbox link', () => {
  it('comes right after the Inbox, for whoever reads the inbox', async () => {
    await renderLayout(['messages.view'], { 'GET whatsapp/connection': { body: { data: whatsappConnection() } } })

    const links = screen.getAllByRole('link')
    const inbox = links.findIndex((link) => link.getAttribute('href') === '/inbox')
    const whatsapp = screen.getByRole('link', { name: 'WhatsApp Inbox' })

    expect(inbox).toBeGreaterThan(-1)
    expect(links[inbox + 1]).toBe(whatsapp)
    expect(whatsapp).toHaveAttribute('href', '/whatsapp')
  })

  it('is there for somebody who may only send', async () => {
    await renderLayout(['messages.send'], { 'GET whatsapp/connection': { body: { data: whatsappConnection() } } })

    expect(screen.getByRole('link', { name: 'WhatsApp Inbox' })).toBeInTheDocument()
  })

  it('is not there for somebody who cannot read the inbox, and asks nothing about WhatsApp', async () => {
    const server = await renderLayout(['reservations.view'])

    expect(screen.queryByRole('link', { name: /WhatsApp Inbox/ })).not.toBeInTheDocument()
    expect(server.callsTo('GET', 'whatsapp/connection')).toHaveLength(0)
  })

  it('shows how many WhatsApp conversations are unread while a number is connected', async () => {
    await renderLayout(['messages.view'], { 'GET whatsapp/connection': { body: { data: connectedWhatsApp({ unread: 3 }) } } })

    expect(await screen.findByLabelText('3 unread WhatsApp conversation(s)')).toHaveTextContent('3')
    expect(screen.getByRole('link', { name: /^WhatsApp Inbox/ })).toHaveAttribute('href', '/whatsapp')
  })

  it('shows no count with nothing unread, or nothing connected', async () => {
    const server = await renderLayout(['messages.view'], {
      'GET whatsapp/connection': { body: { data: connectedWhatsApp({ unread: 0 }) } },
    })

    await vi.waitFor(() => expect(server.callsTo('GET', 'whatsapp/connection')).toHaveLength(1))
    expect(screen.queryByLabelText(/unread WhatsApp conversation/)).not.toBeInTheDocument()
  })

  it('shows no count from a number that is not connected', async () => {
    const server = await renderLayout(['messages.view'], {
      'GET whatsapp/connection': { body: { data: whatsappConnection({ unread: 4 }) } },
    })

    await vi.waitFor(() => expect(server.callsTo('GET', 'whatsapp/connection')).toHaveLength(1))
    expect(screen.queryByLabelText(/unread WhatsApp conversation/)).not.toBeInTheDocument()
  })
})

describe('the new WhatsApp Inbox', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date('2026-12-19T10:00:00'))
    resetSeenFeatures()
  })

  afterEach(() => {
    vi.useRealTimers()
    resetSeenFeatures()
  })

  it('is marked new in the navigation until it is opened', async () => {
    // Everything else already put away, so the one label is this one.
    const seen = ['pinned-nav', 'dashboard-redesign', 'turnovers-platform']
    const user: SessionUser = {
      ...session().user,
      display: { date_style: 'medium', clock: '24h', pinned_nav: [], seen_features: seen },
    }
    await renderLayout(['messages.view'], { 'GET whatsapp/connection': { body: { data: whatsappConnection() } } }, user)

    expect(await screen.findByRole('link', { name: /^WhatsApp Inbox\s*New$/ })).toHaveAttribute('href', '/whatsapp')
  })
})
