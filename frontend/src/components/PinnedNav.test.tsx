import { describe, expect, it } from 'vitest'
import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { SessionUser } from '@/api/types'
import { AppLayout } from '@/components/AppLayout'
import { Toaster } from '@/components/Toaster'
import { arrange, moveBy } from '@/lib/pinnedNav'
import { currentToasts } from '@/lib/toast'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi, type StubbedCall, type StubbedResponse } from '@/test/server'

/**
 * Pinned pages in the sidebar.
 *
 * A pin is a person's own shortcut, kept on their account. What matters: it
 * shows at once and is saved behind it; a save that fails is put back rather
 * than left looking saved; the order they chose (by keyboard as much as by
 * dragging) is the order kept; and a page they may not open is never a link,
 * whatever the saved list says.
 */

function userWith(pinned: string[]): SessionUser {
  return { ...session().user, display: { date_style: 'medium', clock: '24h', pinned_nav: pinned } }
}

/** The profile endpoint as the server answers it: the list it was sent, stored. */
function savesWhatItIsSent(call: StubbedCall): StubbedResponse {
  const display = (call.body as { display: { pinned_nav: string[] } }).display

  return { body: { data: userWith(display.pinned_nav) } }
}

async function renderSidebar({
  permissions = ['calendar.view', 'reservations.view', 'messages.view'],
  pinned = [],
  save = savesWhatItIsSent,
}: {
  permissions?: string[]
  pinned?: string[]
  save?: (call: StubbedCall) => StubbedResponse | Promise<StubbedResponse>
} = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions, user: userWith(pinned) }) },
    'PATCH auth/profile': save,
  })

  renderWithProviders(
    <>
      <Toaster />
      <AppLayout>
        <p>content</p>
      </AppLayout>
    </>,
  )

  await screen.findByText('Demo Hospitality Group', { selector: 'strong' })

  return server
}

function pinnedGroup() {
  return screen.getByRole('group', { name: 'Pinned' })
}

function pinnedLabels(): string[] {
  return within(pinnedGroup())
    .getAllByRole('link')
    .map((link) => link.textContent?.trim() ?? '')
}

function sentLists(server: ReturnType<typeof stubApi>): unknown[] {
  return server.callsTo('PATCH', 'auth/profile').map((call) => (call.body as { display: { pinned_nav: string[] } }).display.pinned_nav)
}

describe('Pinned pages', () => {
  it('pins a page to the top and keeps it in its own section, filled', async () => {
    const user = userEvent.setup()
    const server = await renderSidebar()

    // Nothing pinned yet: no empty heading at the top.
    expect(screen.queryByRole('group', { name: 'Pinned' })).not.toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Pin Calendar' }))

    expect(pinnedLabels()).toEqual(['Calendar'])
    // Still in Operate too, now offering to unpin, with a filled pin.
    expect(screen.getAllByRole('link', { name: 'Calendar' })).toHaveLength(2)
    const inSection = screen.getAllByRole('button', { name: 'Unpin Calendar' }).find((button) => !pinnedGroup().contains(button))
    expect(inSection).toHaveClass('nav-row__pin--on')
    expect(inSection?.querySelector('svg')).toHaveAttribute('fill', 'currentColor')

    await waitFor(() => expect(sentLists(server)).toEqual([['/calendar']]))
    expect(server.callsTo('PATCH', 'auth/profile')[0]?.body).toEqual({ display: { pinned_nav: ['/calendar'] } })

    // Every page in a section can be pinned, labelled with its name.
    expect(screen.getByRole('button', { name: 'Pin Reservations' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Pin Dashboard' })).toBeInTheDocument()
  })

  it('unpins from the Pinned group and drops the group when it is empty', async () => {
    const user = userEvent.setup()
    const server = await renderSidebar({ pinned: ['/calendar', '/reservations'] })

    expect(pinnedLabels()).toEqual(['Calendar', 'Reservations'])

    await user.click(within(pinnedGroup()).getByRole('button', { name: 'Unpin Calendar' }))

    expect(pinnedLabels()).toEqual(['Reservations'])
    expect(screen.getByRole('button', { name: 'Pin Calendar' })).toBeInTheDocument()
    await waitFor(() => expect(sentLists(server)).toEqual([['/reservations']]))

    // From its own section this time.
    const inSection = screen.getAllByRole('button', { name: 'Unpin Reservations' }).find((button) => !pinnedGroup().contains(button))
    await user.click(inSection as HTMLElement)

    expect(screen.queryByRole('group', { name: 'Pinned' })).not.toBeInTheDocument()
    await waitFor(() => expect(sentLists(server)).toEqual([['/reservations'], []]))
  })

  it('moves a pinned page with Alt and the arrows, keeping focus on it', async () => {
    const user = userEvent.setup()
    const server = await renderSidebar({ pinned: ['/calendar', '/reservations', '/inbox'] })

    const inbox = within(pinnedGroup()).getByRole('link', { name: 'Inbox' })
    expect(inbox).toHaveAttribute('aria-keyshortcuts', 'Alt+ArrowUp Alt+ArrowDown')
    inbox.focus()

    await user.keyboard('{Alt>}{ArrowUp}{/Alt}')
    expect(pinnedLabels()).toEqual(['Calendar', 'Inbox', 'Reservations'])

    await user.keyboard('{Alt>}{ArrowUp}{/Alt}')
    expect(pinnedLabels()).toEqual(['Inbox', 'Calendar', 'Reservations'])
    // Still the same page under the keyboard, so pressing again moves it on.
    expect(within(pinnedGroup()).getByRole('link', { name: 'Inbox' })).toHaveFocus()
    expect(screen.getByTestId('nav-pins-said')).toHaveTextContent('Inbox moved to 1 of 3 in Pinned.')

    // Already first: nothing to move, nothing sent.
    await user.keyboard('{Alt>}{ArrowUp}{/Alt}')
    expect(pinnedLabels()).toEqual(['Inbox', 'Calendar', 'Reservations'])

    // An arrow without Alt is left to the browser.
    await user.keyboard('{ArrowDown}')
    expect(pinnedLabels()).toEqual(['Inbox', 'Calendar', 'Reservations'])

    // From the pin button as well as the link.
    const pinButton = within(pinnedGroup()).getByRole('button', { name: 'Unpin Calendar' })
    pinButton.focus()
    await user.keyboard('{Alt>}{ArrowDown}{/Alt}')
    expect(pinnedLabels()).toEqual(['Inbox', 'Reservations', 'Calendar'])
    expect(within(pinnedGroup()).getByRole('button', { name: 'Unpin Calendar' })).toHaveFocus()

    await waitFor(() => expect(sentLists(server).at(-1)).toEqual(['/inbox', '/reservations', '/calendar']))
  })

  it('moves a pinned page by dragging its grip', async () => {
    const server = await renderSidebar({ pinned: ['/calendar', '/reservations', '/inbox'] })

    const rows = pinnedGroup().querySelectorAll<HTMLElement>('[data-pin-row]')
    // Each row 32px tall, one under the other.
    rows.forEach((row, index) => {
      row.getBoundingClientRect = () => ({ top: index * 32, bottom: index * 32 + 32, height: 32, left: 0, right: 200, width: 200, x: 0, y: index * 32, toJSON: () => ({}) })
    })

    const grip = rows[0]?.querySelector('.nav-row__grip') as HTMLElement
    fireEvent.pointerDown(grip, { clientY: 16, button: 0, pointerId: 1 })
    // Past the middle of the second row, short of the third's.
    fireEvent.pointerMove(grip, { clientY: 60, pointerId: 1 })
    fireEvent.pointerUp(grip, { clientY: 60, pointerId: 1 })

    expect(pinnedLabels()).toEqual(['Reservations', 'Calendar', 'Inbox'])
    await waitFor(() => expect(sentLists(server)).toEqual([['/reservations', '/calendar', '/inbox']]))
  })

  it('never draws a pinned page this person may not open, and keeps it in the list', async () => {
    const user = userEvent.setup()
    // Revenue was pinned when they could see it; they no longer can.
    const server = await renderSidebar({ permissions: ['calendar.view'], pinned: ['/revenue', '/calendar'] })

    expect(pinnedLabels()).toEqual(['Calendar'])
    expect(screen.queryByRole('link', { name: 'Revenue' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Revenue/ })).not.toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Pin Dashboard' }))

    expect(pinnedLabels()).toEqual(['Calendar', 'Dashboard'])
    // Left where it was, so it comes back if the permission does.
    await waitFor(() => expect(sentLists(server)).toEqual([['/revenue', '/calendar', '/']]))
    expect(screen.queryByRole('link', { name: 'Revenue' })).not.toBeInTheDocument()
  })

  it('puts the pins back and says so when the save fails', async () => {
    const user = userEvent.setup()
    let fail: (answer: StubbedResponse) => void = () => {}
    await renderSidebar({
      pinned: ['/reservations'],
      save: () => new Promise<StubbedResponse>((resolve) => (fail = resolve)),
    })

    await user.click(screen.getByRole('button', { name: 'Pin Calendar' }))

    // Shown at once, before the server has answered.
    expect(pinnedLabels()).toEqual(['Reservations', 'Calendar'])

    fail({ status: 500, body: { message: 'Server Error' } })

    await waitFor(() => expect(pinnedLabels()).toEqual(['Reservations']))
    expect(screen.getByRole('button', { name: 'Pin Calendar' })).toBeInTheDocument()
    expect(await screen.findByText('Your pinned pages could not be saved')).toBeInTheDocument()
    expect(currentToasts().at(-1)).toMatchObject({ title: 'Your pinned pages could not be saved', tone: 'error' })
  })

  it('keeps working in the collapsed sidebar', async () => {
    const user = userEvent.setup()
    await renderSidebar({ pinned: ['/calendar'] })

    await user.click(screen.getByRole('button', { name: 'Collapse sidebar' }))

    // Pinned pages stay reachable as links at the top.
    expect(within(pinnedGroup()).getByRole('link', { name: 'Calendar' })).toBeInTheDocument()
  })
})

describe('arranging pins', () => {
  it('reorders the drawn pins and leaves an undrawn one in its place', () => {
    expect(arrange(['/a', '/hidden', '/b', '/c'], ['/c', '/a', '/b'])).toEqual(['/c', '/hidden', '/a', '/b'])
  })

  it('moves one place among the drawn pins, and not past either end', () => {
    const paths = ['/a', '/hidden', '/b', '/c']
    const drawn = ['/a', '/b', '/c']

    expect(moveBy(paths, drawn, '/b', -1)).toEqual(['/b', '/hidden', '/a', '/c'])
    expect(moveBy(paths, drawn, '/b', 1)).toEqual(['/a', '/hidden', '/c', '/b'])
    expect(moveBy(paths, drawn, '/a', -1)).toBeNull()
    expect(moveBy(paths, drawn, '/c', 1)).toBeNull()
  })
})
