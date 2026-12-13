import { afterEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { CancellationDetails, ReservationDetails, ReservationPanel } from '@/components/inbox/ReservationPanel'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import { currentToasts } from '@/lib/toast'
import { standing, stayFixture, threadTranslation } from '@/test/inboxToolsFixtures'

/**
 * The booking in the thread's header: one line that never unfolds and opens
 * the guest sidebar instead, beside "Translate this chat", which changes how
 * the thread reads and sends nothing. The details it used to unfold (dates
 * and times on the property's clock, the code to copy, the cancellation
 * standing: an Airbnb policy labelled an estimate, none made up when none is
 * known) are drawn by ReservationDetails and CancellationDetails, which the
 * sidebar uses.
 */
function renderPanel(overrides: Parameters<typeof stayFixture>[0] = {}, translation = threadTranslation()) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view'] }) },
    'PATCH conversations/con_1/translation': {
      body: { message: 'This chat is translated.', data: { enabled: true, chat_mode: 'on' }, was_sent: false },
    },
  })
  const onTranslationChanged = vi.fn()
  const onOpenDetails = vi.fn()
  renderWithProviders(
    <ReservationPanel
      conversationId="con_1"
      stay={stayFixture(overrides)}
      loading={false}
      translation={translation}
      onOpenDetails={onOpenDetails}
      onTranslationChanged={onTranslationChanged}
    />,
  )

  return { server, onTranslationChanged, onOpenDetails }
}

/** The details as the guest sidebar draws them. */
function renderDetails(overrides: Parameters<typeof stayFixture>[0] = {}) {
  stubApi({ 'GET auth/me': { body: session({ permissions: ['messages.view'] }) } })
  const stay = stayFixture(overrides)
  renderWithProviders(
    <section aria-label="Details">
      {stay.reservation !== null && <ReservationDetails reservation={stay.reservation} />}
      {stay.cancellation !== null && <CancellationDetails standing={stay.cancellation} />}
    </section>,
  )
}

describe('ReservationPanel', () => {
  const original = Object.getOwnPropertyDescriptor(navigator, 'clipboard')

  afterEach(() => {
    if (original !== undefined) Object.defineProperty(navigator, 'clipboard', original)
    else Reflect.deleteProperty(navigator, 'clipboard')
  })

  it('is one line that says what matters and never unfolds: pressing it opens the details beside the chat', async () => {
    const user = userEvent.setup()
    const { onOpenDetails } = renderPanel()

    const bar = screen.getByRole('button', { name: /Reservation/ })
    expect(bar).toHaveTextContent('Confirmed')
    expect(bar).toHaveTextContent('4 nights')
    expect(bar).toHaveTextContent('Times in Lisbon time')
    expect(bar).toHaveAttribute('aria-controls', 'guest-sidebar')
    expect(bar).not.toHaveAttribute('aria-expanded')

    await user.click(bar)

    expect(onOpenDetails).toHaveBeenCalledTimes(1)
    // Nothing opened below the line: the details are the sidebar's.
    expect(screen.queryByText('Check-in')).not.toBeInTheDocument()
    expect(screen.queryByText('HMTEST1234')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Copy/ })).not.toBeInTheDocument()
  })

  it('shows the booking on the property’s clock, with when it was booked and its status', () => {
    renderDetails()

    const details = screen.getByRole('region', { name: 'Details' })
    expect(within(details).getByText('Check-in').nextSibling).toHaveTextContent('10 Jun 2027 · 16:00')
    expect(within(details).getByText('Check-out').nextSibling).toHaveTextContent('14 Jun 2027 · 10:00')
    expect(within(details).getByText('Nights').nextSibling).toHaveTextContent('4')
    expect(within(details).getByText('Guests').nextSibling).toHaveTextContent('2 adults, 1 child')
    expect(within(details).getByText('Booked').nextSibling).not.toHaveTextContent('—')
    expect(within(details).getByText('Channel').nextSibling).toHaveTextContent('Airbnb')
    expect(within(details).getByText('Status').nextSibling).toHaveTextContent('Confirmed')
    expect(details).toHaveTextContent('HMTEST1234')
  })

  it('copies the confirmation code', async () => {
    const user = userEvent.setup()
    const writeText = vi.fn(() => Promise.resolve())
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } })
    renderDetails()

    await user.click(screen.getByRole('button', { name: 'Copy airbnb confirmation code' }))

    expect(writeText).toHaveBeenCalledWith('HMTEST1234')
    await waitFor(() => expect(currentToasts().at(-1)?.title).toBe('Copied'))
  })

  it('labels an Airbnb policy worked out by Habitat as an estimate, with what the guest would get now', () => {
    renderDetails()

    const details = screen.getByRole('region', { name: 'Details' })
    expect(details).toHaveTextContent('Estimate — Airbnb decides the actual refund')
    expect(details).toHaveTextContent('A full refund applies now.')
    expect(details).toHaveTextContent('If the guest cancelled now: €860.00')
    expect(details).toHaveTextContent('Full refund up to 30 days before check-in.')
    expect(details).toHaveTextContent('Sent by Airbnb with this booking.')
  })

  it('says the channel gave no policy rather than making one up', () => {
    renderDetails({
      cancellation: standing({
        status: 'unknown',
        policy: null,
        estimate: false,
        estimate_note: null,
        message: 'Cancellation policy not provided by the channel',
        stage: null,
        refund: null,
        refund_percent: null,
        tier: null,
        next_change: null,
      }),
    })

    const details = screen.getByRole('region', { name: 'Details' })
    expect(details).toHaveTextContent('Cancellation policy not provided by the channel')
    expect(details).not.toHaveTextContent('refund applies now')
  })

  it('turns translation on for this chat only, and sends nothing', async () => {
    const user = userEvent.setup()
    const { server, onTranslationChanged } = renderPanel()

    const toggle = screen.getByRole('switch', { name: 'Translate this chat' })
    expect(toggle).not.toBeChecked()
    await user.click(toggle)

    await waitFor(() => expect(server.callsTo('PATCH', 'conversations/con_1/translation')[0]?.body).toEqual({ enabled: true }))
    await waitFor(() => expect(onTranslationChanged).toHaveBeenCalled())
    expect(server.calls.filter((call) => call.method === 'POST')).toHaveLength(0)
  })

  it('cannot be switched on without a model, and says why', () => {
    renderPanel({}, threadTranslation({ model_available: false, model_reason: 'No language model is configured.' }))

    expect(screen.getByRole('switch', { name: 'Translate this chat' })).toBeDisabled()
  })

  it('without a booking keeps only the switch', () => {
    renderPanel({ reservation: null, cancellation: null, stay: null })

    expect(screen.getByText('No booking on this conversation')).toBeInTheDocument()
    expect(screen.getByRole('switch', { name: 'Translate this chat' })).toBeInTheDocument()
  })
})
