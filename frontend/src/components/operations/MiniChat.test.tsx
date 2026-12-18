import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { CLOSE_DELAY, OPEN_DELAY, placePopover } from '@/components/operations/miniChatContext'
import { OperationsPage } from '@/pages/OperationsPage'
import { renderWithProviders } from '@/test/render'
import { stubApi, type StubbedResponse } from '@/test/server'
import { boardRoutes, card, LINA, liveBoard, NOW, windowWidth } from '@/test/operationsBoard'

const FACE = 'Chat with Lina about Fix the shower leak'

const EARLIER = {
  data: {
    messages: [
      { role: 'user', content: 'Is the plumber booked?', at: '2026-12-18T09:40:00Z' },
      { role: 'assistant', content: 'Not yet. I asked the team this morning.', at: '2026-12-18T09:40:05Z' },
    ],
  },
}

function renderBoard(route = '/operations') {
  const server = stubApi({
    ...boardRoutes(),
    ...liveBoard(),
    'GET operations/cards/tsk_1/chat': { body: EARLIER },
    'GET operations/cards/tsk_1/history': { body: { data: [] } },
    'POST operations/cards/tsk_1/chat': {
      body: { data: { reply: 'The plumber comes at 14:00.', agent: LINA, at: '2026-12-18T10:00:05Z', answered_from: 'card' } },
    },
  })

  renderWithProviders(<OperationsPage />, { route })

  return server
}

/** Waits this long, on the real clock the chat's delays run on. */
const pause = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms))

const chat = () => screen.queryByRole('dialog', { name: /^Lina/ })

/**
 * jsdom works out :focus-visible from the events before it, and carries that
 * from one test to the next, so a Tab can read as a click. A browser shows
 * it after a Tab every time: here, as after a Tab, it is the focused element.
 */
function focusVisibleAfterTab() {
  const original = Object.getOwnPropertyDescriptor(Element.prototype, 'matches')?.value as (this: Element, selectors: string) => boolean
  vi.spyOn(Element.prototype, 'matches').mockImplementation(function (this: Element, selectors: string) {
    return selectors === ':focus-visible' ? this === document.activeElement : original.call(this, selectors)
  })
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(NOW)
})

afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

// The chat's open and close delays run on the real clock, so these tests wait
// for real, and a busy machine can stretch them past the usual 5 seconds.
describe('the mini chat with a bot about a card', { timeout: 15_000 }, () => {
  it('opens when the pointer rests on a bot, not when it passes over', async () => {
    const user = userEvent.setup()
    const server = renderBoard()
    const face = await screen.findByRole('button', { name: FACE })

    // Passing over: nothing.
    await user.hover(face)
    await user.unhover(face)
    await pause(OPEN_DELAY + 150)
    expect(chat()).not.toBeInTheDocument()

    // Resting on it: after a moment.
    await user.hover(face)
    expect(chat()).not.toBeInTheDocument()
    const opened = await screen.findByRole('dialog', { name: /^Lina/ }, { timeout: OPEN_DELAY + 1000 })

    expect(opened).toHaveTextContent('Fix the shower leak')
    expect(face).toHaveAttribute('aria-expanded', 'true')
    expect(await within(opened).findByText('Is the plumber booked?')).toBeInTheDocument()
    expect(within(opened).getByText('Not yet. I asked the team this morning.')).toBeInTheDocument()
    expect(server.callsTo('GET', 'operations/cards/tsk_1/chat')[0]?.query.get('agent_id')).toBe('p1')
    // Pointing does not take the focus.
    expect(within(opened).getByRole('textbox', { name: 'Message Lina' })).not.toHaveFocus()

    // The pointer can move from the face into the chat without it closing.
    await user.hover(opened)
    await pause(CLOSE_DELAY + 150)
    expect(chat()).toBeInTheDocument()

    // And it goes a moment after the pointer leaves both.
    await user.unhover(opened)
    await waitFor(() => expect(chat()).not.toBeInTheDocument())
    expect(face).toHaveAttribute('aria-expanded', 'false')
  })

  it('opens at once on a tap, with the focus in its box, and answers a question', async () => {
    const user = userEvent.setup()
    const server = renderBoard()
    const face = await screen.findByRole('button', { name: FACE })

    await user.pointer({ keys: '[TouchA]', target: face })

    const opened = screen.getByRole('dialog', { name: /^Lina/ })
    const box = within(opened).getByRole('textbox', { name: 'Message Lina' })
    await waitFor(() => expect(box).toHaveFocus())

    await user.type(box, 'When is the plumber coming?')
    await user.click(within(opened).getByRole('button', { name: 'Send' }))

    await waitFor(() => expect(server.callsTo('POST', 'operations/cards/tsk_1/chat')).toHaveLength(1))
    expect(server.callsTo('POST', 'operations/cards/tsk_1/chat')[0]?.body).toEqual({
      message: 'When is the plumber coming?',
      agent_id: 'p1',
    })
    expect(await within(opened).findByText('The plumber comes at 14:00.')).toBeInTheDocument()
    expect(within(opened).getByText('When is the plumber coming?')).toBeInTheDocument()
    expect(box).toHaveValue('')
  })

  it('calls a bot with no name of its own after its property, as its answers do', async () => {
    const user = userEvent.setup()
    const unnamed = { ...LINA, name: 'Unnamed agent', display_name: 'Seaside Loft agent', initials: 'SL' }
    stubApi({
      ...boardRoutes(),
      ...liveBoard([card({ id: 'tsk_9', title: 'Late arrival', responsible_agents: [unnamed], managed_by_agents: true })]),
      'GET operations/cards/tsk_9/chat': { body: { data: { messages: [] } } },
      'GET operations/cards/tsk_9/history': { body: { data: [] } },
    })
    renderWithProviders(<OperationsPage />, { route: '/operations' })

    const face = await screen.findByRole('button', { name: 'Chat with Seaside Loft agent about Late arrival' })
    await user.pointer({ keys: '[TouchA]', target: face })

    const opened = screen.getByRole('dialog', { name: /^Seaside Loft agent/ })
    expect(within(opened).getByRole('textbox', { name: 'Message Seaside Loft agent' })).toHaveAttribute('placeholder', 'Ask about this card')
    expect(await within(opened).findByText(/^Ask Seaside Loft agent about this card/)).toBeInTheDocument()
    expect(within(opened).queryByText(/Unnamed agent/)).not.toBeInTheDocument()
  })

  it('shows that the bot is answering while it thinks, and keeps a message that failed', async () => {
    const user = userEvent.setup()
    const server = renderBoard()
    let answer: (value: StubbedResponse) => void = () => {}
    server.on('POST operations/cards/tsk_1/chat', () => new Promise<StubbedResponse>((resolve) => (answer = resolve)))

    await user.click(await screen.findByRole('button', { name: FACE }))
    const opened = screen.getByRole('dialog', { name: /^Lina/ })
    await user.type(within(opened).getByRole('textbox', { name: 'Message Lina' }), 'Anything new?{Enter}')

    expect(await within(opened).findByRole('status')).toHaveTextContent('Lina is thinking')
    expect(within(opened).getByRole('button', { name: 'Send' })).toBeDisabled()

    answer({ status: 429, body: { message: 'Too many questions. Wait a minute.' } })

    expect(await within(opened).findByRole('alert')).toHaveTextContent('Too many questions. Wait a minute.')
    expect(within(opened).getByRole('textbox', { name: 'Message Lina' })).toHaveValue('Anything new?')
  })

  it('closes on Escape and gives the focus back to the bot it came from', async () => {
    const user = userEvent.setup()
    renderBoard()
    const face = await screen.findByRole('button', { name: FACE })

    await user.click(face)
    await waitFor(() => expect(within(chat() as HTMLElement).getByRole('textbox', { name: 'Message Lina' })).toHaveFocus())

    await user.keyboard('{Escape}')

    expect(chat()).not.toBeInTheDocument()
    expect(face).toHaveFocus()
    expect(face).toHaveAttribute('aria-expanded', 'false')
    // Being handed the focus back is not a reason to open again.
    await pause(OPEN_DELAY + 150)
    expect(chat()).not.toBeInTheDocument()
  })

  it('closes with its close button, and on a press anywhere else', async () => {
    const user = userEvent.setup()
    renderBoard()
    const face = await screen.findByRole('button', { name: FACE })

    await user.click(face)
    await user.click(within(chat() as HTMLElement).getByRole('button', { name: 'Close chat' }))
    expect(chat()).not.toBeInTheDocument()
    expect(face).toHaveFocus()

    await user.click(face)
    expect(chat()).toBeInTheDocument()
    await user.click(screen.getByRole('heading', { name: 'Operations' }))
    expect(chat()).not.toBeInTheDocument()
  })

  it('opens from the keyboard: on focus after a moment, and with Enter at once', async () => {
    focusVisibleAfterTab()
    const user = userEvent.setup()
    renderBoard()
    const face = await screen.findByRole('button', { name: FACE })

    for (let step = 0; step < 40 && document.activeElement !== face; step++) await user.tab()
    expect(face).toHaveFocus()

    const opened = await screen.findByRole('dialog', { name: /^Lina/ }, { timeout: OPEN_DELAY + 1000 })
    expect(face).toHaveFocus()

    await user.keyboard('{Enter}')
    await waitFor(() => expect(within(opened).getByRole('textbox', { name: 'Message Lina' })).toHaveFocus())
  })

  it('opens from a bot in the card panel, and Escape closes only the chat', async () => {
    const user = userEvent.setup()
    renderBoard('/operations?card=tsk_1')

    const panel = await screen.findByRole('dialog', { name: 'Fix the shower leak' })
    const face = within(panel).getByRole('button', { name: FACE })
    expect(face).toHaveTextContent('Lina')

    await user.click(face)
    expect(chat()).toBeInTheDocument()

    await user.keyboard('{Escape}')

    expect(chat()).not.toBeInTheDocument()
    expect(screen.getByRole('dialog', { name: 'Fix the shower leak' })).toBeInTheDocument()
    expect(face).toHaveFocus()
  })

  it('opens as a sheet along the bottom on a phone, closed by a tap on the page behind', async () => {
    vi.stubGlobal('matchMedia', windowWidth(390))
    const user = userEvent.setup()
    renderBoard()
    const face = await screen.findByRole('button', { name: FACE })

    // A finger has no hover: touching the face does not start a preview.
    await user.pointer({ keys: '[TouchA]', target: face })

    const sheet = screen.getByRole('dialog', { name: /^Lina/ })
    expect(sheet).toHaveClass('ops-chat--sheet')
    expect(sheet).toHaveAttribute('aria-modal', 'true')
    await waitFor(() => expect(within(sheet).getByRole('textbox', { name: 'Message Lina' })).toHaveFocus())

    await user.click(sheet.parentElement as HTMLElement)

    expect(chat()).not.toBeInTheDocument()
    expect(face).toHaveFocus()
  })
})

describe('where the chat goes', () => {
  const size = { width: 340, height: 400 }
  const viewport = { width: 1280, height: 800 }

  it('goes below the face when there is room, kept inside the window', () => {
    expect(placePopover({ left: 100, top: 100, width: 28, height: 28 }, size, viewport)).toEqual({ side: 'below', top: 136, left: 8 })
  })

  it('goes above a face near the bottom', () => {
    expect(placePopover({ left: 600, top: 700, width: 28, height: 28 }, size, viewport)).toEqual({
      side: 'above',
      top: 292,
      left: 444,
    })
  })

  it('moves along from the right edge', () => {
    expect(placePopover({ left: 1250, top: 100, width: 28, height: 28 }, size, viewport).left).toBe(932)
  })

  it('keeps its top left corner in a window smaller than it', () => {
    expect(placePopover({ left: 10, top: 10, width: 28, height: 28 }, size, { width: 300, height: 300 })).toEqual({
      side: 'below',
      top: 8,
      left: 8,
    })
  })
})
