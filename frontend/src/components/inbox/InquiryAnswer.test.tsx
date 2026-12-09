import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InquiryAnswer } from '@/components/inbox/InquiryAnswer'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import type { InquiryAnswerState } from '@/api/types'

/**
 * Pre-approving an Airbnb inquiry or sending it a special offer: always
 * after a confirmation that says what cannot be undone. There is no decline.
 */
const OPEN: InquiryAnswerState = { sent: null, can_preapprove: true, can_offer: true, reason: null }

function renderAnswer(state: InquiryAnswerState = OPEN, canSend = true) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
    'POST reservations/res_1/inquiry-answer': { body: { data: { id: 'res_1' } } },
  })
  renderWithProviders(
    <InquiryAnswer reservationId="res_1" conversationId="con_1" state={state} currency="CAD" canSend={canSend} />,
  )

  return server
}

describe('InquiryAnswer', () => {
  it('pre-approves only after the confirmation', async () => {
    const user = userEvent.setup()
    const server = renderAnswer()

    await user.click(screen.getByRole('button', { name: 'Pre-approve' }))
    const dialog = await screen.findByRole('dialog', { name: 'Pre-approve this guest?' })
    expect(server.callsTo('POST', 'reservations/res_1/inquiry-answer')).toHaveLength(0)

    await user.click(within(dialog).getByRole('button', { name: 'Pre-approve' }))

    await waitFor(() =>
      expect(server.callsTo('POST', 'reservations/res_1/inquiry-answer')[0]?.body).toEqual({ type: 'preapproval', confirm: true }),
    )
  })

  it('sends a special offer as a whole number, warning that it cannot be withdrawn', async () => {
    const user = userEvent.setup()
    const server = renderAnswer()

    const send = screen.getByRole('button', { name: 'Send special offer' })
    expect(send).toBeDisabled()
    await user.type(screen.getByLabelText('Offer for the whole stay (CAD)'), '450.50')
    expect(send).toBeDisabled()
    await user.clear(screen.getByLabelText('Offer for the whole stay (CAD)'))
    await user.type(screen.getByLabelText('Offer for the whole stay (CAD)'), '450')
    await user.click(send)

    const dialog = await screen.findByRole('dialog', { name: 'Send this special offer?' })
    expect(dialog).toHaveTextContent('450 CAD')
    expect(dialog).toHaveTextContent('An offer cannot be withdrawn or changed once sent.')
    await user.click(within(dialog).getByRole('button', { name: 'Send special offer' }))

    await waitFor(() =>
      expect(server.callsTo('POST', 'reservations/res_1/inquiry-answer')[0]?.body).toEqual({
        type: 'special_offer',
        total_price: 450,
        confirm: true,
      }),
    )
  })

  it('sends nothing when the confirmation is cancelled', async () => {
    const user = userEvent.setup()
    const server = renderAnswer()

    await user.click(screen.getByRole('button', { name: 'Pre-approve' }))
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Cancel' }))

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(server.callsTo('POST', 'reservations/res_1/inquiry-answer')).toHaveLength(0)
  })

  it('says why an inquiry cannot be answered here, and offers nothing', () => {
    renderAnswer({ ...OPEN, can_preapprove: false, can_offer: false, reason: 'This inquiry did not come through Channex. Answer it on Airbnb.' })

    expect(screen.getByText('This inquiry did not come through Channex. Answer it on Airbnb.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Pre-approve' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Send special offer' })).not.toBeInTheDocument()
  })

  it('shows what was sent, and no second pre-approval', () => {
    renderAnswer({
      sent: { type: 'preapproval', answered_at: '2030-01-09T10:00:00+00:00', answered_by: 'Ana Ferreira' },
      can_preapprove: false,
      can_offer: true,
      reason: null,
    })

    expect(screen.getByText(/Pre-approved from Habitat by Ana Ferreira/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Pre-approve' })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Send special offer' })).toBeInTheDocument()
  })

  it('offers nothing to someone who may not message guests', () => {
    renderAnswer(OPEN, false)

    expect(screen.getByText('Answering an inquiry needs permission to message guests.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Pre-approve' })).not.toBeInTheDocument()
  })
})
