import { describe, expect, it } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import { CalendarPage } from '@/pages/CalendarPage'
import { DashboardPage } from '@/pages/DashboardPage'
import { ReservationsPage } from '@/pages/ReservationsPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'

/**
 * While a screen's first answer is on its way (a second or more today), it
 * draws the shape of what is coming rather than a spinner or nothing.
 */

const never = () => new Promise<never>(() => {})

function stubSignedIn(routes: Parameters<typeof stubApi>[0]) {
  return stubApi({
    'GET auth/me': { body: session({ permissions: ['*'] }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    ...routes,
  })
}

describe('first loads', () => {
  it('draws the reservations cards’ shape while they load', async () => {
    stubSignedIn({ 'GET reservations': never, 'GET listings': { body: page([]) } })

    renderWithProviders(<ReservationsPage />)

    expect(await screen.findByText('Loading…', { selector: '.res-skeleton .sr-only' })).toBeInTheDocument()
    expect(document.querySelectorAll('.res-skeleton__card').length).toBeGreaterThan(0)
    expect(screen.queryByRole('article')).not.toBeInTheDocument()
  })

  it('draws the reservations table’s shape while it loads, once the table is chosen', async () => {
    stubSignedIn({ 'GET reservations': never, 'GET listings': { body: page([]) } })

    renderWithProviders(<ReservationsPage />)
    fireEvent.click(await screen.findByRole('radio', { name: 'Table' }))

    expect(await screen.findByText('Loading…', { selector: '.skeleton-table .sr-only' })).toBeInTheDocument()
    expect(screen.queryByRole('table')).not.toBeInTheDocument()
  })

  it('draws the calendar grid’s shape while it loads', async () => {
    stubSignedIn({
      'GET calendar': never,
      'GET properties': { body: page([]) },
      'GET currencies': { body: { data: [], meta: { rates: [] } } },
    })

    renderWithProviders(<CalendarPage />)

    expect(await screen.findByText('Loading…', { selector: '.skeleton-grid .sr-only' })).toBeInTheDocument()
  })

  it('draws the dashboard’s figures and tables as shapes while they load', async () => {
    stubSignedIn({
      'GET reservations': never,
      'GET conversations/summary': never,
      'GET conversations/attention': never,
      'GET dashboard/summary': never,
      'GET dashboard/locations': never,
    })

    renderWithProviders(<DashboardPage />)

    // Each status card's figure is a shape rather than a dash.
    expect(await screen.findByRole('heading', { name: 'Arrivals' })).toBeInTheDocument()
    expect(document.querySelectorAll('.tile .skeleton--value').length).toBeGreaterThanOrEqual(3)
    expect(screen.queryByText('—')).not.toBeInTheDocument()
    expect(document.querySelectorAll('.skeleton-table').length).toBeGreaterThanOrEqual(2)
    // And the places strip holds its room while the weather is on its way.
    expect(await screen.findByLabelText('Local time and weather')).toHaveAttribute('aria-busy', 'true')
  })
})
