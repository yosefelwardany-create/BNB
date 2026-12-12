import { afterEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { AirbnbBookingLink } from '@/api/inboxTools'
import { ListingAirbnbLink } from '@/components/properties/ListingAirbnbLink'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import { currentToasts } from '@/lib/toast'

/**
 * The Airbnb link on a property's listings: anyone who sees the property
 * copies it; only someone who may change the property edits it.
 */
function link(overrides: Partial<AirbnbBookingLink> = {}): AirbnbBookingLink {
  return {
    listing_id: 'lst_1',
    url: 'https://www.airbnb.com/rooms/24680',
    source: 'custom',
    custom_url: 'https://www.airbnb.com/rooms/24680',
    derived_url: null,
    airbnb_listing_id: '24680',
    derived_from: null,
    with_dates_url: null,
    can_edit: false,
    ...overrides,
  }
}

function renderChip(value: AirbnbBookingLink) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['properties.view', 'properties.update'] }) },
    'PATCH listings/lst_1/airbnb-link': { body: { message: 'Airbnb booking link removed.', data: link({ url: null, source: null, custom_url: null }) } },
  })
  renderWithProviders(<ListingAirbnbLink listingId="lst_1" link={value} />)

  return server
}

describe('ListingAirbnbLink', () => {
  const original = Object.getOwnPropertyDescriptor(navigator, 'clipboard')

  afterEach(() => {
    if (original !== undefined) Object.defineProperty(navigator, 'clipboard', original)
    else Reflect.deleteProperty(navigator, 'clipboard')
  })

  it('copies the link for someone who can only view the property', async () => {
    const user = userEvent.setup()
    const writeText = vi.fn(() => Promise.resolve())
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } })
    renderChip(link())

    await user.click(screen.getByRole('button', { name: 'Copy the Airbnb booking link' }))

    expect(writeText).toHaveBeenCalledWith('https://www.airbnb.com/rooms/24680')
    await waitFor(() => expect(currentToasts().at(-1)?.title).toBe('Copied'))
    expect(screen.queryByRole('button', { name: 'Edit the Airbnb booking link' })).not.toBeInTheDocument()
  })

  it('labels a link worked out from the Airbnb listing id', () => {
    renderChip(link({ source: 'derived', custom_url: null, derived_url: 'https://www.airbnb.com/rooms/24680', derived_from: 'channel' }))

    expect(screen.getByText('derived')).toBeInTheDocument()
  })

  it('lets someone who may change the property remove the saved link', async () => {
    const user = userEvent.setup()
    const server = renderChip(link({ can_edit: true }))

    await user.click(screen.getByRole('button', { name: 'Edit the Airbnb booking link' }))
    await user.clear(screen.getByLabelText('Airbnb booking link'))
    await user.click(screen.getByRole('button', { name: 'Remove link' }))

    await waitFor(() => expect(server.callsTo('PATCH', 'listings/lst_1/airbnb-link')[0]?.body).toEqual({ airbnb_booking_url: null }))
  })

  it('says there is none yet, offering to add one only to someone who may', () => {
    renderChip(link({ url: null, source: null, custom_url: null, airbnb_listing_id: null, can_edit: true }))
    expect(screen.getByRole('button', { name: 'No Airbnb link yet — add one' })).toBeInTheDocument()
  })

  it('without the right to change it, only says there is none', () => {
    renderChip(link({ url: null, source: null, custom_url: null, airbnb_listing_id: null }))

    expect(screen.getByText('No Airbnb link yet')).toBeInTheDocument()
    expect(screen.queryByRole('button')).not.toBeInTheDocument()
  })
})
