import { useCallback, useMemo, useState } from 'react'
import { useLocation, useNavigate, useSearchParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { ArchiveRestore, Plus, X } from 'lucide-react'
import {
  COLUMNS,
  columnLabel,
  isColumnKey,
  useBoard,
  useCardMutations,
  type BoardCard,
  type BoardFilters as Filters,
  type ColumnKey,
} from '@/api/operationsBoard'
import { AddCardDialog } from '@/components/operations/AddCardDialog'
import { BoardFilters } from '@/components/operations/BoardFilters'
import { BoardView } from '@/components/operations/BoardView'
import { BotsSetting } from '@/components/operations/BotsSetting'
import { CardDetail } from '@/components/operations/CardDetail'
import { deadlineOf, describeFailure } from '@/components/operations/cardFacts'
import { MiniChatProvider } from '@/components/operations/MiniChat'
import { RemovedCards } from '@/components/operations/RemovedCards'
import { QueryState } from '@/components/QueryState'
import { useAuth } from '@/lib/auth'
import { propertyOptionsQuery, usePropertyOptions } from '@/lib/options'
import { toast } from '@/lib/toast'
import { useDebouncedValue } from '@/lib/useDebouncedValue'
import { useNow } from '@/lib/useNow'

interface MoveFailure {
  title: string
  message: string
  blockers: string[]
}

/**
 * Operations: one board of the work at the properties, run with the bots.
 *
 * Cards are tasks, in four columns. Each property's bot adds cards from what
 * guests write and what bookings do, moves them, labels them, sets their
 * deadlines and takes them off when they no longer apply; its face is on
 * every card it looks after, and pointing at the face (or tapping it) opens a
 * small chat with it about that card. People move and edit cards by hand,
 * and can undo anything a bot did or bring back a card it removed.
 *
 * What is open lives in the address (?card=, ?removed=1, the filters and the
 * column a phone shows), so a link from a notification or a change's source
 * opens the same thing.
 */
export function OperationsPage() {
  const { can } = useAuth()
  const [params, setParams] = useSearchParams()
  const location = useLocation()
  const navigate = useNavigate()
  const now = useNow(60_000)

  const filters: Filters = {
    property_id: params.get('property') ?? undefined,
    label: params.get('label') ?? undefined,
    agent_id: params.get('bot') ?? undefined,
    q: params.get('q') ?? undefined,
  }
  // Typing in the search box asks once it stops for a moment.
  const q = useDebouncedValue(filters.q ?? '', 300)
  const board = useBoard({ ...filters, q })
  const data = board.data?.data

  const { options: properties } = usePropertyOptions()
  const propertyList = useQuery(propertyOptionsQuery())
  const { update, remove } = useCardMutations()
  const [adding, setAdding] = useState<ColumnKey | null>(null)
  const [moveFailure, setMoveFailure] = useState<MoveFailure | null>(null)

  const seesAll = can('tasks.view')
  const permissions = {
    canEdit: can('tasks.update') && seesAll,
    canMove: can('tasks.update'),
    mayComplete: can('tasks.complete'),
  }
  const canCreate = can('tasks.create')

  const cardId = params.get('card')
  const showRemoved = params.get('removed') === '1'
  const requestedColumn = params.get('column')
  const activeColumn: ColumnKey = isColumnKey(requestedColumn) ? requestedColumn : 'todo'

  /** Sets or clears parameters in the address without a new history entry. */
  const changeParams = useCallback(
    (change: Record<string, string | null | undefined>, options: { push?: boolean } = {}) => {
      setParams(
        (current) => {
          const next = new URLSearchParams(current)
          for (const [name, value] of Object.entries(change)) {
            if (value === null || value === undefined || value === '') next.delete(name)
            else next.set(name, value)
          }
          return next
        },
        options.push === true ? { state: { opened: true } } : { replace: true },
      )
    },
    [setParams],
  )

  // A panel opened here is a step in the history, so Back (a phone's swipe)
  // closes it; one opened from a link is simply closed.
  const openedHere = (location.state as { opened?: boolean } | null)?.opened === true
  const closePanel = useCallback(() => {
    if (openedHere) void navigate(-1)
    else changeParams({ card: null, removed: null })
  }, [openedHere, navigate, changeParams])

  const openCard = useCallback((card: BoardCard) => changeParams({ card: card.id, removed: null }, { push: true }), [changeParams])

  // Taken off the board at once, and put back with a word if the server
  // refuses. Done here rather than in the card's panel, which closes first.
  function removeCard(card: BoardCard) {
    closePanel()
    remove.mutate(card, {
      onSuccess: () => toast('Card removed', { body: 'Restore it from Removed cards within 30 days.' }),
      onError: (error) => toast(describeFailure(error, 'The card could not be removed.').message, { tone: 'error' }),
    })
  }

  function setFilters(next: Filters) {
    changeParams({ property: next.property_id, label: next.label, bot: next.agent_id, q: next.q })
  }

  function move(card: BoardCard, to: ColumnKey) {
    setMoveFailure(null)
    update.mutate(
      { id: card.id, changes: { column: to } },
      {
        onSuccess: () => toast(`Moved to ${columnLabel(to)}`, { body: card.title }),
        onError: (error) => setMoveFailure({ title: card.title, ...describeFailure(error, 'The card could not be moved.') }),
      },
    )
  }

  const zoneFor = useCallback(
    (propertyId: string) => propertyList.data?.data.find((property) => property.id === propertyId)?.timezone ?? null,
    [propertyList.data],
  )

  const summary = useMemo(() => {
    if (data === undefined) return null

    const open = data.columns.filter((column) => column.key !== 'done')
    const openCards = open.flatMap((column) => column.cards)

    return {
      open: open.reduce((total, column) => total + (column.count ?? column.cards.length), 0),
      overdue: openCards.filter((card) => deadlineOf(card, now)?.tone === 'overdue').length,
      bots: openCards.filter((card) => card.managed_by_agents).length,
      empty: data.columns.every((column) => column.cards.length === 0),
    }
  }, [data, now])

  const filtered = Object.values({ ...filters, q }).some(Boolean)

  return (
    <MiniChatProvider>
      <div className="ops-page">
        <div className="page-header">
          <div>
            <h1>Operations</h1>
            <div className="page-header__subtitle">
              {summary === null
                ? 'Loading the board'
                : `${summary.open} open, ${summary.overdue} overdue, ${summary.bots} looked after by bots`}
            </div>
          </div>

          <div className="ops-page__actions">
            {seesAll && (
              <button
                type="button"
                className="btn btn--sm"
                onClick={() => changeParams({ removed: '1', card: null }, { push: true })}
                aria-label={`Removed cards${data !== undefined ? ` (${data.removed_count})` : ''}`}
              >
                <ArchiveRestore size={15} aria-hidden /> Removed
                {data !== undefined && data.removed_count > 0 && <span className="ops-count">{data.removed_count}</span>}
              </button>
            )}
            {canCreate && (
              <button
                type="button"
                className="btn btn--primary btn--sm"
                // On a phone, into the column on screen.
                onClick={() => setAdding(activeColumn === 'done' ? 'todo' : activeColumn)}
              >
                <Plus size={15} aria-hidden /> Add card
              </button>
            )}
          </div>
        </div>

        <BotsSetting fallback={data?.bots_enabled} />

        <BoardFilters
          filters={filters}
          properties={properties}
          labels={data?.labels ?? []}
          agents={data?.agents ?? []}
          onChange={setFilters}
        />

        {moveFailure !== null && (
          <div className="notice notice--error ops-page__failure" role="alert">
            <div>
              <p>
                <strong>{moveFailure.title}</strong> was not moved. {moveFailure.message}
              </p>
              {moveFailure.blockers.length > 0 && (
                <ul>
                  {moveFailure.blockers.map((blocker) => (
                    <li key={blocker}>{blocker}</li>
                  ))}
                </ul>
              )}
            </div>
            <button type="button" className="btn btn--ghost btn--sm" aria-label="Dismiss" onClick={() => setMoveFailure(null)}>
              <X size={14} aria-hidden />
            </button>
          </div>
        )}

        {filtered && summary?.empty === true && (
          <div className="notice ops-page__nothing" role="status">
            No cards match these filters.{' '}
            <button type="button" className="btn btn--ghost btn--sm" onClick={() => setFilters({})}>
              Clear filters
            </button>
          </div>
        )}

        <QueryState isLoading={board.isLoading} error={board.error} skeleton={<BoardSkeleton />}>
          {data !== undefined && (
            <div className={board.isPlaceholderData ? 'ops-page__board is-updating' : 'ops-page__board'}>
              <BoardView
                board={data}
                now={now}
                activeColumn={activeColumn}
                onColumn={(column) => changeParams({ column: column === 'todo' ? null : column })}
                canMove={permissions.canMove}
                mayComplete={permissions.mayComplete}
                canCreate={canCreate}
                onOpen={openCard}
                onMove={move}
                onAdd={setAdding}
              />
            </div>
          )}
        </QueryState>
      </div>

      {cardId !== null && (
        <CardDetail
          cardId={cardId}
          board={data}
          boardLoading={board.isLoading}
          now={now}
          permissions={permissions}
          properties={properties}
          labelsInUse={data?.labels ?? []}
          agents={data?.agents ?? []}
          onClose={closePanel}
          onRemove={removeCard}
        />
      )}

      {showRemoved && cardId === null && <RemovedCards canRestore={permissions.canEdit} onClose={closePanel} onOpen={openCard} />}

      {adding !== null && (
        <AddCardDialog
          column={adding}
          properties={properties}
          defaultPropertyId={filters.property_id}
          zoneFor={zoneFor}
          labelsInUse={data?.labels ?? []}
          onClose={() => setAdding(null)}
          onAdded={(card) => {
            setAdding(null)
            // On a phone, show the column the new card went to.
            if (card.column !== activeColumn) changeParams({ column: card.column === 'todo' ? null : card.column })
          }}
        />
      )}
    </MiniChatProvider>
  )
}

/** The board's shape while it loads. */
function BoardSkeleton() {
  return (
    <div className="ops-board ops-board--loading" aria-busy="true">
      <span className="sr-only">Loading the board</span>
      {COLUMNS.map((column, index) => (
        <div key={column.key} className={index === 0 ? 'ops-column is-active' : 'ops-column'} aria-hidden="true">
          <div className="ops-column__header">
            <span className="skeleton" style={{ width: '45%', height: 14 }} />
          </div>
          <div className="ops-column__body">
            {[0, 1].map((row) => (
              <div key={row} className="ops-card ops-card--skeleton">
                <span className="skeleton" style={{ width: '30%', height: 10 }} />
                <span className="skeleton" style={{ width: '85%', height: 14 }} />
                <span className="skeleton" style={{ width: '60%', height: 10 }} />
              </div>
            ))}
          </div>
        </div>
      ))}
    </div>
  )
}
