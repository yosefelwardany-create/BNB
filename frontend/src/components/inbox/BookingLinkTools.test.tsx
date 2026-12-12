import { afterEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { BookingLinkTools } from '@/components/inbox/BookingLinkTools'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import { currentToasts } from '@/lib/toast'
import { stayFixture } from '@/test/inboxToolsFixtures'

/**
 * The composer's "Booking link": the listing's Airbnb link copied, with the
 * guest's dates when Airbnb's link takes them, or put into the reply; a
 * listing without one says so and offers the field. Nothing is ever sent.
 */
function renderTools(stay = stayFixture()) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'properties.update'] }) },
    'PATCH listings/lst_1/airbnb-link': {
      body: {
        message: 'Airbnb booking link saved.',
        data: { ...stay.booking_link, url: 'https://www.airbnb.com/rooms/555', source: 'custom', custom_url: 'https://www.airbnb.com/rooms/555' },
      },
    },
  })
  const onInsert = vi.fn()
  renderWithProviders(<BookingLinkTools stay={stay} loading={false} onInsert={onInsert} />)

  return { server, onInsert }
}

function stubClipboard() {
  const writeText = vi.fn(() => Promise.resolve())
  Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } })

  return writeText
}

describe('BookingLinkTools', () => {
  const original = Object.getOwnPropertyDescriptor(navigator, 'clipboard')

  afterEach(() => {
    if (original !== undefined) Object.defineProperty(navigator, 'clipboard', original)
    else Reflect.deleteProperty(navigator, 'clipboard')
  })

  it('copies the link with the guest’s dates and says so', async () => {
    const user = userEvent.setup()
    const writeText = stubClipboard()
    renderTools()

    await user.click(screen.getByRole('button', { name: 'Booking link' }))
    expect(screen.getByText('derived')).toBeInTheDocument()
    expect(screen.getByRole('switch', { name: /With the guest’s dates/ })).toBeChecked()
    await user.click(screen.getByRole('button', { name: 'Copy link' }))

    expect(writeText).toHaveBeenCalledWith('https://www.airbnb.com/rooms/12345678?check_in=2027-06-10&check_out=2027-06-14&adults=2')
    await waitFor(() => expect(currentToasts().at(-1)?.title).toBe('Copied'))
  })

  it('copies the plain link once the dates are switched off', async () => {
    const user = userEvent.setup()
    const writeText = stubClipboard()
    renderTools()

    await user.click(screen.getByRole('button', { name: 'Booking link' }))
    await user.click(screen.getByRole('switch', { name: /With the guest’s dates/ }))
    await user.click(screen.getByRole('button', { name: 'Copy link' }))

    expect(writeText).toHaveBeenCalledWith('https://www.airbnb.com/rooms/12345678')
  })

  it('puts the link into the reply and sends nothing', async () => {
    const user = userEvent.setup()
    const { server, onInsert } = renderTools()

    await user.click(screen.getByRole('button', { name: 'Booking link' }))
    await user.click(screen.getByRole('button', { name: 'Insert into reply' }))

    expect(onInsert).toHaveBeenCalledWith('https://www.airbnb.com/rooms/12345678?check_in=2027-06-10&check_out=2027-06-14&adults=2')
    expect(server.calls.filter((call) => call.method !== 'GET')).toHaveLength(0)
    // The panel closes once the link is in the reply.
    expect(screen.queryByRole('group', { name: 'Booking link' })).not.toBeInTheDocument()
  })

  it('offers no dated link when the conversation has no dates', async () => {
    const user = userEvent.setup()
    renderTools(stayFixture({ stay: null, booking_link: { ...stayFixture().booking_link!, with_dates_url: null } }))

    await user.click(screen.getByRole('button', { name: 'Booking link' }))

    expect(screen.queryByRole('switch')).not.toBeInTheDocument()
    expect(screen.getByText('https://www.airbnb.com/rooms/12345678')).toBeInTheDocument()
  })

  it('says there is no link yet, and checks one before saving it', async () => {
    const user = userEvent.setup()
    const empty = stayFixture()
    const { server } = renderTools({
      ...empty,
      booking_link: { ...empty.booking_link!, url: null, source: null, derived_url: null, airbnb_listing_id: null, derived_from: null, with_dates_url: null },
    })

    await user.click(screen.getByRole('button', { name: 'Booking link' }))
    expect(screen.getByText('No Airbnb link yet — add one')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Add the Airbnb link' }))

    const field = screen.getByLabelText('Airbnb booking link')
    await user.type(field, 'http://example.com/rooms/1')
    await user.click(screen.getByRole('button', { name: 'Save link' }))
    expect(screen.getByText('Use the https:// address Airbnb gives you.')).toBeInTheDocument()
    expect(server.callsTo('PATCH', 'listings/lst_1/airbnb-link')).toHaveLength(0)

    await user.clear(field)
    await user.type(field, 'https://www.airbnb.com/rooms/555')
    await user.click(screen.getByRole('button', { name: 'Save link' }))

    await waitFor(() =>
      expect(server.callsTo('PATCH', 'listings/lst_1/airbnb-link')[0]?.body).toEqual({ airbnb_booking_url: 'https://www.airbnb.com/rooms/555' }),
    )
  })

  it('does not offer the field to someone who cannot change the property', async () => {
    const user = userEvent.setup()
    const empty = stayFixture()
    renderTools({
      ...empty,
      booking_link: { ...empty.booking_link!, url: null, source: null, can_edit: false, with_dates_url: null },
    })

    await user.click(screen.getByRole('button', { name: 'Booking link' }))

    expect(screen.getByText('No Airbnb link yet — add one')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Add the Airbnb link' })).not.toBeInTheDocument()
  })

  it('closes on Escape and gives the focus back', async () => {
    const user = userEvent.setup()
    renderTools()

    const button = screen.getByRole('button', { name: 'Booking link' })
    await user.click(button)
    await user.keyboard('{Escape}')

    expect(screen.queryByRole('group', { name: 'Booking link' })).not.toBeInTheDocument()
    expect(button).toHaveFocus()
  })
})
