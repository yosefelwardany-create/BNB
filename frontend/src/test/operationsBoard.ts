import { COLUMNS, type AgentRef, type Board, type BoardCard, type CardInput } from '@/api/operationsBoard'
import { page, stubApi, type StubbedCall } from '@/test/server'
import { session } from '@/test/fixtures'

/**
 * The Operations board as the API sends it, for the board's tests: two
 * properties, each with its bot, and a card or two in every column.
 *
 * `liveBoard` answers like the server would, keeping what was changed, so a
 * board read again after a move shows the move rather than the stub's
 * original.
 */

/** The tests' "now": 10:00 in Lisbon, which is UTC in December. */
export const NOW = new Date('2026-12-18T10:00:00Z')

export const LINA: AgentRef = {
  id: 'p1',
  name: 'Lina',
  property_id: 'p1',
  property_name: 'Seaside Loft',
  avatar_url: null,
  avatar: null,
  initials: 'L',
  color: '#2f855a',
  enabled: true,
}

export const OTTO: AgentRef = {
  id: 'p2',
  name: 'Otto',
  property_id: 'p2',
  property_name: 'City Studio',
  avatar_url: null,
  avatar: null,
  initials: 'O',
  color: null,
  enabled: true,
}

const LOFT = { id: 'p1', name: 'Seaside Loft', timezone: 'Europe/Lisbon' }
const STUDIO = { id: 'p2', name: 'City Studio', timezone: 'Europe/Lisbon' }

export function card(overrides: Partial<BoardCard> = {}): BoardCard {
  return {
    id: 'tsk_0',
    reference: 'OPS-100',
    title: 'A card',
    description: null,
    status: 'pending',
    priority: 'normal',
    priority_label: 'Normal',
    property_id: LOFT.id,
    property: LOFT,
    reservation: null,
    conversation: null,
    source: null,
    assignee: null,
    due_at: null,
    column: 'todo',
    labels: [],
    responsible_agents: [],
    managed_by_agents: false,
    removed_at: null,
    removed_by: null,
    last_change: null,
    ...overrides,
  }
}

/** Overdue since yesterday, labelled, urgent, and looked after by Lina. */
export const LEAK = card({
  id: 'tsk_1',
  reference: 'OPS-101',
  title: 'Fix the shower leak',
  priority: 'urgent',
  priority_label: 'Urgent',
  due_at: '2026-12-17T16:00:00Z',
  labels: ['guest request', 'maintenance'],
  responsible_agents: [LINA],
  managed_by_agents: true,
  reservation: {
    id: 'res_1',
    confirmation_code: 'HMABC123',
    guest_name: 'Maria Silva',
    check_in_date: '2026-12-16',
    check_out_date: '2026-12-20',
    status: 'confirmed',
    url: '/reservations?search=HMABC123',
  },
  conversation: { id: 'cnv_1', url: '/inbox?conversation=cnv_1' },
  last_change: {
    at: '2026-12-18T09:30:00Z',
    actor: { type: 'agent', id: 'p1', name: 'Lina', agent: LINA },
    summary: 'Labelled maintenance',
  },
})

/** Due later today, at the other property, assigned to a person. */
export const TOWELS = card({
  id: 'tsk_2',
  reference: 'OPS-102',
  title: 'Restock towels',
  property_id: STUDIO.id,
  property: STUDIO,
  due_at: '2026-12-18T15:00:00Z',
  labels: ['supplies'],
  assignee: { id: 'usr_2', name: 'Rui Costa' },
})

/** Under way, with both bots on it. */
export const KEYS = card({
  id: 'tsk_3',
  reference: 'OPS-103',
  title: 'Replace the key box',
  status: 'in_progress',
  column: 'in_progress',
  responsible_agents: [LINA, OTTO],
  managed_by_agents: true,
})

export const ROUTER = card({
  id: 'tsk_4',
  reference: 'OPS-104',
  title: 'Wifi router down',
  status: 'blocked',
  column: 'blocked',
  labels: ['wifi'],
})

export const CLEAN = card({
  id: 'tsk_5',
  reference: 'OPS-105',
  title: 'Deep clean after checkout',
  status: 'completed',
  column: 'done',
  due_at: '2026-12-16T12:00:00Z',
})

export const CARDS = [LEAK, TOWELS, KEYS, ROUTER, CLEAN]

export function boardOf(cards: BoardCard[], extra: Partial<Board> = {}): { data: Board } {
  return {
    data: {
      columns: COLUMNS.map((column) => {
        const inColumn = cards.filter((candidate) => candidate.column === column.key)

        return { key: column.key, label: column.label, cards: inColumn, count: inColumn.length, truncated: false }
      }),
      labels: ['guest request', 'maintenance', 'supplies', 'wifi'],
      agents: [LINA, OTTO],
      bots_enabled: true,
      removed_count: 0,
      ...extra,
    },
  }
}

type Routes = NonNullable<Parameters<typeof stubApi>[0]>

/**
 * A board that keeps its changes: moves and edits (PATCH), removals
 * (DELETE) and restores land in what the next read returns.
 */
export function liveBoard(initial: BoardCard[] = CARDS, removedAtStart: BoardCard[] = []): Routes {
  let cards = initial
  let removed = removedAtStart
  const routes: Routes = {
    'GET operations/board': () => ({ body: boardOf(cards, { removed_count: removed.length }) }),
    'GET operations/removed': () => ({ body: { data: removed } }),
  }

  for (const original of [...initial, ...removedAtStart]) {
    const id = original.id

    routes[`PATCH operations/cards/${id}`] = (call: StubbedCall) => {
      const changes = call.body as CardInput
      cards = cards.map((candidate) => (candidate.id === id ? { ...candidate, ...changes } : candidate))

      return { body: { data: cards.find((candidate) => candidate.id === id) } }
    }

    routes[`DELETE operations/cards/${id}`] = () => {
      const gone = cards.find((candidate) => candidate.id === id)
      if (gone === undefined) return { status: 409, body: { message: 'This card was already removed.' } }

      const marked: BoardCard = { ...gone, removed_at: NOW.toISOString(), removed_by: { type: 'user', name: 'Ana Ferreira' } }
      cards = cards.filter((candidate) => candidate.id !== id)
      removed = [marked, ...removed]

      return { body: { data: marked } }
    }

    routes[`POST operations/cards/${id}/restore`] = () => {
      const back = removed.find((candidate) => candidate.id === id)
      if (back === undefined) return { status: 409, body: { message: 'This card is not removed.' } }

      const restored: BoardCard = { ...back, removed_at: null, removed_by: null }
      removed = removed.filter((candidate) => candidate.id !== id)
      cards = [restored, ...cards]

      return { body: { data: restored } }
    }
  }

  return routes
}

export const EVERYTHING = ['tasks.view', 'tasks.update', 'tasks.create', 'tasks.complete']

/** The routes every board needs: the session, the properties and their colours, the setting. */
export function boardRoutes(permissions: string[] = EVERYTHING, canManage = true): Routes {
  return {
    'GET auth/me': { body: session({ permissions }) },
    'GET unit-colors': { body: { data: { properties: { p1: '#2f855a' }, listings: {} } } },
    'GET properties': { body: page([LOFT, STUDIO]) },
    'GET operations/settings': { body: { data: { bots_enabled: true, can_manage: canManage } } },
  }
}

/** A drag's data, as the browser would carry it between the drag events. */
export function dragData() {
  const store = new Map<string, string>()

  return {
    dropEffect: 'none',
    effectAllowed: 'all',
    setData: (type: string, value: string) => void store.set(type, value),
    getData: (type: string) => store.get(type) ?? '',
  }
}

/** A window this narrow or wider, answering the board's phone query. */
export function windowWidth(width: number) {
  return (query: string) => {
    const max = /max-width:\s*(\d+)px/.exec(query)
    const min = /min-width:\s*(\d+)px/.exec(query)
    const matches = (max === null || width <= Number(max[1])) && (min === null || width >= Number(min[1])) && (max !== null || min !== null)

    return {
      matches,
      media: query,
      onchange: null,
      addEventListener: () => {},
      removeEventListener: () => {},
      addListener: () => {},
      removeListener: () => {},
      dispatchEvent: () => false,
    } as unknown as MediaQueryList
  }
}
