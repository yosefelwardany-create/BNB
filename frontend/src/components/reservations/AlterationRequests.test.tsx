import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AlterationRequests } from '@/components/reservations/AlterationRequests'
import { alterationRequest, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import type { AlterationRequest } from '@/api/types'

/**
 * A guest's own request to change their booking, in the thread. Accept and
 * Decline ask first and only then call Channex; a refusal from Channex is
 * shown and the request stays pending. Nothing is answered automatically.
 */
function renderRequests(
  requests: AlterationRequest[] = [alterationRequest()],
  permissions: string[] = ['reservations.view', 'reservations.update', 'messages.view', 'messages.send'],
) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET reservations/res_1/alteration-requests': { body: { data: requests } },
  })
  renderWithProviders(<AlterationRequests reservationId="res_1" variant="thread" />)

  return server
}

describe('AlterationRequests', () => {
  it('shows what the guest asked for against what they booked', async () => {
    renderRequests()

    const card = await screen.findByRole('region', { name: "Guest's change request" })
    expect(within(card).getByText('The guest asked to change this booking')).toBeInTheDocument()
    expect(within(card).getByText(/6 nights · 3 guests · €900.00/)).toBeInTheDocument()
    expect(within(card).getByText(/4 nights · 2 guests · €600.00/)).toBeInTheDocument()
    expect(within(card).getByText('+€300.00')).toBeInTheDocument()
    expect(within(card).getByText(/Nothing is answered automatically/)).toBeInTheDocument()
  })

  it('accepts only after the person confirms', async () => {
    const server = renderRequests()
    server.on('POST reservations/res_1/alteration-requests/alt_1/resolve', {
      body: { data: alterationRequest({ status: 'accepted', is_pending: false }) },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Accept' }))
    const confirm = await screen.findByRole('dialog', { name: 'Accept the change request?' })
    expect(server.callsTo('POST', 'reservations/res_1/alteration-requests/alt_1/resolve')).toHaveLength(0)

    await userEvent.click(within(confirm).getByRole('button', { name: 'Accept change request' }))

    expect(server.callsTo('POST', 'reservations/res_1/alteration-requests/alt_1/resolve')[0]?.body).toEqual({
      decision: 'accept',
      confirm: true,
    })
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
  })

  it('declines after confirming, and cancelling sends nothing', async () => {
    const server = renderRequests()
    server.on('POST reservations/res_1/alteration-requests/alt_1/resolve', {
      body: { data: alterationRequest({ status: 'declined', is_pending: false }) },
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
    await userEvent.click(within(confirm).getByRole('button', { name: 'Accept change request' }))

    expect(await within(confirm).findByRole('alert')).toHaveTextContent('Alteration request expired')
    expect(screen.getByRole('button', { name: 'Accept' })).toBeInTheDocument()
  })

  it('offers no answer to somebody who may not message guests', async () => {
    renderRequests([alterationRequest()], ['reservations.view', 'reservations.update', 'messages.view'])

    const card = await screen.findByRole('region', { name: "Guest's change request" })
    expect(within(card).queryByRole('button', { name: 'Accept' })).not.toBeInTheDocument()
    expect(within(card).getByText(/takes the permissions to change bookings and to message guests/)).toBeInTheDocument()
  })

  it('says when a request can only be answered on Airbnb', async () => {
    renderRequests([alterationRequest({ can_resolve: false, cannot_resolve_reason: 'This change request did not come through Channex. Answer it on Airbnb.' })])

    const card = await screen.findByRole('region', { name: "Guest's change request" })
    expect(within(card).queryByRole('button', { name: 'Accept' })).not.toBeInTheDocument()
    expect(within(card).getByText('This change request did not come through Channex. Answer it on Airbnb.')).toBeInTheDocument()
  })

  it('shows nothing in a thread when nothing is waiting', async () => {
    const server = renderRequests([alterationRequest({ status: 'accepted', status_label: 'Accepted', is_pending: false })])

    await waitFor(() => expect(server.callsTo('GET', 'reservations/res_1/alteration-requests')).toHaveLength(1))
    expect(screen.queryByRole('region', { name: "Guest's change request" })).not.toBeInTheDocument()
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
