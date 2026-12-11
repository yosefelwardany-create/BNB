import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InquiryAnswer } from '@/components/inbox/InquiryAnswer'
import { inquiryAnsweredLine, inquiryAwaitsAnswer } from '@/components/inbox/inquiry'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import type { InquiryAnswerState, Reservation } from '@/api/types'

/**
 * Pre-approving an Airbnb inquiry from its card: always after a confirmation
 * that says what cannot be undone. There is no decline, and the special offer
 * is in the thread's header (SpecialOffer.test.tsx).
 */
const OPEN: InquiryAnswerState = { sent: null, can_preapprove: true, can_offer: true, reason: null }

function renderAnswer(state: InquiryAnswerState = OPEN, canSend = true) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
    'POST reservations/res_1/inquiry-answer': { body: { data: { id: 'res_1' } } },
  })
  renderWithProviders(
    <InquiryAnswer reservationId="res_1" conversationId="con_1" state={state} canSend={canSend} agentName="Alex" />,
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

  it('points to the header for a special offer, and has no offer of its own', () => {
    renderAnswer()

    expect(screen.getByText('Or send a special offer from the actions above.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /special offer/i })).not.toBeInTheDocument()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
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
    expect(screen.queryByText('Or send a special offer from the actions above.')).not.toBeInTheDocument()
  })

  it('says why the agent left it for a person', () => {
    renderAnswer({
      ...OPEN,
      auto: { status: 'skipped', reasons: ['Those dates are blocked: Owner stay, 2030-01-10 to 2030-01-11.'], at: null },
    })

    expect(
      screen.getByText('Alex left this one for you: Those dates are blocked: Owner stay, 2030-01-10 to 2030-01-11.'),
    ).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Pre-approve' })).toBeInTheDocument()
  })

  it('offers nothing to someone who may not message guests', () => {
    renderAnswer(OPEN, false)

    expect(screen.getByText('Answering an inquiry needs permission to message guests.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Pre-approve' })).not.toBeInTheDocument()
  })
})

describe('once the inquiry is answered', () => {
  const inquiry = (status: string, sent: InquiryAnswerState['sent']) =>
    ({ id: 'res_1', status, inquiry_answer: { ...OPEN, sent } }) as Reservation

  it('has no card to act on once the guest is pre-approved, by a person or by the agent', () => {
    expect(inquiryAwaitsAnswer(inquiry('inquiry', null))).toBe(true)
    expect(
      inquiryAwaitsAnswer(
        inquiry('pre_approved', { type: 'preapproval', answered_at: '2030-01-09T10:00:00+00:00', answered_by: 'Alex', by_agent: true }),
      ),
    ).toBe(false)
    // Pre-approved on Airbnb itself: nothing was sent from here, but nothing is left to do.
    expect(inquiryAwaitsAnswer(inquiry('pre_approved', null))).toBe(false)
    expect(inquiryAwaitsAnswer({ id: 'res_2', status: 'confirmed', inquiry_answer: null } as Reservation)).toBe(false)
  })

  it('says who answered and when, in a few words for the header', () => {
    expect(
      inquiryAnsweredLine(
        { ...OPEN, sent: { type: 'preapproval', answered_at: '2030-01-09T10:00:00+00:00', answered_by: 'Alex', by_agent: true } },
        'CAD',
        'UTC',
      ),
    ).toMatch(/^Pre-approved by Alex \(agent\), /)
    expect(
      inquiryAnsweredLine(
        { ...OPEN, sent: { type: 'preapproval', answered_at: '2030-01-09T10:00:00+00:00', answered_by: 'Ana Example' } },
        'CAD',
        'UTC',
      ),
    ).toMatch(/^Pre-approved by Ana Example, /)
    expect(inquiryAnsweredLine(OPEN, 'CAD')).toBeNull()
  })
})
