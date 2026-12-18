import { describe, expect, it } from 'vitest'
import {
  appPath,
  dropMove,
  movesFor,
  patchCardInBoard,
  replaceCardInBoard,
  type BoardCard,
  type ColumnKey,
} from '@/api/operationsBoard'
import {
  changeRows,
  deadlineFrom,
  deadlineInputs,
  deadlineOf,
  labelTone,
  LABELS_PER_CARD,
  normaliseLabel,
  withLabel,
  withoutLabel,
} from '@/components/operations/cardFacts'
import { boardOf, CARDS, KEYS, LEAK, NOW, TOWELS } from '@/test/operationsBoard'

const where = (board: ReturnType<typeof boardOf>['data'], id: string) =>
  board.columns.find((column) => column.cards.some((card) => card.id === id))?.key

describe('a deadline on a card', () => {
  const on = (due_at: string | null, column: ColumnKey = 'todo') => deadlineOf({ ...TOWELS, due_at, column }, NOW)

  it('is red once it has passed', () => {
    expect(on('2026-12-18T08:30:00Z')).toMatchObject({ tone: 'overdue', text: 'Overdue since 08:30' })
    expect(on('2026-12-17T16:00:00Z')?.tone).toBe('overdue')
    expect(on('2026-12-17T16:00:00Z')?.text).toMatch(/^Overdue since /)
    // Since a day, not a time, when it was due before today.
    expect(on('2026-12-17T16:00:00Z')?.text).not.toBe('Overdue since 16:00')
  })

  it('is amber later today, and plain after that', () => {
    expect(on('2026-12-18T15:00:00Z')).toMatchObject({ tone: 'today', text: 'Due today 15:00' })
    expect(on('2026-12-19T09:00:00Z')).toMatchObject({ tone: 'upcoming', text: 'Due tomorrow 09:00' })
    expect(on('2026-12-24T09:00:00Z')?.tone).toBe('upcoming')
  })

  it('is history on a finished card, not a warning', () => {
    expect(on('2026-12-16T12:00:00Z', 'done')?.tone).toBe('done')
  })

  it('is nothing without a date', () => {
    expect(on(null)).toBeNull()
  })

  it('is read and written on the property clock', () => {
    // New York is five hours behind in December.
    expect(deadlineInputs('2026-12-18T15:00:00Z', 'America/New_York')).toEqual({ date: '2026-12-18', time: '10:00' })
    expect(deadlineFrom('2026-12-20', '09:30', 'America/New_York')).toBe('2026-12-20T14:30:00.000Z')
    expect(deadlineFrom('2026-12-20', '', 'Europe/Lisbon')).toBe('2026-12-20T12:00:00.000Z')
    expect(deadlineFrom('', '09:30', 'Europe/Lisbon')).toBeNull()
  })
})

describe('labels', () => {
  it('are kept as the server keeps them', () => {
    expect(normaliseLabel('  Guest   Request ')).toBe('guest request')
    expect(normaliseLabel('x'.repeat(60))).toHaveLength(40)
  })

  it('are added once, and never past the most a card holds', () => {
    expect(withLabel(['supplies'], 'Linen')).toEqual(['supplies', 'linen'])
    expect(withLabel(['supplies'], ' SUPPLIES ')).toEqual(['supplies'])
    expect(withLabel(['supplies'], '   ')).toEqual(['supplies'])

    const full = Array.from({ length: LABELS_PER_CARD }, (_, index) => `label ${index}`)
    expect(withLabel(full, 'one more')).toBe(full)
    expect(withoutLabel(['a', 'b'], 'a')).toEqual(['b'])
  })

  it('keep their colour: red only for overdue and urgent', () => {
    expect(labelTone('Overdue')).toBe('rose')
    expect(labelTone('urgent')).toBe('rose')
    expect(labelTone('maintenance')).toBe('orange')
    expect(labelTone('balcony door')).toBe(labelTone('Balcony  door'))
    expect(['sky', 'indigo', 'emerald', 'orange', 'slate', 'zinc']).toContain(labelTone('balcony door'))
  })
})

describe('a change in words', () => {
  it('names what changed, before and after, and leaves out what did not', () => {
    expect(
      changeRows(
        {
          before: { column: 'todo', labels: ['wifi'], priority: 'normal', title: 'Router' },
          after: { column: 'blocked', labels: ['wifi', 'urgent'], priority: 'urgent', title: 'Router' },
        },
        {},
      ),
    ).toEqual([
      { field: 'Column', before: 'To do', after: 'Blocked' },
      { field: 'Labels', before: 'wifi', after: 'wifi, urgent' },
      { field: 'Priority', before: 'Normal', after: 'Urgent' },
    ])
  })

  it('names bots and properties, and says none for nothing', () => {
    const names: Record<string, string> = { p1: 'Lina', p2: 'Otto' }

    expect(
      changeRows(
        { before: { responsible_agents: [], property_id: 'p1' }, after: { responsible_agents: ['p1', 'p2'], property_id: 'p2' } },
        { agentName: (id) => names[id], propertyName: (id) => (id === 'p1' ? 'Seaside Loft' : 'City Studio') },
      ),
    ).toEqual([
      { field: 'Bots', before: 'none', after: 'Lina, Otto' },
      { field: 'Property', before: 'Seaside Loft', after: 'City Studio' },
    ])
  })
})

describe('moving cards', () => {
  it('follows the life of a task', () => {
    expect(movesFor({ column: 'todo' }, true)).toEqual(['in_progress', 'blocked', 'done'])
    expect(movesFor({ column: 'in_progress' }, true)).toEqual(['blocked', 'done'])
    expect(movesFor({ column: 'blocked' }, true)).toEqual(['todo', 'in_progress', 'done'])
    expect(movesFor({ column: 'done' }, true)).toEqual([])
    // Done only for somebody who may complete a task.
    expect(movesFor({ column: 'todo' }, false)).toEqual(['in_progress', 'blocked'])
  })

  it('makes a drop into a move only where the card may go', () => {
    const board = boardOf(CARDS).data

    expect(dropMove(board, KEYS.id, 'blocked', true)).toEqual({ card: KEYS, to: 'blocked' })
    expect(dropMove(board, KEYS.id, 'todo', true)).toBeNull()
    expect(dropMove(board, KEYS.id, 'in_progress', true)).toBeNull()
    expect(dropMove(board, KEYS.id, 'done', false)).toBeNull()
    expect(dropMove(board, 'tsk_missing', 'blocked', true)).toBeNull()
    expect(dropMove(board, KEYS.id, 'nowhere', true)).toBeNull()
  })

  it('shows an edit at once, and the server copy after', () => {
    const board = boardOf(CARDS).data

    const moved = patchCardInBoard(board, TOWELS.id, { column: 'blocked', labels: ['linen'], priority: 'high' })
    expect(where(moved, TOWELS.id)).toBe('blocked')
    const edited = moved.columns.flatMap((column) => column.cards).find((card) => card.id === TOWELS.id) as BoardCard
    expect(edited).toMatchObject({ labels: ['linen'], priority: 'high', priority_label: 'High', column: 'blocked' })

    const server: BoardCard = { ...TOWELS, column: 'in_progress', title: 'Restock towels and linen' }
    const replaced = replaceCardInBoard(moved, server)
    expect(where(replaced, TOWELS.id)).toBe('in_progress')
    expect(replaced.columns.flatMap((column) => column.cards).find((card) => card.id === TOWELS.id)?.title).toBe(
      'Restock towels and linen',
    )

    const removed = replaceCardInBoard(board, { ...LEAK, removed_at: NOW.toISOString() })
    expect(where(removed, LEAK.id)).toBeUndefined()
  })
})

describe('links from a card', () => {
  it('open in the app without its base', () => {
    expect(appPath('/inbox?conversation=cnv_1')).toBe('/inbox?conversation=cnv_1')
    expect(appPath('/app/reservations?search=HMABC123')).toBe('/reservations?search=HMABC123')
    expect(appPath(`${window.location.origin}/app/operations?card=tsk_1#history`)).toBe('/operations?card=tsk_1#history')
    expect(appPath('https://example.com/hosting/reservations')).toBe('https://example.com/hosting/reservations')
  })
})
