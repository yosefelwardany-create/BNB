import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AlterationRequests } from '@/components/reservations/AlterationRequests'
import { alterationRequest, money, session } from '@/test/fixtures'
import { habitatLateCheckOut, hostexGuestCount } from '@/test/changeRequestFixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import type { ChangeRequest } from '@/api/changeRequests'

/**
 * A request to change a booking, as a card in the thread and on the booking.
 *
 * Folded, one line and its buttons; opened, the stay and the money before and
 * after and whose figures they are. Every answer asks first. Where Habitat
 * cannot change the booking the card says so and offers "Mark as handled"
 * instead of an Accept that would do nothing. Nothing is answered
 * automatically.
 */
const EVERYTHING = ['reservations.view', 'reservations.update', 'messages.view', 'messages.send']

function renderRequests(requests: ChangeRequest[] = [alterationRequest()], permissions: string[] = EVERYTHING, variant: 'thread' | 'full' = 'thread') {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET reservations/res_1/alteration-requests': { body: { data: requests } },
  })
  renderWithProviders(
    <AlterationRequests
      reservationId="res_1"
      variant={variant}
      booking={{ check_in: '2027-03-01', check_out: '2027-03-05', guests: 2, currency: 'EUR' }}
    />,
  )

  return server
}

describe('a change request in the thread', () => {
  it('folds to one line: what changes, what it adds and the new payout', async () => {
    renderRequests()

    const card = await screen.findByRole('region', { name: "Guest's change request" })
    expect(within(card).getByText('Extension · +2 nights · +1 guest · adds €300.00 · new payout €810.00')).toBeInTheDocument()
    expect(within(card).getByRole('button', { name: 'Accept' })).toBeInTheDocument()
    expect(within(card).getByRole('button', { name: 'Decline' })).toBeInTheDocument()
    expect(within(card).getByRole('button', { name: /Details/ })).toHaveAttribute('aria-expanded', 'false')
    // The comparison waits behind Details.
    expect(within(card).queryByText('Payout')).not.toBeInTheDocument()
  })

  it('opens to the stay and the money before and after, and whose figures they are', async () => {
    renderRequests()

    const card = await screen.findByRole('region', { name: "Guest's change request" })
    await userEvent.click(within(card).getByRole('button', { name: /Details/ }))

    expect(within(card).getByText('Check-out').nextElementSibling).toHaveTextContent('5 Mar 2027, 11:00 → becomes 7 Mar 2027, 11:00')
    expect(within(card).getByText('Nights').nextElementSibling).toHaveTextContent('4 → becomes 6 · +2 nights')
    expect(within(card).getByText('Guests').nextElementSibling).toHaveTextContent('2 → becomes 3 · +1 guest')
    expect(within(card).getByText('Total').nextElementSibling).toHaveTextContent('€600.00 → becomes €900.00 · adds €300.00')
    expect(within(card).getByText('Payout').nextElementSibling).toHaveTextContent('not known → becomes €810.00')
    expect(within(card).getByText("Total: Airbnb's own figures, from the change request.")).toBeInTheDocument()
    expect(within(card).getByText(/Times on the property’s clock, Lisbon time/)).toBeInTheDocument()
    expect(within(card).getByText(/Answering here answers the guest on Airbnb/)).toBeInTheDocument()
  })

  it('says when the new price is Habitat’s estimate, not the channel’s', async () => {
    const estimated = alterationRequest()
    estimated.summary.total = {
      ...estimated.summary.total,
      source: 'estimated',
      basis: "Estimated by Habitat at the booked nightly rate, not the channel's figure. 150.00 × 6 nights = 900.00",
    }
    estimated.summary.payout = { current: null, requested: null, delta: null, direction: null, source: null, basis: null }
    renderRequests([estimated])

    const card = await screen.findByRole('region', { name: "Guest's change request" })
    expect(within(card).getByText('Extension · +2 nights · +1 guest · adds €300.00 (estimate) · new total €900.00')).toBeInTheDocument()
    await userEvent.click(within(card).getByRole('button', { name: /Details/ }))
    expect(within(card).getByText(/Estimated by Habitat at the booked nightly rate/)).toBeInTheDocument()
  })

  it('accepts on Airbnb only after the person confirms', async () => {
    const server = renderRequests()
    server.on('POST reservations/res_1/alteration-requests/alt_1/resolve', {
      body: {
        data: alterationRequest({
          status: 'accepted',
          is_pending: false,
          outcome: { state: 'waiting_for_channel', text: "Accepted on Airbnb by Quinn Staffer — waiting for Airbnb's updated booking.", turnover: null },
        }),
      },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Accept' }))
    const confirm = await screen.findByRole('dialog', { name: 'Accept the change request?' })
    expect(within(confirm).getByText(/Habitat shows it as applied once Airbnb’s updated booking arrives/)).toBeInTheDocument()
    expect(server.callsTo('POST', 'reservations/res_1/alteration-requests/alt_1/resolve')).toHaveLength(0)

    await userEvent.click(within(confirm).getByRole('button', { name: 'Accept on Airbnb' }))

    expect(server.callsTo('POST', 'reservations/res_1/alteration-requests/alt_1/resolve')[0]?.body).toEqual({
      decision: 'accept',
      confirm: true,
    })
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
  })

  it('declines after confirming, and cancelling sends nothing', async () => {
    const server = renderRequests()
    server.on('POST reservations/res_1/alteration-requests/alt_1/resolve', {
      body: { data: alterationRequest({ status: 'declined', is_pending: false, outcome: { state: 'declined', text: 'Declined on Airbnb.', turnover: null } }) },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Decline' }))
    await userEvent.click(within(await screen.findByRole('dialog', { name: 'Decline the change request?' })).getByRole('button', { name: 'Cancel' }))
    expect(server.callsTo('POST', 'reservations/res_1/alteration-requests/alt_1/resolve')).toHaveLength(0)

    await userEvent.click(screen.getByRole('button', { name: 'Decline' }))
    await userEvent.click(within(await screen.findByRole('dialog', { name: 'Decline the change request?' })).getByRole('button', { name: 'Decline change request' }))

    expect(server.callsTo('POST', 'reservations/res_1/alteration-requests/alt_1/resolve')[0]?.body).toEqual({
      decision: 'decline',
      confirm: true,
    })
  })

  it('shows Channex’s refusal and leaves the request waiting', async () => {
    const server = renderRequests()
    server.on('POST reservations/res_1/alteration-requests/alt_1/resolve', {
      status: 422,
      body: { message: 'Channex did not take the answer, so the request is still waiting: Alteration request expired' },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Accept' }))
    const confirm = await screen.findByRole('dialog', { name: 'Accept the change request?' })
    await userEvent.click(within(confirm).getByRole('button', { name: 'Accept on Airbnb' }))

    expect(await within(confirm).findByRole('alert')).toHaveTextContent('Alteration request expired')
    expect(screen.getByRole('button', { name: 'Accept' })).toBeInTheDocument()
  })

  it('offers no answer to somebody who may not message guests', async () => {
    renderRequests([alterationRequest()], ['reservations.view', 'reservations.update', 'messages.view'])

    const card = await screen.findByRole('region', { name: "Guest's change request" })
    expect(within(card).queryByRole('button', { name: 'Accept' })).not.toBeInTheDocument()
    await userEvent.click(within(card).getByRole('button', { name: /Details/ }))
    expect(within(card).getByText(/takes the permissions to change bookings and to message guests/)).toBeInTheDocument()
  })

  it('says plainly when only the channel can change the booking, and offers “Mark as handled”', async () => {
    const server = renderRequests([hostexGuestCount()])
    server.on('POST reservations/res_1/alteration-requests/alt_3/resolve', {
      body: { data: hostexGuestCount({ status: 'handled', is_pending: false, outcome: { state: 'handled', text: 'Marked as handled on the channel by Quinn Staffer. Nothing was changed from Habitat.', turnover: null } }) },
    })

    const card = await screen.findByRole('region', { name: "Guest's change request" })
    expect(within(card).queryByRole('button', { name: 'Accept' })).not.toBeInTheDocument()
    expect(within(card).getByText('Change it on Booking.com (through Hostex)')).toBeInTheDocument()

    await userEvent.click(within(card).getByRole('button', { name: /Details/ }))
    expect(within(card).getByText(/Habitat cannot change this booking on Booking.com \(through Hostex\)/)).toBeInTheDocument()

    await userEvent.click(within(card).getByRole('button', { name: 'Mark as handled' }))
    const confirm = await screen.findByRole('dialog', { name: 'Mark the change request as handled?' })
    expect(within(confirm).getByText(/Nothing is changed from Habitat/)).toBeInTheDocument()
    await userEvent.click(within(confirm).getByRole('button', { name: 'Mark as handled' }))

    expect(server.callsTo('POST', 'reservations/res_1/alteration-requests/alt_3/resolve')[0]?.body).toEqual({
      decision: 'handled',
      confirm: true,
    })
  })

  it('turns Accept off where the change collides with another booking here', async () => {
    const collides = habitatLateCheckOut()
    collides.conflicts = {
      ...collides.conflicts!,
      warnings: [],
      blocking: [
        {
          type: 'late_check_out',
          guest: 'Jordan',
          reservation_id: 'res_9',
          date: '2027-03-05',
          message: "Leaving at 13:00 runs past Jordan's check-in at 12:00 on Fri 5 Mar.",
        },
      ],
    }
    renderRequests([collides])

    const card = await screen.findByRole('region', { name: "Guest's change request" })
    expect(within(card).getByRole('button', { name: 'Accept' })).toBeDisabled()
    expect(within(card).getByText('Collides')).toBeInTheDocument()
    await userEvent.click(within(card).getByRole('button', { name: /Details/ }))
    expect(within(card).getByText('This change cannot be applied: it collides here.')).toBeInTheDocument()
    expect(within(card).getByText("Leaving at 13:00 runs past Jordan's check-in at 12:00 on Fri 5 Mar.")).toBeInTheDocument()
  })

  it('warns of a short turnover and names the cleaning it moves', async () => {
    const server = renderRequests([habitatLateCheckOut()])
    server.on('POST reservations/res_1/alteration-requests/alt_2/resolve', {
      body: { data: habitatLateCheckOut({ status: 'accepted', is_pending: false, outcome: { state: 'applied', text: 'Accepted by Quinn Staffer and applied to the booking.', turnover: null } }) },
    })

    const card = await screen.findByRole('region', { name: "Guest's change request" })
    expect(within(card).getByText('Late check-out · leaves 13:00')).toBeInTheDocument()
    expect(within(card).getByText('Tight turnover')).toBeInTheDocument()

    await userEvent.click(within(card).getByRole('button', { name: /Details/ }))
    expect(within(card).getByText(/1 h between guests; the clean needs 2 h — too short/)).toBeInTheDocument()
    expect(within(card).getByText(/T-0042.*Robin Cleaner.*Accepting reschedules it/)).toBeInTheDocument()
    expect(within(card).getByText('Our flight leaves late; could we keep the flat until one?')).toBeInTheDocument()

    await userEvent.click(within(card).getByRole('button', { name: 'Accept' }))
    const confirm = await screen.findByRole('dialog', { name: 'Accept the change request?' })
    expect(within(confirm).getByText(/The booking changes here to/)).toBeInTheDocument()
    await userEvent.click(within(confirm).getByRole('button', { name: 'Accept & apply' }))

    expect(server.callsTo('POST', 'reservations/res_1/alteration-requests/alt_2/resolve')[0]?.body).toEqual({ decision: 'accept', confirm: true })
  })

  it('shows nothing in a thread when nothing is waiting, nor a request from before go-live', async () => {
    const server = renderRequests([
      alterationRequest({ status: 'accepted', status_label: 'Accepted', is_pending: false }),
      alterationRequest({ id: 'alt_old', is_history: true }),
    ])

    await waitFor(() => expect(server.callsTo('GET', 'reservations/res_1/alteration-requests')).toHaveLength(1))
    expect(screen.queryByRole('region', { name: "Guest's change request" })).not.toBeInTheDocument()
  })

  it('keeps an acceptance in sight, without buttons, until Airbnb’s updated booking arrives', async () => {
    renderRequests([
      alterationRequest({
        status: 'accepted',
        status_label: 'Accepted',
        is_pending: false,
        decision: { ...alterationRequest().decision, route: 'none', can_accept: false, can_decline: false },
        outcome: { state: 'waiting_for_channel', text: "Accepted on Airbnb by Quinn Staffer — waiting for Airbnb's updated booking.", turnover: null },
      }),
    ])

    const card = await screen.findByRole('region', { name: "Guest's change request" })
    expect(within(card).getByText('Waiting for Airbnb')).toBeInTheDocument()
    expect(within(card).getByText("Accepted on Airbnb by Quinn Staffer — waiting for Airbnb's updated booking.")).toBeInTheDocument()
    expect(within(card).queryByRole('button', { name: 'Accept' })).not.toBeInTheDocument()
    expect(within(card).queryByText(/applied/i)).not.toBeInTheDocument()
  })

  it('leaves the thread alone when the requests cannot be read', async () => {
    const server = stubApi({
      'GET auth/me': { body: session({ permissions: ['reservations.view'] }) },
      'GET reservations/res_1/alteration-requests': { status: 500, body: { message: 'Server error' } },
    })
    renderWithProviders(<AlterationRequests reservationId="res_1" variant="thread" />)

    await waitFor(() => expect(server.callsTo('GET', 'reservations/res_1/alteration-requests')).toHaveLength(1))
    expect(screen.queryByRole('region', { name: "Guest's change request" })).not.toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })
})

describe('change requests on the booking', () => {
  it('lists answered requests as one line each', async () => {
    renderRequests(
      [
        alterationRequest(),
        habitatLateCheckOut({
          status: 'accepted',
          status_label: 'Accepted',
          is_pending: false,
          resolved_at: '2027-02-28T10:00:00+00:00',
          outcome: { state: 'applied', text: 'Accepted by Quinn Staffer and applied to the booking.', turnover: null },
        }),
      ],
      EVERYTHING,
      'full',
    )

    const history = await screen.findByRole('list', { name: 'Earlier change requests' })
    expect(within(history).getByText('Late check-out · leaves 13:00')).toBeInTheDocument()
    expect(within(history).getByText(/Accepted by Quinn Staffer and applied to the booking/)).toBeInTheDocument()
    // The waiting one is open on the booking.
    expect(screen.getByText('Payout')).toBeInTheDocument()
  })

  it('logs a change request the guest made in the thread, which changes nothing by itself', async () => {
    const server = renderRequests([], EVERYTHING, 'full')
    server.on('POST reservations/res_1/alteration-requests', { status: 201, body: { data: habitatLateCheckOut() } })

    await userEvent.click(await screen.findByRole('button', { name: 'Log a change request' }))
    const form = screen.getByRole('form', { name: 'Log a change request' })
    await userEvent.selectOptions(within(form).getByLabelText('What they asked for'), 'late_check_out')
    await userEvent.type(within(form).getByLabelText('Departure time asked for'), '13:00')
    await userEvent.type(within(form).getByLabelText('The guest’s note'), 'Could we stay until one?')
    await userEvent.click(within(form).getByRole('button', { name: 'Log change request' }))

    await waitFor(() => expect(server.callsTo('POST', 'reservations/res_1/alteration-requests')).toHaveLength(1))
    expect(server.callsTo('POST', 'reservations/res_1/alteration-requests')[0]?.body).toEqual({
      kind: 'late_check_out',
      check_in: null,
      check_out: null,
      check_in_time: null,
      check_out_time: '13:00',
      guests: null,
      total: null,
      guest_note: 'Could we stay until one?',
      conversation_id: null,
    })
  })

  it('shows a payout change in the booking’s own currency', async () => {
    const dollars = alterationRequest()
    dollars.summary = {
      ...dollars.summary,
      currency: 'USD',
      total: { ...dollars.summary.total, current: money(100000, 'USD'), requested: money(124000, 'USD'), delta: money(24000, 'USD') },
      payout: { current: money(94000, 'USD'), requested: money(118000, 'USD'), delta: money(24000, 'USD'), direction: 'adds', source: 'estimated', basis: 'Estimated.' },
      guests_change: 0,
    }
    renderRequests([dollars])

    expect(await screen.findByText('Extension · +2 nights · adds US$240.00 · new payout US$1,180.00')).toBeInTheDocument()
  })
})
