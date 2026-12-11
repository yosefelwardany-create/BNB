import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { SpecialOfferButton } from '@/components/inbox/SpecialOffer'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * The special offer, in the thread header's actions: a price for the whole
 * stay in the listing's currency, sent only from its dialog, which says first
 * that an offer cannot be withdrawn.
 */
function renderOffer() {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
    'POST reservations/res_1/inquiry-answer': { body: { data: { id: 'res_1' } } },
  })
  renderWithProviders(<SpecialOfferButton reservationId="res_1" conversationId="con_1" currency="CAD" />)

  return server
}

describe('SpecialOfferButton', () => {
  it('sends a whole number for the whole stay, after the warning, from its dialog', async () => {
    const user = userEvent.setup()
    const server = renderOffer()

    await user.click(screen.getByRole('button', { name: 'Send a special offer' }))
    const dialog = await screen.findByRole('dialog', { name: 'Send a special offer?' })
    expect(dialog).toHaveTextContent('An offer cannot be withdrawn or changed once sent.')

    const send = within(dialog).getByRole('button', { name: 'Send special offer' })
    const price = within(dialog).getByLabelText('Price for the whole stay (CAD)')
    expect(send).toBeDisabled()
    await user.type(price, '450.50')
    expect(send).toBeDisabled()
    await user.clear(price)
    await user.type(price, '450')
    expect(dialog).toHaveTextContent('for 450 CAD in all')
    expect(server.callsTo('POST', 'reservations/res_1/inquiry-answer')).toHaveLength(0)

    await user.click(send)

    await waitFor(() =>
      expect(server.callsTo('POST', 'reservations/res_1/inquiry-answer')[0]?.body).toEqual({
        type: 'special_offer',
        total_price: 450,
        confirm: true,
      }),
    )
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
  })

  it('sends nothing when the dialog is cancelled', async () => {
    const user = userEvent.setup()
    const server = renderOffer()

    await user.click(screen.getByRole('button', { name: 'Send a special offer' }))
    const dialog = await screen.findByRole('dialog')
    await user.type(within(dialog).getByLabelText('Price for the whole stay (CAD)'), '450')
    await user.click(within(dialog).getByRole('button', { name: 'Cancel' }))

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(server.callsTo('POST', 'reservations/res_1/inquiry-answer')).toHaveLength(0)
  })
})
