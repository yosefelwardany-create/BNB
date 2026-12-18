import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { CardChange } from '@/api/operationsBoard'
import { Toaster } from '@/components/Toaster'
import { OperationsPage } from '@/pages/OperationsPage'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import {
  boardRoutes,
  CARDS,
  dragData,
  EVERYTHING,
  KEYS,
  LEAK,
  LINA,
  liveBoard,
  NOW,
  TOWELS,
  windowWidth,
} from '@/test/operationsBoard'

type Routes = NonNullable<Parameters<typeof stubApi>[0]>

function renderBoard({
  route = '/operations',
  permissions = EVERYTHING,
  canManage = true,
  routes = {},
}: { route?: string; permissions?: string[]; canManage?: boolean; routes?: Routes } = {}) {
  const server = stubApi({ ...boardRoutes(permissions, canManage), ...liveBoard(), ...routes })

  renderWithProviders(
    <>
      <OperationsPage />
      <Toaster />
    </>,
    { route },
  )

  return server
}

const column = (name: string) => screen.getByRole('region', { name })

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(NOW)
})

afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

// A whole page with its panel and dialogs: on a busy machine some of these
// take longer than the usual 5 seconds.
describe('the Operations board', { timeout: 15_000 }, () => {
  it('shows the four columns with their counts, and each card with its labels, deadline and bots', async () => {
    renderBoard()

    const todo = await screen.findByRole('region', { name: 'To do' })
    expect(within(todo).getByLabelText('2 cards')).toHaveTextContent('2')
    expect(within(column('In progress')).getByLabelText('1 card')).toBeInTheDocument()
    expect(within(column('Blocked')).getByLabelText('1 card')).toBeInTheDocument()
    expect(within(column('Done')).getByLabelText('1 card')).toBeInTheDocument()

    const leak = within(todo).getByRole('article', { name: 'Fix the shower leak' })
    expect(within(leak).getByText(/^Overdue since/).closest('li')).toHaveClass('ops-deadline--overdue')
    expect(within(leak).getByText('maintenance')).toBeInTheDocument()
    expect(within(leak).getByText('guest request')).toBeInTheDocument()
    expect(within(leak).getByText('Urgent')).toBeInTheDocument()
    expect(within(leak).getByText('Bot')).toBeInTheDocument()
    expect(within(leak).getByText('Seaside Loft')).toBeInTheDocument()
    expect(await within(leak).findByRole('img', { name: /colour$/i })).toHaveAttribute('data-color', '#2f855a')
    expect(within(leak).getByRole('button', { name: 'Chat with Lina about Fix the shower leak' })).toBeInTheDocument()
    expect(within(leak).getByText('Unassigned')).toBeInTheDocument()

    const towels = within(todo).getByRole('article', { name: 'Restock towels' })
    expect(within(towels).getByText('Due today 15:00')).toHaveClass('ops-deadline--today')
    expect(within(towels).getByText('supplies')).toBeInTheDocument()
    expect(within(towels).getByText('Rui Costa')).toBeInTheDocument()
    expect(within(towels).queryByRole('button', { name: /^Chat with/ })).not.toBeInTheDocument()
    expect(within(towels).queryByText('Bot')).not.toBeInTheDocument()

    // Every bot on a card shows its face.
    const keys = within(column('In progress')).getByRole('article', { name: 'Replace the key box' })
    expect(within(keys).getAllByRole('button', { name: /^Chat with/ }).map((face) => face.getAttribute('aria-label'))).toEqual([
      'Chat with Lina about Replace the key box',
      'Chat with Otto about Replace the key box',
    ])

    expect(within(column('Done')).getByText(/^Was due/)).toHaveClass('ops-deadline--done')
    expect(screen.getByText('4 open, 1 overdue, 2 looked after by bots')).toBeInTheDocument()
  })

  it('moves a card with Move to, offering only the moves it may make', async () => {
    const user = userEvent.setup()
    const server = renderBoard()

    const select = await screen.findByRole('combobox', { name: 'Move Restock towels to' })
    expect(within(select).getAllByRole('option').map((option) => option.textContent)).toEqual([
      'Move to',
      'In progress',
      'Blocked',
      'Done',
    ])
    // A finished card stays finished.
    expect(within(column('Done')).queryByRole('combobox')).not.toBeInTheDocument()

    await user.selectOptions(select, 'in_progress')

    await waitFor(() => expect(server.callsTo('PATCH', 'operations/cards/tsk_2')).toHaveLength(1))
    expect(server.callsTo('PATCH', 'operations/cards/tsk_2')[0]?.body).toEqual({ column: 'in_progress' })
    expect(await within(column('In progress')).findByRole('article', { name: 'Restock towels' })).toBeInTheDocument()
    expect(within(column('To do')).queryByRole('article', { name: 'Restock towels' })).not.toBeInTheDocument()
    expect(await screen.findByText('Moved to In progress')).toBeInTheDocument()
  })

  it('says why the server refused a move, and puts the card back', async () => {
    const user = userEvent.setup()
    renderBoard({
      routes: {
        'PATCH operations/cards/tsk_3': {
          status: 422,
          body: { message: 'The checklist is not finished.', blockers: ['Check the batteries'] },
        },
      },
    })

    await user.selectOptions(await screen.findByRole('combobox', { name: 'Move Replace the key box to' }), 'done')

    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('Replace the key box was not moved. The checklist is not finished.')
    expect(within(alert).getByText('Check the batteries')).toBeInTheDocument()
    await waitFor(() => expect(within(column('In progress')).getByRole('article', { name: 'Replace the key box' })).toBeInTheDocument())
  })

  it('moves a card dragged onto another column, and refuses a column it may not go to', async () => {
    const server = renderBoard()

    const keys = await screen.findByRole('article', { name: 'Replace the key box' })
    expect(keys).toHaveAttribute('draggable', 'true')

    const drag = dragData()
    fireEvent.dragStart(keys, { dataTransfer: drag })

    // In progress back to To do is not a move a card makes: To do does not
    // take it (the drag over it is not cancelled), and steps back.
    expect(fireEvent.dragOver(column('To do'), { dataTransfer: drag })).toBe(true)
    expect(column('To do')).toHaveClass('is-closed')

    expect(fireEvent.dragOver(column('Blocked'), { dataTransfer: drag })).toBe(false)
    expect(column('Blocked')).toHaveClass('is-drop-target')

    fireEvent.drop(column('Blocked'), { dataTransfer: drag })

    await waitFor(() => expect(server.callsTo('PATCH', 'operations/cards/tsk_3')).toHaveLength(1))
    expect(server.callsTo('PATCH', 'operations/cards/tsk_3')[0]?.body).toEqual({ column: 'blocked' })
    expect(await within(column('Blocked')).findByRole('article', { name: 'Replace the key box' })).toBeInTheDocument()
    expect(column('Blocked')).not.toHaveClass('is-drop-target')
  })

  it('does nothing with a drop on a column the card may not go to', async () => {
    const server = renderBoard()

    const keys = await screen.findByRole('article', { name: 'Replace the key box' })
    const drag = dragData()
    fireEvent.dragStart(keys, { dataTransfer: drag })
    fireEvent.drop(column('To do'), { dataTransfer: drag })
    fireEvent.dragEnd(keys)

    expect(server.callsTo('PATCH', 'operations/cards/tsk_3')).toHaveLength(0)
    expect(within(column('In progress')).getByRole('article', { name: 'Replace the key box' })).toBeInTheDocument()
  })

  it('opens a card in its panel from the board, and closes it again', async () => {
    const user = userEvent.setup()
    renderBoard({ routes: { 'GET operations/cards/tsk_2/history': { body: { data: [] } } } })

    await user.click(await screen.findByRole('button', { name: 'Restock towels' }))

    const panel = await screen.findByRole('dialog', { name: 'Restock towels' })
    expect(within(panel).getByText('Assigned to Rui Costa')).toBeInTheDocument()
    expect(await within(panel).findByText('No changes yet.')).toBeInTheDocument()

    await user.keyboard('{Escape}')
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(screen.getByRole('button', { name: 'Restock towels' })).toHaveFocus()
  })

  it('edits the labels and the deadline of a card in its panel', async () => {
    const user = userEvent.setup()
    const server = renderBoard({
      route: '/operations?card=tsk_2',
      routes: { 'GET operations/cards/tsk_2/history': { body: { data: [] } } },
    })

    const panel = await screen.findByRole('dialog', { name: 'Restock towels' })
    const patches = () => server.callsTo('PATCH', 'operations/cards/tsk_2').map((call) => call.body)

    // A label is added as it is stored: trimmed, lower case.
    await user.type(within(panel).getByLabelText('Add a label'), '  Linen {Enter}')
    await waitFor(() => expect(patches()).toEqual([{ labels: ['supplies', 'linen'] }]))
    expect(await within(panel).findByRole('button', { name: 'Remove label linen' })).toBeInTheDocument()

    await user.click(within(panel).getByRole('button', { name: 'Remove label supplies' }))
    await waitFor(() => expect(patches()).toHaveLength(2))
    expect(patches()[1]).toEqual({ labels: ['linen'] })

    // The deadline is set on the property's clock (Lisbon: UTC in December).
    const date = within(panel).getByLabelText('Deadline date')
    const time = within(panel).getByLabelText('Time')
    expect(date).toHaveValue('2026-12-18')
    expect(time).toHaveValue('15:00')
    fireEvent.change(date, { target: { value: '2026-12-20' } })
    fireEvent.change(time, { target: { value: '09:30' } })
    await user.click(within(panel).getByRole('button', { name: 'Save deadline' }))
    await waitFor(() => expect(patches()).toHaveLength(3))
    expect(patches()[2]).toEqual({ due_at: '2026-12-20T09:30:00.000Z' })

    await user.click(await within(panel).findByRole('button', { name: 'Clear deadline' }))
    await waitFor(() => expect(patches()).toHaveLength(4))
    expect(patches()[3]).toEqual({ due_at: null })
  })

  it('removes a card, and brings it back from Removed cards', async () => {
    const user = userEvent.setup()
    const server = renderBoard({
      route: '/operations?card=tsk_2',
      routes: { 'GET operations/cards/tsk_2/history': { body: { data: [] } } },
    })

    const panel = await screen.findByRole('dialog', { name: 'Restock towels' })
    await user.click(within(panel).getByRole('button', { name: 'Remove card' }))

    await waitFor(() => expect(server.callsTo('DELETE', 'operations/cards/tsk_2')).toHaveLength(1))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(within(column('To do')).queryByRole('article', { name: 'Restock towels' })).not.toBeInTheDocument()
    expect(await screen.findByText('Card removed')).toBeInTheDocument()

    await user.click(await screen.findByRole('button', { name: 'Removed cards (1)' }))
    const removed = await screen.findByRole('dialog', { name: 'Removed cards' })
    const item = await within(removed).findByTestId('ops-removed-card')
    expect(item).toHaveTextContent('Restock towels')
    expect(item).toHaveTextContent('Removed by Ana Ferreira')

    await user.click(within(item).getByRole('button', { name: 'Restore Restock towels' }))

    await waitFor(() => expect(server.callsTo('POST', 'operations/cards/tsk_2/restore')).toHaveLength(1))
    expect(await screen.findByText('Card restored')).toBeInTheDocument()
    expect(await within(column('To do')).findByRole('article', { name: 'Restock towels' })).toBeInTheDocument()
  })

  it('shows the history of a card, with what the bots said and where it came from, and undoes a change', async () => {
    const user = userEvent.setup()
    const changes: CardChange[] = [
      {
        id: 'chg_2',
        task_id: 'tsk_1',
        at: '2026-12-18T09:30:00Z',
        actor: { type: 'agent', id: 'p1', name: 'Lina', agent: LINA },
        action: 'labels_changed',
        summary: 'Labelled maintenance',
        reason: 'The guest says the shower is leaking.',
        before: { labels: ['guest request'] },
        after: { labels: ['guest request', 'maintenance'] },
        source: { type: 'message', id: 'msg_1', label: 'Message from Maria Silva', url: '/inbox?conversation=cnv_1' },
        can_undo: true,
        undone_at: null,
      },
      {
        id: 'chg_1',
        task_id: 'tsk_1',
        at: '2026-12-18T09:00:00Z',
        actor: { type: 'agent', id: 'p1', name: 'Lina', agent: LINA },
        action: 'created',
        summary: 'Added from a guest message',
        reason: 'Maria reported a leak in the shower.',
        before: null,
        after: { column: 'todo', priority: 'urgent' },
        source: { type: 'reservation', id: 'res_1', label: 'Booking HMABC123', url: '/app/reservations?search=HMABC123' },
        can_undo: false,
        undone_at: null,
      },
    ]
    const server = renderBoard({
      route: '/operations?card=tsk_1',
      routes: {
        'GET operations/cards/tsk_1/history': { body: { data: changes } },
        'POST operations/changes/chg_2/undo': { body: { data: { ...LEAK, labels: ['guest request'] } } },
      },
    })

    const panel = await screen.findByRole('dialog', { name: 'Fix the shower leak' })
    const [labelled, added] = (await within(panel).findAllByTestId('ops-change')) as [HTMLElement, HTMLElement]

    expect(labelled).toHaveTextContent('Labelled maintenance')
    expect(labelled).toHaveTextContent('Lina (bot)')
    expect(within(labelled).getByText('The guest says the shower is leaking.')).toBeInTheDocument()
    expect(within(labelled).getByText('guest request', { selector: '.ops-change__before' })).toBeInTheDocument()
    expect(within(labelled).getByText('guest request, maintenance', { selector: '.ops-change__after' })).toBeInTheDocument()
    expect(within(labelled).getByRole('link', { name: 'Message from Maria Silva' })).toHaveAttribute('href', '/inbox?conversation=cnv_1')

    // The app's own base is the router's to add.
    expect(within(added).getByRole('link', { name: 'Booking HMABC123' })).toHaveAttribute('href', '/reservations?search=HMABC123')
    expect(within(added).getByText('Maria reported a leak in the shower.')).toBeInTheDocument()
    expect(within(added).queryByRole('button', { name: /^Undo/ })).not.toBeInTheDocument()

    // The card's booking and conversation are linked too.
    expect(within(panel).getByRole('link', { name: /Booking HMABC123, Maria Silva/ })).toHaveAttribute('href', '/reservations?search=HMABC123')
    expect(within(panel).getByRole('link', { name: 'Guest conversation' })).toHaveAttribute('href', '/inbox?conversation=cnv_1')

    const boardReads = server.callsTo('GET', 'operations/board').length
    await user.click(within(labelled).getByRole('button', { name: 'Undo: Labelled maintenance' }))

    await waitFor(() => expect(server.callsTo('POST', 'operations/changes/chg_2/undo')).toHaveLength(1))
    expect(await screen.findByText('Change undone')).toBeInTheDocument()
    await waitFor(() => expect(server.callsTo('GET', 'operations/board').length).toBeGreaterThan(boardReads))
    await waitFor(() => expect(server.callsTo('GET', 'operations/cards/tsk_1/history').length).toBeGreaterThan(1))
  })

  it('says so when a change can no longer be undone', async () => {
    const user = userEvent.setup()
    renderBoard({
      route: '/operations?card=tsk_1',
      routes: {
        'GET operations/cards/tsk_1/history': {
          body: {
            data: [
              {
                id: 'chg_9',
                task_id: 'tsk_1',
                at: '2026-12-18T09:30:00Z',
                actor: { type: 'agent', id: 'p1', name: 'Lina', agent: LINA },
                action: 'moved',
                summary: 'Moved to Blocked',
                reason: 'Waiting for the plumber.',
                before: { column: 'todo' },
                after: { column: 'blocked' },
                source: null,
                can_undo: true,
                undone_at: null,
              },
            ],
          },
        },
        'POST operations/changes/chg_9/undo': { status: 409, body: { message: 'The card has changed since.' } },
      },
    })

    const panel = await screen.findByRole('dialog', { name: 'Fix the shower leak' })
    const change = await within(panel).findByTestId('ops-change')
    expect(within(change).getByText('To do', { selector: '.ops-change__before' })).toBeInTheDocument()
    expect(within(change).getByText('Blocked', { selector: '.ops-change__after' })).toBeInTheDocument()

    await user.click(within(change).getByRole('button', { name: 'Undo: Moved to Blocked' }))

    expect(await within(change).findByRole('alert')).toHaveTextContent('The card has changed since.')
  })

  it('asks the board for the filters chosen', async () => {
    const user = userEvent.setup()
    const server = renderBoard()

    await screen.findByRole('region', { name: 'To do' })
    await user.selectOptions(screen.getByLabelText('Property'), 'p1')
    await user.selectOptions(screen.getByLabelText('Label'), 'maintenance')
    await user.selectOptions(screen.getByLabelText('Bot'), 'p1')
    await user.type(screen.getByLabelText('Search'), 'shower')

    await waitFor(() => {
      const last = server.callsTo('GET', 'operations/board').at(-1)
      expect(Object.fromEntries(last?.query ?? [])).toEqual({ property_id: 'p1', label: 'maintenance', agent_id: 'p1', q: 'shower' })
    })

    await user.click(screen.getByRole('button', { name: 'Clear filters' }))
    expect(screen.getByLabelText('Search')).toHaveValue('')
    expect(screen.getByLabelText('Property')).toHaveValue('')
    expect(screen.getByLabelText('Label')).toHaveValue('')
    expect(screen.getByLabelText('Bot')).toHaveValue('')
  })

  it('reads the filters from the address', async () => {
    const server = renderBoard({ route: '/operations?property=p2&label=supplies&bot=p2&q=towels' })

    await screen.findByRole('region', { name: 'To do' })
    expect(Object.fromEntries(server.callsTo('GET', 'operations/board')[0]?.query ?? [])).toEqual({
      property_id: 'p2',
      label: 'supplies',
      agent_id: 'p2',
      q: 'towels',
    })
    expect(screen.getByLabelText('Search')).toHaveValue('towels')
  })

  it('lets a manager switch the bots off for the board', async () => {
    const user = userEvent.setup()
    const server = renderBoard({
      routes: { 'PUT operations/settings': { body: { data: { bots_enabled: false, can_manage: true } } } },
    })

    const toggle = await screen.findByRole('switch', { name: 'Bots manage this board' })
    expect(toggle).toBeChecked()

    await user.click(toggle)

    await waitFor(() => expect(server.callsTo('PUT', 'operations/settings')).toHaveLength(1))
    expect(server.callsTo('PUT', 'operations/settings')[0]?.body).toEqual({ bots_enabled: false })
    await waitFor(() => expect(toggle).not.toBeChecked())
    expect(screen.getByText(/the bots leave the board alone/)).toBeInTheDocument()
  })

  it('only tells somebody who cannot manage the board whether the bots are on', async () => {
    renderBoard({ canManage: false })

    expect(await screen.findByText(/The bots manage this board: every change they make says why/)).toBeInTheDocument()
    expect(screen.queryByRole('switch')).not.toBeInTheDocument()
  })

  it('lets somebody with their own work only move their cards, and nothing more', async () => {
    renderBoard({ permissions: ['tasks.view_own', 'tasks.update'] })

    await screen.findByRole('region', { name: 'To do' })
    expect(screen.getByRole('combobox', { name: 'Move Restock towels to' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Removed cards/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Add card' })).not.toBeInTheDocument()
    // Not into Done without the right to complete a task.
    expect(
      within(screen.getByRole('combobox', { name: 'Move Restock towels to' }))
        .getAllByRole('option')
        .map((option) => option.textContent),
    ).not.toContain('Done')
  })

  it('adds a card', async () => {
    const user = userEvent.setup()
    const server = renderBoard({
      routes: {
        'POST operations/cards': (call) => ({
          status: 201,
          body: { data: { ...TOWELS, id: 'tsk_9', reference: 'OPS-109', title: (call.body as { title: string }).title, labels: [] } },
        }),
      },
    })

    await user.click(await screen.findByRole('button', { name: 'Add card' }))
    const dialog = await screen.findByRole('dialog', { name: 'Add a card' })
    await user.type(within(dialog).getByLabelText(/What needs doing/), 'Check the boiler')
    await user.selectOptions(within(dialog).getByLabelText('Property'), 'p1')
    await user.type(within(dialog).getByLabelText('Add a label'), 'Heating{Enter}')
    await user.click(within(dialog).getByRole('button', { name: 'Add card' }))

    await waitFor(() => expect(server.callsTo('POST', 'operations/cards')).toHaveLength(1))
    expect(server.callsTo('POST', 'operations/cards')[0]?.body).toMatchObject({
      title: 'Check the boiler',
      column: 'todo',
      property_id: 'p1',
      priority: 'normal',
      labels: ['heating'],
    })
    expect(await screen.findByText('Card added')).toBeInTheDocument()
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Add a card' })).not.toBeInTheDocument())
  })

  it('shows one column at a time on a phone, picked with the switcher', async () => {
    vi.stubGlobal('matchMedia', windowWidth(390))
    const user = userEvent.setup()
    renderBoard()

    const switcher = await screen.findByRole('radiogroup', { name: 'Column shown' })
    expect(within(switcher).getByRole('radio', { name: /To do/ })).toHaveAttribute('aria-checked', 'true')
    expect(column('To do')).toHaveClass('is-active')

    await user.click(within(switcher).getByRole('radio', { name: /Blocked/ }))

    expect(within(switcher).getByRole('radio', { name: /Blocked/ })).toHaveAttribute('aria-checked', 'true')
    expect(column('Blocked')).toHaveClass('is-active')
    expect(column('To do')).not.toHaveClass('is-active')

    // No dragging on a phone: Move to does it.
    expect(within(column('In progress')).getByRole('article', { name: 'Replace the key box' })).toHaveAttribute('draggable', 'false')

    await user.keyboard('{ArrowRight}')
    expect(column('Done')).toHaveClass('is-active')
  })

  it('opens the card named in the address once the board has it', async () => {
    renderBoard({
      route: '/operations?card=tsk_3',
      routes: { 'GET operations/cards/tsk_3/history': { body: { data: [] } } },
    })

    const panel = await screen.findByRole('dialog', { name: 'Replace the key box' })
    expect(within(panel).getByRole('button', { name: /Chat with Lina about Replace the key box/ })).toBeInTheDocument()
    expect(within(panel).getByRole('button', { name: /Chat with Otto about Replace the key box/ })).toBeInTheDocument()
    expect(within(panel).getByRole('combobox', { name: 'Column' })).toHaveValue('in_progress')
  })

  it('finds a card the bots removed, from its link', async () => {
    const removedCard = { ...KEYS, removed_at: '2026-12-18T08:00:00Z', removed_by: { type: 'agent' as const, name: 'Lina' } }
    renderBoard({
      route: '/operations?card=tsk_3',
      routes: {
        ...liveBoard(CARDS.filter((candidate) => candidate.id !== KEYS.id), [removedCard]),
        'GET operations/cards/tsk_3/history': { body: { data: [] } },
      },
    })

    const panel = await screen.findByRole('dialog', { name: 'Replace the key box' })
    expect(await within(panel).findByText(/Removed by Lina/)).toBeInTheDocument()
    expect(within(panel).getByRole('button', { name: 'Restore card' })).toBeInTheDocument()
  })
})
