import { afterEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { ReservationPanel } from '@/components/inbox/ReservationPanel'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import { currentToasts } from '@/lib/toast'
import { standing, stayFixture, threadTranslation } from '@/test/inboxToolsFixtures'

/**
 * The booking beside the thread: dates and times on the property's clock,
 * the code to copy, the cancellation standing (an Airbnb policy labelled an
 * estimate, none made up when none is known), folded or open per person,
 * and "Translate this chat", which changes how the thread reads and sends
 * nothing.
 */
function renderPanel(overrides: Parameters<typeof stayFixture>[0] = {}, translation = threadTranslation()) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view'] }) },
    'PATCH conversations/con_1/translation': {
      body: { message: 'This chat is translated.', data: { enabled: true, chat_mode: 'on' }, was_sent: false },
    },
  })
  const onTranslationChanged = vi.fn()
  renderWithProviders(
    <ReservationPanel
      conversationId="con_1"
      stay={stayFixture(overrides)}
      loading={false}
      translation={translation}
      userId="usr_1"
      onTranslationChanged={onTranslationChanged}
    />,
  )

  return { server, onTranslationChanged }
}

describe('ReservationPanel', () => {
  const original = Object.getOwnPropertyDescriptor(navigator, 'clipboard')

  afterEach(() => {
    if (original !== undefined) Object.defineProperty(navigator, 'clipboard', original)
    else Reflect.deleteProperty(navigator, 'clipboard')
  })

  it('shows the booking on the property’s clock and says which clock', () => {
    renderPanel()

    const panel = screen.getByRole('region', { name: 'Reservation' })
    expect(within(panel).getByText('Check-in').nextSibling).toHaveTextContent('10 Jun 2027 · 16:00')
    expect(within(panel).getByText('Check-out').nextSibling).toHaveTextContent('14 Jun 2027 · 10:00')
    expect(within(panel).getByText('Guests').nextSibling).toHaveTextContent('2 adults, 1 child')
    expect(within(panel).getByText('Channel').nextSibling).toHaveTextContent('Airbnb')
    expect(panel).toHaveTextContent('HMTEST1234')
    expect(panel).toHaveTextContent('Times in Lisbon time')
  })

  it('copies the confirmation code', async () => {
    const user = userEvent.setup()
    const writeText = vi.fn(() => Promise.resolve())
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } })
    renderPanel()

    await user.click(screen.getByRole('button', { name: 'Copy airbnb confirmation code' }))

    expect(writeText).toHaveBeenCalledWith('HMTEST1234')
    await waitFor(() => expect(currentToasts().at(-1)?.title).toBe('Copied'))
  })

  it('labels an Airbnb policy worked out by Habitat as an estimate, with what the guest would get now', () => {
    renderPanel()

    const panel = screen.getByRole('region', { name: 'Reservation' })
    expect(panel).toHaveTextContent('Estimate — Airbnb decides the actual refund')
    expect(panel).toHaveTextContent('A full refund applies now.')
    expect(panel).toHaveTextContent('If the guest cancelled now: €860.00')
    expect(panel).toHaveTextContent('Full refund up to 30 days before check-in.')
    expect(panel).toHaveTextContent('Sent by Airbnb with this booking.')
  })

  it('says the channel gave no policy rather than making one up', () => {
    renderPanel({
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

    const panel = screen.getByRole('region', { name: 'Reservation' })
    expect(panel).toHaveTextContent('Cancellation policy not provided by the channel')
    expect(panel).not.toHaveTextContent('refund applies now')
  })

  it('remembers being folded for this person', async () => {
    const user = userEvent.setup()
    renderPanel()

    await user.click(screen.getByRole('button', { name: /Reservation/ }))

    expect(screen.queryByText('Check-in')).not.toBeInTheDocument()
    expect(localStorage.getItem('habitat.inbox.reservation-panel:usr_1')).toBe('folded')
    // Still one line saying what matters.
    expect(screen.getByRole('button', { name: /Reservation/ })).toHaveTextContent('Confirmed')
  })

  it('opens folded when this person folded it before', () => {
    localStorage.setItem('habitat.inbox.reservation-panel:usr_1', 'folded')
    renderPanel()

    expect(screen.getByRole('button', { name: /Reservation/ })).toHaveAttribute('aria-expanded', 'false')
    expect(screen.queryByText('Check-in')).not.toBeInTheDocument()
  })

  it('opens folded on a phone until the person opens it', () => {
    const matchMedia = vi.fn((query: string) => ({ matches: query === '(max-width: 640px)', media: query }) as MediaQueryList)
    vi.stubGlobal('matchMedia', matchMedia)
    try {
      renderPanel()

      expect(screen.getByRole('button', { name: /Reservation/ })).toHaveAttribute('aria-expanded', 'false')
    } finally {
      vi.unstubAllGlobals()
    }
  })

  it('opens folded on a laptop-height screen, so the conversation keeps its room, and stays open once opened', async () => {
    const user = userEvent.setup()
    const matchMedia = vi.fn((query: string) => ({ matches: query === '(max-height: 999px)', media: query }) as MediaQueryList)
    vi.stubGlobal('matchMedia', matchMedia)
    try {
      renderPanel()

      const toggle = screen.getByRole('button', { name: /Reservation/ })
      expect(toggle).toHaveAttribute('aria-expanded', 'false')

      await user.click(toggle)

      expect(screen.getByText('Check-in')).toBeInTheDocument()
      expect(localStorage.getItem('habitat.inbox.reservation-panel:usr_1')).toBe('open')
    } finally {
      vi.unstubAllGlobals()
    }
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
