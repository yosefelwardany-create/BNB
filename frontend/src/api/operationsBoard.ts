import { keepPreviousData, queryOptions, useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query'
import { api } from '@/api/client'
import { FRESH } from '@/api/queries'

/**
 * The Operations board the bots manage (`/operations/...`).
 *
 * Cards are the existing tasks, in four columns. The property bots add, move,
 * label and remove cards from guest messages and bookings; people edit them by
 * hand. Every change, by a bot or a person, is a CardChange with who made it,
 * why, and the conversation or booking it came from, and most can be undone.
 * Nothing here sends anything to a guest.
 *
 * Kept apart from `types.ts` so the feature reads in one place.
 */

export type ColumnKey = 'todo' | 'in_progress' | 'blocked' | 'done'

/** The board's columns, in the order a job moves through them. */
export const COLUMNS: { key: ColumnKey; label: string }[] = [
  { key: 'todo', label: 'To do' },
  { key: 'in_progress', label: 'In progress' },
  { key: 'blocked', label: 'Blocked' },
  { key: 'done', label: 'Done' },
]

export function isColumnKey(value: unknown): value is ColumnKey {
  return COLUMNS.some((column) => column.key === value)
}

export function columnLabel(key: string | null | undefined): string {
  return COLUMNS.find((column) => column.key === key)?.label ?? (key ?? '')
}

export const PRIORITIES: { value: string; label: string }[] = [
  { value: 'low', label: 'Low' },
  { value: 'normal', label: 'Normal' },
  { value: 'high', label: 'High' },
  { value: 'urgent', label: 'Urgent' },
]

/** A bot, as cards, changes and filters name it. One per property. */
export interface AgentRef {
  /** The agent's id as the Agents API uses it: its property's id. */
  id: string
  /** The bot's name, or "Unnamed agent", as the Agents screen calls it. */
  name: string
  /** What its chat and history call it: its name, else "<property> agent". */
  display_name?: string
  property_id: string | null
  property_name: string | null
  avatar_url: string | null
  /** The face chosen from the picker, drawn before the linked image. */
  avatar?: string | null
  /** Never empty: from the bot's name, else its property's. */
  initials: string
  /** The property's colour, where it has one. */
  color: string | null
  /** The agent is switched on. */
  enabled?: boolean
}

/** What a chat with the bot calls it, the name its own answers use. */
export function botDisplayName(agent: AgentRef): string {
  return agent.display_name ?? agent.name
}

export interface Actor {
  type: 'agent' | 'user' | 'system'
  id: string | null
  name: string
  agent: AgentRef | null
}

/** Where a change came from: an app address such as /inbox?conversation=<id>. */
export interface CardSource {
  type: 'conversation' | 'reservation' | 'task' | 'message'
  id: string
  label: string
  url: string
}

export interface BoardCard {
  id: string
  reference: string
  title: string
  description: string | null
  kind?: string
  kind_label?: string
  status: string
  status_label?: string
  priority: string
  priority_label?: string
  priority_colour?: string
  property_id: string | null
  property?: { id: string; name: string; timezone?: string | null; color?: string | null } | null
  reservation_id?: string | null
  /** The booking, for somebody who may see bookings. */
  reservation?: {
    id: string
    confirmation_code: string | null
    guest_name: string | null
    check_in_date: string | null
    check_out_date: string | null
    status: string | null
    url: string
  } | null
  /** The guest thread the card came from, for somebody who may read the inbox. */
  conversation?: { id: string; url: string } | null
  /** Where the card came from. */
  source?: CardSource | null
  assignee?: { id: string; name: string } | null
  due_at: string | null
  is_overdue?: boolean
  column: ColumnKey
  labels: string[]
  responsible_agents: AgentRef[]
  /** A bot created it or is responsible for it. */
  managed_by_agents: boolean
  removed_at: string | null
  removed_by: { type: 'agent' | 'user'; name: string } | null
  last_change: { at: string; actor: Actor; summary: string } | null
  created_at?: string
  updated_at?: string
}

export interface BoardColumn {
  key: ColumnKey
  label: string
  cards: BoardCard[]
  /** Every card in the column, when more were found than sent. */
  count?: number
  /** Only the first cards were sent. */
  truncated?: boolean
}

export interface Board {
  columns: BoardColumn[]
  /** Labels in use, for the filter. */
  labels: string[]
  /** The bots that appear on cards. */
  agents: AgentRef[]
  bots_enabled: boolean
  /** Cards removed in the last 30 days. */
  removed_count: number
}

export type ChangeAction =
  | 'created'
  | 'removed'
  | 'restored'
  | 'moved'
  | 'labels_changed'
  | 'deadline_set'
  | 'deadline_changed'
  | 'deadline_cleared'
  | 'updated'
  | 'undone'

export interface CardChange {
  id: string
  task_id: string
  at: string
  actor: Actor
  action: ChangeAction
  summary: string
  /** The bot's why, in plain words. */
  reason: string | null
  before: Record<string, unknown> | null
  after: Record<string, unknown> | null
  source: CardSource | null
  can_undo: boolean
  undone_at: string | null
  /** On an "undone" record: the change it undid. */
  undoes_change_id?: string | null
  /** The bot rule that made it ("problem_report"); null for people. */
  rule?: string | null
}

export interface ChatMessage {
  role: 'user' | 'assistant'
  content: string
  at: string
}

export interface ChatReply {
  reply: string
  agent: AgentRef
  at: string
  /** "card" when it was put together from the card's own facts, without AI. */
  answered_from?: 'ai' | 'card'
}

export interface BoardSettings {
  bots_enabled: boolean
  can_manage: boolean
}

export interface BoardFilters {
  property_id?: string
  label?: string
  agent_id?: string
  q?: string
}

/** A person's edit, or a new card: only the fields being set. */
export interface CardInput {
  title?: string
  description?: string | null
  column?: ColumnKey
  labels?: string[]
  due_at?: string | null
  priority?: string
  property_id?: string | null
}

type One<T> = { data: T }

const ROOT = 'operations-board'

export const boardKeys = {
  all: [ROOT] as const,
  boards: [ROOT, 'board'] as const,
  board: (filters: BoardFilters) => [ROOT, 'board', filters] as const,
  history: (taskId: string) => [ROOT, 'history', taskId] as const,
  histories: [ROOT, 'history'] as const,
  removed: [ROOT, 'removed'] as const,
  settings: [ROOT, 'settings'] as const,
  chat: (taskId: string, agentId: string) => [ROOT, 'chat', taskId, agentId] as const,
}

/** Only the filters that are set, so an empty one does not reach the address or the key. */
export function activeFilters(filters: BoardFilters): BoardFilters {
  const result: BoardFilters = {}
  if (filters.property_id) result.property_id = filters.property_id
  if (filters.label) result.label = filters.label
  if (filters.agent_id) result.agent_id = filters.agent_id
  if (filters.q?.trim()) result.q = filters.q.trim()

  return result
}

export const boardQuery = (filters: BoardFilters) => {
  const set = activeFilters(filters)

  return queryOptions({
    queryKey: boardKeys.board(set),
    queryFn: () => api.get<One<Board>>('operations/board', { ...set }),
    // The bots change the board behind the person's back, so it is read
    // again when they come back to the window and once a minute while open.
    staleTime: FRESH.live,
    refetchOnWindowFocus: true,
    refetchInterval: 60_000,
    // Changing a filter keeps the board on screen until the answer arrives.
    placeholderData: keepPreviousData,
  })
}

export function useBoard(filters: BoardFilters) {
  return useQuery(boardQuery(filters))
}

export function useCardHistory(taskId: string | null) {
  return useQuery({
    queryKey: boardKeys.history(taskId ?? ''),
    queryFn: () => api.get<One<CardChange[]>>(`operations/cards/${taskId}/history`),
    enabled: taskId !== null,
    staleTime: FRESH.live,
  })
}

export function useRemovedCards(enabled: boolean) {
  return useQuery({
    queryKey: boardKeys.removed,
    queryFn: () => api.get<One<BoardCard[]>>('operations/removed'),
    enabled,
    staleTime: FRESH.live,
  })
}

export function useBoardSettings() {
  return useQuery({
    queryKey: boardKeys.settings,
    queryFn: () => api.get<One<BoardSettings>>('operations/settings'),
    staleTime: FRESH.list,
    retry: false,
  })
}

export function useCardChat(taskId: string, agentId: string, enabled: boolean) {
  return useQuery({
    queryKey: boardKeys.chat(taskId, agentId),
    queryFn: () => api.get<One<{ messages: ChatMessage[] }>>(`operations/cards/${taskId}/chat`, { agent_id: agentId }),
    enabled,
    staleTime: FRESH.live,
  })
}

// ---------------------------------------------------------------------------
// Changes

/**
 * Other screens that show the same tasks: the old task list, today's
 * turnovers. Marked stale so they are read again when next opened.
 */
function refreshElsewhere(client: QueryClient) {
  void client.invalidateQueries({ queryKey: ['tasks'] })
  void client.invalidateQueries({ queryKey: ['task-board'] })
  void client.invalidateQueries({ queryKey: ['turnovers'] })
}

function refreshBoard(client: QueryClient, taskId?: string) {
  void client.invalidateQueries({ queryKey: boardKeys.boards })
  void client.invalidateQueries({ queryKey: boardKeys.removed })
  void client.invalidateQueries({ queryKey: taskId === undefined ? boardKeys.histories : boardKeys.history(taskId) })
  refreshElsewhere(client)
}

type BoardSnapshot = [readonly unknown[], One<Board> | undefined][]

/** Every board on screen with `change` applied, and what they were before. */
async function changeBoards(client: QueryClient, change: (board: Board) => Board): Promise<BoardSnapshot> {
  await client.cancelQueries({ queryKey: boardKeys.boards })
  const before = client.getQueriesData<One<Board>>({ queryKey: boardKeys.boards })

  client.setQueriesData<One<Board>>({ queryKey: boardKeys.boards }, (current) =>
    current === undefined ? current : { data: change(current.data) },
  )

  return before
}

function putBack(client: QueryClient, snapshot: BoardSnapshot | undefined) {
  for (const [key, data] of snapshot ?? []) client.setQueryData(key, data)
}

/**
 * Editing, moving, adding, removing, restoring and undoing cards.
 *
 * An edit, a move and a removal show at once and are put back if the server
 * refuses them; adding, restoring and undoing wait for the server. Either way
 * the board, the removed list and the card's history are read again after.
 */
export function useCardMutations() {
  const client = useQueryClient()

  const update = useMutation({
    mutationFn: ({ id, changes }: { id: string; changes: CardInput }) =>
      api.patch<One<BoardCard>>(`operations/cards/${id}`, changes),
    onMutate: async ({ id, changes }) => ({
      snapshot: await changeBoards(client, (board) => patchCardInBoard(board, id, changes)),
    }),
    onError: (_error, _input, context) => putBack(client, context?.snapshot),
    onSuccess: (response) => {
      client.setQueriesData<One<Board>>({ queryKey: boardKeys.boards }, (current) =>
        current === undefined ? current : { data: replaceCardInBoard(current.data, response.data) },
      )
    },
    onSettled: (_data, _error, { id }) => refreshBoard(client, id),
  })

  const create = useMutation({
    mutationFn: (input: CardInput & { title: string }) => api.post<One<BoardCard>>('operations/cards', input),
    onSettled: () => refreshBoard(client),
  })

  const remove = useMutation({
    mutationFn: (card: BoardCard) => api.delete<One<BoardCard>>(`operations/cards/${card.id}`),
    onMutate: async (card) => ({ snapshot: await changeBoards(client, (board) => removeCardFromBoard(board, card.id)) }),
    onError: (_error, _card, context) => putBack(client, context?.snapshot),
    onSettled: (_data, _error, card) => refreshBoard(client, card.id),
  })

  const restore = useMutation({
    mutationFn: (card: BoardCard) => api.post<One<BoardCard>>(`operations/cards/${card.id}/restore`),
    onSettled: (_data, _error, card) => refreshBoard(client, card.id),
  })

  const undo = useMutation({
    mutationFn: (change: CardChange) => api.post<One<BoardCard>>(`operations/changes/${change.id}/undo`),
    onSettled: (_data, _error, change) => refreshBoard(client, change.task_id),
  })

  return { update, create, remove, restore, undo }
}

export function useSaveBoardSettings() {
  const client = useQueryClient()

  return useMutation({
    mutationFn: (botsEnabled: boolean) => api.put<One<BoardSettings>>('operations/settings', { bots_enabled: botsEnabled }),
    onSuccess: (response) => {
      client.setQueryData(boardKeys.settings, response)
      client.setQueriesData<One<Board>>({ queryKey: boardKeys.boards }, (current) =>
        current === undefined ? current : { data: { ...current.data, bots_enabled: response.data.bots_enabled } },
      )
    },
  })
}

/**
 * Asking a bot about a card. The exchange is added to the chat as soon as
 * the reply arrives, and the server's copy is read again next time.
 */
export function useSendCardChat(taskId: string, agentId: string) {
  const client = useQueryClient()

  return useMutation({
    mutationFn: (message: string) =>
      api.post<One<ChatReply>>(`operations/cards/${taskId}/chat`, { message, agent_id: agentId }),
    onSuccess: (response, message) => {
      client.setQueryData<One<{ messages: ChatMessage[] }>>(boardKeys.chat(taskId, agentId), (current) => ({
        data: {
          messages: [
            ...(current?.data.messages ?? []),
            { role: 'user', content: message, at: response.data.at },
            { role: 'assistant', content: response.data.reply, at: response.data.at },
          ],
        },
      }))
      void client.invalidateQueries({ queryKey: boardKeys.chat(taskId, agentId), refetchType: 'none' })
    },
  })
}

// ---------------------------------------------------------------------------
// The board as data

/** A card wherever it is on the board. */
export function findCard(board: Board | undefined, cardId: string | null): BoardCard | undefined {
  if (board === undefined || cardId === null) return undefined

  for (const column of board.columns) {
    const card = column.cards.find((candidate) => candidate.id === cardId)
    if (card !== undefined) return card
  }

  return undefined
}

/**
 * The board with a card moved to the top of another column. The same board
 * when the card is not on it or is already there.
 */
export function moveCardInBoard(board: Board, cardId: string, to: ColumnKey): Board {
  const card = findCard(board, cardId)
  if (card === undefined || card.column === to) return board

  const moved: BoardCard = { ...card, column: to }
  const columns = board.columns.map((column) => {
    const rest = column.cards.filter((candidate) => candidate.id !== cardId)

    return column.key === to ? { ...column, cards: [moved, ...rest] } : { ...column, cards: rest }
  })

  return { ...board, columns }
}

/**
 * The board with a person's edit applied to a card before the server answers.
 * A new property waits for the server, which knows its name.
 */
export function patchCardInBoard(board: Board, cardId: string, changes: CardInput): Board {
  const card = findCard(board, cardId)
  if (card === undefined) return board

  const patched: BoardCard = { ...card }
  if (changes.title !== undefined) patched.title = changes.title
  if (changes.description !== undefined) patched.description = changes.description
  if (changes.labels !== undefined) patched.labels = changes.labels
  if (changes.due_at !== undefined) patched.due_at = changes.due_at
  if (changes.priority !== undefined) {
    patched.priority = changes.priority
    patched.priority_label = PRIORITIES.find((option) => option.value === changes.priority)?.label ?? changes.priority
  }

  const edited = replaceCardInBoard(board, patched)

  return changes.column === undefined ? edited : moveCardInBoard(edited, cardId, changes.column)
}

/** The board with a card taken off it, counted as removed. */
export function removeCardFromBoard(board: Board, cardId: string): Board {
  if (findCard(board, cardId) === undefined) return board

  return {
    ...board,
    columns: board.columns.map((column) => ({ ...column, cards: column.cards.filter((card) => card.id !== cardId) })),
    removed_count: board.removed_count + 1,
  }
}

/** The board with the server's copy of a card in its column. */
export function replaceCardInBoard(board: Board, card: BoardCard): Board {
  const existing = findCard(board, card.id)
  if (existing === undefined) return board

  if (card.removed_at !== null) {
    return {
      ...board,
      columns: board.columns.map((column) => ({ ...column, cards: column.cards.filter((other) => other.id !== card.id) })),
    }
  }

  const placed = existing.column === card.column ? board : moveCardInBoard(board, card.id, card.column)

  return {
    ...placed,
    columns: placed.columns.map((column) => ({
      ...column,
      cards: column.cards.map((candidate) => (candidate.id === card.id ? card : candidate)),
    })),
  }
}

/**
 * The columns a card may be moved to, as the task's lifecycle allows: never
 * out of Done (a finished task is not reopened), not from In progress back
 * to To do, and into Done only for somebody who may complete tasks. The
 * server has the last word, and says why when it refuses.
 */
export function movesFor(card: Pick<BoardCard, 'column'>, mayComplete: boolean): ColumnKey[] {
  const allowed: Record<ColumnKey, ColumnKey[]> = {
    todo: ['in_progress', 'blocked', 'done'],
    in_progress: ['blocked', 'done'],
    blocked: ['todo', 'in_progress', 'done'],
    done: [],
  }

  return (allowed[card.column] ?? []).filter((key) => key !== 'done' || mayComplete)
}

/**
 * Where a card dragged onto a column should go: the move to make, or null
 * when it is dropped where it already is, where it may not go, or is not on
 * the board.
 */
export function dropMove(
  board: Board | undefined,
  cardId: string,
  to: string,
  mayComplete: boolean,
): { card: BoardCard; to: ColumnKey } | null {
  if (!isColumnKey(to)) return null

  const card = findCard(board, cardId)
  if (card === undefined || card.column === to || !movesFor(card, mayComplete).includes(to)) return null

  return { card, to }
}

/**
 * An app address the router can follow. The server may send it with the
 * application's /app base, which the router adds itself.
 */
export function appPath(url: string): string {
  try {
    const parsed = new URL(url, window.location.origin)
    if (parsed.origin !== window.location.origin) return url

    const path = parsed.pathname.replace(/^\/app(?=\/|$)/, '') || '/'

    return `${path}${parsed.search}${parsed.hash}`
  } catch {
    return url
  }
}
