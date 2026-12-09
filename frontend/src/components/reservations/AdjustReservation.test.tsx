import { afterEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AdjustReservation } from '@/components/reservations/AdjustReservation'
import {
  adjustmentOverview,
  alterationRequest,
  money,
  reservationAdjustment,
  reservationHistory,
  session,
} from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import type { AdjustmentOverview } from '@/api/types'

/**
 * "Adjust reservation": the booked nightly rate with its working and the
 * payout, a new price worked out as staff type, the adjustment saved, and the
 * guest told a change request is coming only after a person confirms the
 * text. Habitat cannot place the change on Airbnb, and says so.
 */
function renderAdjust(
  overview: AdjustmentOverview = adjustmentOverview(),
  permissions: string[] = ['reservations.view', 'reservations.update', 'messages.send'],
) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET reservations/res_1/adjustments': { body: { data: overview } },
    'GET reservations/res_1/revisions': { body: reservationHistory() },
    'GET reservations/res_1/alteration-requests': { body: { data: overview.alteration_requests } },
  })
  const onClose = vi.fn()
  renderWithProviders(<AdjustReservation reservationId="res_1" onClose={onClose} />)

  return { server, onClose }
}

afterEach(() => {
  vi.restoreAllMocks()
})

describe('AdjustReservation', () => {
  it('shows the booked nightly rate, how it was worked out and the Airbnb payout', async () => {
    renderAdjust()

    const dialog = await screen.findByRole('dialog', { name: 'Adjust reservation' })
    const booked = await within(dialog).findByRole('region', { name: 'Booked rate' })

    expect(within(booked).getByText('€150.00')).toBeInTheDocument()
    expect(within(booked).getByText('600.00 ÷ 4 nights = 150.00')).toBeInTheDocument()
    expect(within(booked).getByText('€510.00')).toBeInTheDocument()
    expect(within(dialog).getByText('Airbnb sends the change request to the guest; Habitat cannot place it for you.')).toBeInTheDocument()
  })

  it('works the new total, the difference and the nightly rate out as staff type, and saves what was asked', async () => {
    const { server } = renderAdjust()
    server.on('POST reservations/res_1/adjustments', { status: 201, body: { data: reservationAdjustment() } })

    const dialog = await screen.findByRole('dialog', { name: 'Adjust reservation' })
    const result = await within(dialog).findByLabelText('New price')

    // One more night at the booked rate.
    fireEvent.change(within(dialog).getByLabelText('Check out'), { target: { value: '2027-03-06' } })
    expect(within(result).getByText('€750.00')).toBeInTheDocument()
    expect(within(result).getByText('+€150.00')).toBeInTheDocument()
    expect(within(result).getByText('150.00 × 5 nights = 750.00')).toBeInTheDocument()

    // A new total instead: the nightly rate follows.
    await userEvent.click(within(dialog).getByRole('radio', { name: 'New total' }))
    await userEvent.type(within(dialog).getByLabelText('New total (EUR)'), '800')
    expect(within(result).getByText('€160.00')).toBeInTheDocument()
    expect(within(result).getByText('800.00 ÷ 5 nights = 160.00')).toBeInTheDocument()

    await userEvent.click(within(dialog).getByRole('button', { name: 'Save as proposed' }))

    expect(server.callsTo('POST', 'reservations/res_1/adjustments')[0]?.body).toEqual({
      check_in: '2027-03-01',
      check_out: '2027-03-06',
      guests: 2,
      total: '800',
      nightly_rate: null,
      note: null,
      status: 'proposed',
    })
    // Saving told nobody anything.
    expect(server.calls.filter((call) => call.path.endsWith('/notify'))).toHaveLength(0)
  })

  it('says why a price cannot be worked out and will not save it', async () => {
    renderAdjust()

    const dialog = await screen.findByRole('dialog', { name: 'Adjust reservation' })
    fireEvent.change(await within(dialog).findByLabelText('Check out'), { target: { value: '2027-03-01' } })

    expect(within(dialog).getByText('Check-out must be after check-in.')).toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: 'Save as proposed' })).toBeDisabled()
  })

  it('copies the numbers, opens the booking on Airbnb, and messages the guest only once the person confirms the text', async () => {
    const user = userEvent.setup()
    const { server } = renderAdjust(adjustmentOverview({ adjustments: [reservationAdjustment()] }))
    server.on('POST reservations/res_1/adjustments/adj_1/notify', { body: { data: reservationAdjustment({ status: 'guest_notified' }) } })
    const open = vi.spyOn(window, 'open').mockReturnValue(null)
    const writeText = vi.spyOn(navigator.clipboard, 'writeText').mockResolvedValue(undefined)

    await user.click(await screen.findByRole('button', { name: /Request change on Airbnb/ }))

    expect(open).toHaveBeenCalledWith('https://www.airbnb.com/hosting/reservations/details/HMFAKE7Q2X', '_blank', 'noopener,noreferrer')
    expect(writeText).toHaveBeenCalledWith(reservationAdjustment().copy_text)

    const confirm = await screen.findByRole('dialog', { name: 'Tell the guest a change request is coming' })
    expect(within(confirm).getByText(/Habitat cannot place it for you/)).toBeInTheDocument()
    // Nothing went yet.
    expect(server.callsTo('POST', 'reservations/res_1/adjustments/adj_1/notify')).toHaveLength(0)

    const text = within(confirm).getByLabelText('Message to the guest')
    await user.clear(text)
    await user.type(text, 'Hello Rowan, a change request for one more night is on its way.')
    await user.click(within(confirm).getByRole('button', { name: 'Send message to guest' }))

    expect(server.callsTo('POST', 'reservations/res_1/adjustments/adj_1/notify')[0]?.body).toEqual({
      body: 'Hello Rowan, a change request for one more night is on its way.',
      confirm: true,
    })
  })

  it('shows why the message could not be posted and keeps the dialog open', async () => {
    const { server } = renderAdjust(adjustmentOverview({ adjustments: [reservationAdjustment()] }))
    server.on('POST reservations/res_1/adjustments/adj_1/notify', { status: 422, body: { message: 'The message could not be posted: Thread is closed' } })

    await userEvent.click(await screen.findByRole('button', { name: 'Tell the guest…' }))
    const confirm = await screen.findByRole('dialog', { name: 'Tell the guest a change request is coming' })
    await userEvent.click(within(confirm).getByRole('button', { name: 'Send message to guest' }))

    expect(await within(confirm).findByRole('alert')).toHaveTextContent('Thread is closed')
  })

  it('for a channel that cannot take it, says sending is not supported and keeps the numbers to copy', async () => {
    renderAdjust(
      adjustmentOverview({
        channel: {
          ...adjustmentOverview().channel,
          source: 'hostex',
          booking_channel: 'airbnb',
          supported: false,
          notice: 'Sending a change request is not supported for this channel.',
          can_message_guest: false,
          message_unsupported_reason: 'Sending a change request is not supported for this channel.',
          can_resolve_alterations: false,
        },
        adjustments: [reservationAdjustment({ status: 'draft', status_label: 'Draft' })],
      }),
    )

    const dialog = await screen.findByRole('dialog', { name: 'Adjust reservation' })
    expect(await within(dialog).findByText('Sending a change request is not supported for this channel.')).toBeInTheDocument()
    expect(within(dialog).queryByRole('button', { name: /Request change on Airbnb/ })).not.toBeInTheDocument()
    expect(within(dialog).queryByRole('button', { name: 'Tell the guest…' })).not.toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: /Copy numbers/ })).toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: 'Save as draft' })).toBeInTheDocument()
  })

  it('records the guest’s answer on Airbnb without sending anything', async () => {
    const { server } = renderAdjust(adjustmentOverview({ adjustments: [reservationAdjustment({ status: 'guest_notified', status_label: 'Guest told' })] }))
    server.on('PATCH reservations/res_1/adjustments/adj_1', { body: { data: reservationAdjustment({ status: 'accepted' }) } })

    await userEvent.click(await screen.findByRole('button', { name: 'Guest accepted' }))

    expect(server.callsTo('PATCH', 'reservations/res_1/adjustments/adj_1')[0]?.body).toEqual({ status: 'accepted' })
  })

  it('shows the booking’s history with the rate used each time', async () => {
    renderAdjust()

    const history = await screen.findByRole('region', { name: 'History' })
    expect(await within(history).findByText('Booked on Airbnb, through Channex')).toBeInTheDocument()
    expect(within(history).getByText(/Rate used: The nightly prices Channex sent/)).toBeInTheDocument()
    expect(within(history).getByText(/Airbnb payout €510.00/)).toBeInTheDocument()
  })

  it('lets someone who may only look see the numbers but change nothing', async () => {
    renderAdjust(adjustmentOverview({ adjustments: [reservationAdjustment()] }), ['reservations.view'])

    const dialog = await screen.findByRole('dialog', { name: 'Adjust reservation' })
    await within(dialog).findByText('600.00 ÷ 4 nights = 150.00')
    expect(within(dialog).queryByRole('button', { name: 'Save as proposed' })).not.toBeInTheDocument()
    expect(within(dialog).queryByRole('button', { name: 'Tell the guest…' })).not.toBeInTheDocument()
    expect(within(dialog).queryByRole('button', { name: 'Withdraw' })).not.toBeInTheDocument()
  })

  it('shows a guest’s change request on the booking', async () => {
    renderAdjust(adjustmentOverview({ alteration_requests: [alterationRequest({ difference: money(30000) })] }))

    const dialog = await screen.findByRole('dialog', { name: 'Adjust reservation' })
    const card = await within(dialog).findByRole('region', { name: "Guest's change request" })
    expect(within(card).getByRole('button', { name: 'Accept' })).toBeInTheDocument()
  })
})
