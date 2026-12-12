import { describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { SuggestListingDialog, SuggestListingNotice } from '@/components/inbox/SuggestListing'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import { alternativesFixture, stayFixture } from '@/test/inboxToolsFixtures'

/**
 * "Suggest another listing": the account's other listings free for the
 * guest's dates, each with its price and Airbnb link, and a suggestion the
 * person puts into the reply. Nothing reaches the guest from the dialog.
 */
function renderDialog({ stay = stayFixture(), canSend = true } = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
    'GET conversations/con_1/alternatives': { body: { data: alternativesFixture() } },
  })
  const onInsert = vi.fn()
  const onClose = vi.fn()
  renderWithProviders(
    <SuggestListingDialog conversationId="con_1" stay={stay} onInsert={canSend ? onInsert : null} onClose={onClose} />,
  )

  return { server, onInsert, onClose }
}

describe('SuggestListingDialog', () => {
  it('looks up the guest’s dates and lists what is free, with price and link', async () => {
    const { server } = renderDialog()

    const results = await screen.findByRole('list', { name: 'Listings free for these dates' })
    const call = server.callsTo('GET', 'conversations/con_1/alternatives')[0]
    expect(call?.query.get('check_in')).toBe('2027-06-10')
    expect(call?.query.get('check_out')).toBe('2027-06-14')
    expect(call?.query.get('guests')).toBe('2')

    expect(within(results).getByText('Garden Loft')).toBeInTheDocument()
    expect(results).toHaveTextContent('€640.00 for 4 nights · €150.00 a night')
    expect(within(results).getByRole('link', { name: 'Airbnb listing' })).toHaveAttribute(
      'href',
      'https://www.airbnb.com/rooms/87654321?check_in=2027-06-10&check_out=2027-06-14&adults=2',
    )
    expect(screen.getByText(/Airbnb or another channel may show the guest a different total/)).toBeInTheDocument()
  })

  it('puts the suggestion into the reply and sends nothing', async () => {
    const user = userEvent.setup()
    const { server, onInsert, onClose } = renderDialog()

    await user.click(await screen.findByRole('button', { name: 'Insert suggestion' }))

    expect(onInsert).toHaveBeenCalledWith('Garden Loft is available. The total for 4 nights comes to about EUR 640.')
    expect(onClose).toHaveBeenCalled()
    expect(server.calls.filter((call) => call.method !== 'GET')).toHaveLength(0)
  })

  it('leaves the price out when asked', async () => {
    const user = userEvent.setup()
    const { onInsert } = renderDialog()

    await user.click(await screen.findByRole('switch', { name: 'Mention the price' }))
    await user.click(screen.getByRole('button', { name: 'Insert suggestion' }))

    expect(onInsert).toHaveBeenCalledWith('Garden Loft is available.')
  })

  it('searches again for the dates the person picks', async () => {
    const user = userEvent.setup()
    const { server } = renderDialog()
    await screen.findByRole('list', { name: 'Listings free for these dates' })

    fireEvent.change(screen.getByLabelText('Check-out'), { target: { value: '2027-06-17' } })
    await user.clear(screen.getByLabelText('Guests'))
    await user.type(screen.getByLabelText('Guests'), '4')
    await user.click(screen.getByRole('button', { name: 'Find listings' }))

    await waitFor(() => expect(server.callsTo('GET', 'conversations/con_1/alternatives')).toHaveLength(2))
    const second = server.callsTo('GET', 'conversations/con_1/alternatives')[1]
    expect(second?.query.get('check_out')).toBe('2027-06-17')
    expect(second?.query.get('guests')).toBe('4')
  })

  it('asks for dates when the conversation has none, and looks nothing up', () => {
    const { server } = renderDialog({ stay: stayFixture({ stay: null }) })

    expect(screen.getByText(/This conversation has no dates yet/)).toBeInTheDocument()
    expect(server.callsTo('GET', 'conversations/con_1/alternatives')).toHaveLength(0)
  })

  it('offers only copying to someone who cannot write to the guest', async () => {
    renderDialog({ canSend: false })

    expect(await screen.findByRole('button', { name: 'Copy' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Insert suggestion' })).not.toBeInTheDocument()
  })
})

describe('SuggestListingNotice', () => {
  it('says the listing is taken for the dates and opens the search', async () => {
    const user = userEvent.setup()
    const onOpen = vi.fn()
    stubApi({ 'GET auth/me': { body: session() } })
    renderWithProviders(
      <SuggestListingNotice
        stay={stayFixture({ requested: { checked: true, available: false, reasons: ['Another booking holds these nights.'], listing_id: 'lst_1' } })}
        onOpen={onOpen}
      />,
    )

    expect(screen.getByRole('status')).toHaveTextContent('Harbour House is not available for')
    expect(screen.getByText('Another booking holds these nights.')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Suggest another listing' }))
    expect(onOpen).toHaveBeenCalled()
  })
})
