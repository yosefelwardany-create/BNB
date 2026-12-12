import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { ReservationCharges } from '@/components/reservations/ReservationCharges'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import type { FeeClaim, FeeClaimList } from '@/api/feeClaims'
import { toMinorUnits } from '@/lib/feeClaims'

/**
 * A booking's fees and claims: listed with their status, totalled per
 * currency (never across currencies), and marked paid or waived only after
 * the person confirms. Tracking only; nothing charges a guest.
 */
function claim(overrides: Partial<FeeClaim> = {}): FeeClaim {
  return {
    id: 'fc_1',
    reservation_id: 'res_1',
    kind: 'late_checkout',
    kind_label: 'Late checkout',
    description: 'Checkout at 14:00',
    amount: { amount: 4000, currency: 'CAD', formatted: '40.00' },
    status: 'pending',
    status_label: 'Pending',
    paid_at: null,
    waived_reason: null,
    notes: null,
    created_by: 'Sam Host',
    created_at: '2026-12-09T14:00:00+00:00',
    status_changed_by: null,
    status_changed_at: null,
    evidence: [],
    ...overrides,
  }
}

function list(claims: FeeClaim[], overrides: Partial<FeeClaimList['meta']> = {}): FeeClaimList {
  return {
    data: claims,
    meta: {
      totals: [
        {
          currency: 'CAD',
          pending: { amount: 7000, currency: 'CAD', formatted: '70.00' },
          paid: { amount: 0, currency: 'CAD', formatted: '0.00' },
          waived: { amount: 0, currency: 'CAD', formatted: '0.00' },
        },
        {
          currency: 'USD',
          pending: { amount: 0, currency: 'USD', formatted: '0.00' },
          paid: { amount: 2500, currency: 'USD', formatted: '25.00' },
          waived: { amount: 0, currency: 'USD', formatted: '0.00' },
        },
      ],
      currencies: ['CAD', 'USD'],
      kinds: {
        late_checkout: 'Late checkout',
        extra_guest: 'Extra guest',
        pet: 'Pet fee',
        damage: 'Damage claim',
        other: 'Other',
      },
      storage: { durable: true, problem: null, notice: null },
      channel: { is_airbnb: true, resolution_center_url: 'https://www.airbnb.com/resolutions' },
      thread_files: [],
      ...overrides,
    },
  }
}

const CLAIMS = [
  claim(),
  claim({
    id: 'fc_2',
    kind: 'damage',
    kind_label: 'Damage claim',
    description: 'Cracked mirror',
    amount: { amount: 3000, currency: 'CAD', formatted: '30.00' },
  }),
  claim({
    id: 'fc_3',
    kind: 'pet',
    kind_label: 'Pet fee',
    description: 'One dog',
    amount: { amount: 2500, currency: 'USD', formatted: '25.00' },
    status: 'paid',
    status_label: 'Paid',
    paid_at: '2026-12-08T15:00:00+00:00',
    status_changed_by: 'Sam Host',
  }),
]

function renderCharges(permissions = ['reservations.view', 'reservations.update', 'messages.view'], data = list(CLAIMS)) {
  const api = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET reservations/res_1/fee-claims': { body: data },
    'POST reservations/res_1/fee-claims/fc_1/status': { body: { data: claim({ status: 'paid', status_label: 'Paid' }) } },
  })

  renderWithProviders(<ReservationCharges reservationId="res_1" timeZone="America/Toronto" />)

  return api
}

describe('fees and claims on a booking', () => {
  it('lists each with its amount and status, and totals per currency without adding currencies together', async () => {
    renderCharges()

    const late = await screen.findByRole('listitem', { name: 'Late checkout: Checkout at 14:00' })
    expect(within(late).getByText('CA$40.00')).toBeInTheDocument()
    expect(within(late).getByText('Pending')).toHaveClass('chip--amber')

    const pet = screen.getByRole('listitem', { name: 'Pet fee: One dog' })
    expect(within(pet).getByText('Paid')).toHaveClass('chip--emerald')

    const totals = screen.getByRole('list', { name: 'Totals by currency' })
    const rows = within(totals).getAllByRole('listitem')
    expect(rows).toHaveLength(2)
    expect(rows[0]).toHaveTextContent('CAD')
    expect(rows[0]).toHaveTextContent('Pending CA$70.00')
    expect(rows[1]).toHaveTextContent('USD')
    expect(rows[1]).toHaveTextContent('Paid US$25.00')
    // No line adds CAD and USD together.
    expect(screen.queryByText(/95\.00/)).not.toBeInTheDocument()
  })

  it('says it is tracking only, and where an Airbnb damage claim is filed', async () => {
    renderCharges()

    expect(await screen.findByText(/Tracking only: Habitat does not charge the guest/)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Resolution Center/ })).toHaveAttribute(
      'href',
      'https://www.airbnb.com/resolutions',
    )
  })

  it('marks a fee paid only after the person confirms', async () => {
    const user = userEvent.setup()
    const api = renderCharges()

    const late = await screen.findByRole('listitem', { name: 'Late checkout: Checkout at 14:00' })
    await user.click(within(late).getByRole('button', { name: 'Mark paid' }))

    const dialog = await screen.findByRole('dialog', { name: 'Mark as paid?' })
    expect(api.callsTo('POST', 'reservations/res_1/fee-claims/fc_1/status')).toHaveLength(0)

    await user.click(within(dialog).getByRole('button', { name: 'Mark paid' }))

    await waitFor(() => expect(api.callsTo('POST', 'reservations/res_1/fee-claims/fc_1/status')).toHaveLength(1))
    expect(api.callsTo('POST', 'reservations/res_1/fee-claims/fc_1/status')[0]?.body).toEqual({
      status: 'paid',
      confirm: true,
    })
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Mark as paid?' })).not.toBeInTheDocument())
  })

  it('waives a fee with the reason why, after confirming', async () => {
    const user = userEvent.setup()
    const api = renderCharges()

    const late = await screen.findByRole('listitem', { name: 'Late checkout: Checkout at 14:00' })
    await user.click(within(late).getByRole('button', { name: 'Waive' }))

    const dialog = await screen.findByRole('dialog', { name: 'Waive this?' })
    const confirm = within(dialog).getByRole('button', { name: 'Waive' })
    expect(confirm).toBeDisabled()

    await user.type(within(dialog).getByLabelText('Why it is waived'), 'Repeat guest')
    await user.click(confirm)

    await waitFor(() => expect(api.callsTo('POST', 'reservations/res_1/fee-claims/fc_1/status')).toHaveLength(1))
    expect(api.callsTo('POST', 'reservations/res_1/fee-claims/fc_1/status')[0]?.body).toEqual({
      status: 'waived',
      confirm: true,
      waived_reason: 'Repeat guest',
    })
  })

  it('records a new fee in minor units in the chosen currency', async () => {
    const user = userEvent.setup()
    const api = renderCharges()
    api.on('POST reservations/res_1/fee-claims', { status: 201, body: { data: claim({ id: 'fc_9' }) } })

    await user.click(await screen.findByRole('button', { name: 'Add' }))
    const dialog = await screen.findByRole('dialog', { name: 'Add a fee or claim' })
    await user.selectOptions(within(dialog).getByLabelText('Kind'), 'extra_guest')
    await user.type(within(dialog).getByLabelText('What for'), 'A fifth guest')
    await user.type(within(dialog).getByLabelText('Amount'), '35.50')
    await user.selectOptions(within(dialog).getByLabelText('Currency'), 'USD')
    await user.click(within(dialog).getByRole('button', { name: 'Record' }))

    await waitFor(() => expect(api.callsTo('POST', 'reservations/res_1/fee-claims')).toHaveLength(1))
    expect(api.callsTo('POST', 'reservations/res_1/fee-claims')[0]?.body).toEqual({
      kind: 'extra_guest',
      description: 'A fifth guest',
      amount: 3550,
      currency: 'USD',
      notes: null,
    })
  })

  it('shows the claims but no changes to somebody who may only view the booking', async () => {
    renderCharges(['reservations.view'], list(CLAIMS, { thread_files: null }))

    await screen.findByRole('listitem', { name: 'Late checkout: Checkout at 14:00' })
    expect(screen.queryByRole('button', { name: 'Add' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Mark paid' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Waive' })).not.toBeInTheDocument()
  })

  it('warns when files are kept on the server’s own disk', async () => {
    renderCharges(undefined, list(CLAIMS, { storage: { durable: false, problem: null, notice: 'Files are kept on the server’s own disk.' } }))

    expect(await screen.findByText('Files are kept on the server’s own disk.')).toBeInTheDocument()
  })

  it('turns typed amounts into minor units', () => {
    expect(toMinorUnits('40', 'CAD')).toBe(4000)
    expect(toMinorUnits('40.5', 'EUR')).toBe(4050)
    expect(toMinorUnits('1500', 'JPY')).toBe(1500)
    expect(toMinorUnits('0', 'CAD')).toBeNull()
    expect(toMinorUnits('', 'CAD')).toBeNull()
  })
})
