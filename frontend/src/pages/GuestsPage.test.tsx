import { describe, expect, it } from 'vitest'
import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { GuestsPage } from '@/pages/GuestsPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import type { Guest } from '@/api/types'

/**
 * "Message guest" opens the guest's thread in Habitat's inbox; "Open on
 * Airbnb" goes to Airbnb's conversation, reservation or inbox, and says
 * which. Every name here is made up.
 */
function guest(overrides: Partial<Guest> = {}): Guest {
  return {
    id: 'gst_1',
    first_name: 'Rowan',
    last_name: null,
    display_name: 'Rowan',
    email: null,
    phone: null,
    country_code: null,
    language: null,
    stats: { reservations: 1, nights: 3, lifetime_value: null, first_stay_date: null, last_stay_date: null, is_returning: false },
    ...overrides,
  }
}

function renderGuests(rows: Guest[], permissions = ['guests.view', 'messages.view', 'messages.send']) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET guests': { body: page(rows) },
    'POST conversations': { status: 201, body: { data: { id: 'con_new' } } },
  })
  renderWithProviders(
    <Routes>
      <Route path="/guests" element={<GuestsPage />} />
      <Route path="/inbox" element={<div>The inbox</div>} />
    </Routes>,
    { route: '/guests' },
  )

  return server
}

describe('GuestsPage links', () => {
  it('opens the guest’s thread here and their reservation on Airbnb, saying which page it is', async () => {
    renderGuests([
      guest({
        conversation: {
          id: 'con_1',
          channel: 'airbnb',
          airbnb_link: {
            kind: 'reservation',
            url: 'https://www.airbnb.com/hosting/reservations/details/HMTEST1234',
            label: 'Airbnb reservation',
          },
        },
      }),
    ])

    const row = (await screen.findByText('Rowan')).closest('tr') as HTMLElement
    expect(within(row).getByRole('link', { name: /Message guest/ })).toHaveAttribute('href', '/inbox?conversation=con_1')
    const airbnb = within(row).getByRole('link', { name: 'Open on Airbnb: Airbnb reservation' })
    expect(airbnb).toHaveAttribute('href', 'https://www.airbnb.com/hosting/reservations/details/HMTEST1234')
    expect(airbnb).toHaveAttribute('target', '_blank')
    expect(airbnb).toHaveAttribute('rel', 'noopener noreferrer')
  })

  it('offers no Airbnb link for a guest who did not write through Airbnb', async () => {
    renderGuests([guest({ conversation: { id: 'con_2', channel: 'booking.com', airbnb_link: null } })])

    const row = (await screen.findByText('Rowan')).closest('tr') as HTMLElement
    expect(within(row).getByRole('link', { name: /Message guest/ })).toBeInTheDocument()
    expect(within(row).queryByRole('link', { name: /Open on Airbnb/ })).not.toBeInTheDocument()
  })

  it('opens a thread for a guest who has none, then shows it', async () => {
    const user = userEvent.setup()
    const server = renderGuests([guest({ conversation: null })])

    await user.click(await screen.findByRole('button', { name: /Message guest/ }))

    expect(await screen.findByText('The inbox')).toBeInTheDocument()
    expect(server.callsTo('POST', 'conversations')[0]?.body).toMatchObject({ guest_id: 'gst_1', participant_type: 'guest' })
  })

  it('shows nothing about messages to someone who may not read them', async () => {
    renderGuests([guest()], ['guests.view'])

    const row = (await screen.findByText('Rowan')).closest('tr') as HTMLElement
    expect(within(row).queryByRole('link', { name: /Message guest/ })).not.toBeInTheDocument()
    expect(within(row).queryByRole('button', { name: /Message guest/ })).not.toBeInTheDocument()
  })
})
