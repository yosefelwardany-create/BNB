import { useState, type DragEvent, type KeyboardEvent } from 'react'
import { Plus } from 'lucide-react'
import { COLUMNS, dropMove, findCard, movesFor, type Board, type BoardCard, type ColumnKey } from '@/api/operationsBoard'
import { useMediaQuery } from '@/components/inbox/guestSidebarState'
import { PHONE_QUERY } from '@/components/operations/cardFacts'
import { CardTile } from '@/components/operations/CardTile'

const EMPTY: Record<ColumnKey, string> = {
  todo: 'Nothing waiting.',
  in_progress: 'Nothing under way.',
  blocked: 'Nothing stuck.',
  done: 'Nothing finished in the last 30 days.',
}

/**
 * The four columns.
 *
 * On a computer they sit side by side (scrolling sideways when the window is
 * narrow) and a card can be dragged from one to another; the columns it may
 * not go to refuse it. On a phone one column shows at a time, full width,
 * with a switcher above it; cards move there with Move to.
 */
export function BoardView({
  board,
  now,
  activeColumn,
  onColumn,
  canMove,
  mayComplete,
  canCreate,
  onOpen,
  onMove,
  onAdd,
}: {
  board: Board
  now: Date
  /** The column a phone shows. */
  activeColumn: ColumnKey
  onColumn: (column: ColumnKey) => void
  canMove: boolean
  mayComplete: boolean
  canCreate: boolean
  onOpen: (card: BoardCard) => void
  onMove: (card: BoardCard, to: ColumnKey) => void
  onAdd: (column: ColumnKey) => void
}) {
  const phone = useMediaQuery(PHONE_QUERY)
  const [dragging, setDragging] = useState<string | null>(null)
  const [over, setOver] = useState<ColumnKey | null>(null)

  const columns = COLUMNS.map((column) => {
    const sent = board.columns.find((candidate) => candidate.key === column.key)

    return {
      key: column.key,
      label: column.label,
      cards: sent?.cards ?? [],
      count: sent?.count ?? sent?.cards.length ?? 0,
      truncated: sent?.truncated === true,
    }
  })

  const dragged = findCard(board, dragging)
  const targets = dragged === undefined ? [] : movesFor(dragged, mayComplete)
  const canDrag = canMove && !phone

  function endDrag() {
    setDragging(null)
    setOver(null)
  }

  function dragOver(event: DragEvent<HTMLElement>, key: ColumnKey) {
    // Only where the card may go: anywhere else the browser shows it cannot.
    if (!targets.includes(key)) return

    event.preventDefault()
    if (event.dataTransfer) event.dataTransfer.dropEffect = 'move'
    if (over !== key) setOver(key)
  }

  function dragLeave(event: DragEvent<HTMLElement>, key: ColumnKey) {
    if (event.relatedTarget instanceof Node && event.currentTarget.contains(event.relatedTarget)) return
    setOver((current) => (current === key ? null : current))
  }

  function drop(event: DragEvent<HTMLElement>, key: ColumnKey) {
    event.preventDefault()

    const id = event.dataTransfer?.getData('text/plain') || dragging
    endDrag()
    if (!id) return

    const move = dropMove(board, id, key, mayComplete)
    if (move !== null) onMove(move.card, move.to)
  }

  return (
    <>
      <ColumnSwitcher columns={columns} active={activeColumn} onChange={onColumn} />

      <div className={dragging === null ? 'ops-board' : 'ops-board is-dragging'} data-active={activeColumn}>
        {columns.map((column) => {
          const headingId = `ops-column-${column.key}-title`
          const classes = [
            'ops-column',
            `ops-column--${column.key}`,
            column.key === activeColumn ? 'is-active' : '',
            over === column.key ? 'is-drop-target' : '',
            dragging !== null && !targets.includes(column.key) && dragged?.column !== column.key ? 'is-closed' : '',
          ]

          return (
            <section
              key={column.key}
              id={`ops-column-${column.key}`}
              className={classes.filter(Boolean).join(' ')}
              aria-labelledby={headingId}
              data-column={column.key}
              onDragOver={(event) => dragOver(event, column.key)}
              onDragLeave={(event) => dragLeave(event, column.key)}
              onDrop={(event) => drop(event, column.key)}
            >
              <header className="ops-column__header">
                <h2 className="ops-column__title" id={headingId}>
                  {column.label}
                </h2>
                <span className="ops-column__count" aria-label={`${column.count} ${column.count === 1 ? 'card' : 'cards'}`}>
                  {column.count}
                </span>
                {canCreate && column.key !== 'done' && (
                  <button
                    type="button"
                    className="btn btn--ghost btn--sm ops-column__add"
                    aria-label={`Add a card to ${column.label}`}
                    onClick={() => onAdd(column.key)}
                  >
                    <Plus size={15} aria-hidden />
                  </button>
                )}
              </header>
              {column.key === 'done' && <p className="ops-column__note">The last 30 days</p>}

              <div className="ops-column__body">
                {column.cards.map((card) => (
                  <CardTile
                    key={card.id}
                    card={card}
                    now={now}
                    canMove={canMove}
                    mayComplete={mayComplete}
                    draggable={canDrag && movesFor(card, mayComplete).length > 0}
                    dragging={dragging === card.id}
                    onOpen={onOpen}
                    onMove={onMove}
                    onDragStart={(started) => setDragging(started.id)}
                    onDragEnd={endDrag}
                  />
                ))}

                {column.cards.length === 0 && <p className="ops-column__empty">{EMPTY[column.key]}</p>}

                {column.truncated && (
                  <p className="ops-column__empty">
                    Showing the first {column.cards.length} of {column.count}. Use the filters to find the rest.
                  </p>
                )}
              </div>
            </section>
          )
        })}
      </div>
    </>
  )
}

/**
 * Which column a phone shows. One choice of four, so a radio group: one tab
 * stop, and the arrow keys move along. Hidden on a computer, where every
 * column shows.
 */
function ColumnSwitcher({
  columns,
  active,
  onChange,
}: {
  columns: { key: ColumnKey; label: string; count: number }[]
  active: ColumnKey
  onChange: (column: ColumnKey) => void
}) {
  function onKeyDown(event: KeyboardEvent<HTMLDivElement>) {
    const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[event.key]
    if (step === undefined) return

    event.preventDefault()
    const index = columns.findIndex((column) => column.key === active)
    const next = columns[(index + step + columns.length) % columns.length]
    if (next === undefined) return

    onChange(next.key)
    event.currentTarget.querySelector<HTMLElement>(`[data-column="${next.key}"]`)?.focus()
  }

  return (
    <div className="ops-switcher" role="radiogroup" aria-label="Column shown" onKeyDown={onKeyDown}>
      {columns.map((column) => {
        const checked = column.key === active

        return (
          <button
            key={column.key}
            type="button"
            role="radio"
            aria-checked={checked}
            tabIndex={checked ? 0 : -1}
            data-column={column.key}
            className={checked ? 'ops-switcher__option is-active' : 'ops-switcher__option'}
            onClick={() => onChange(column.key)}
          >
            <span className="ops-switcher__label">{column.label}</span>
            <span className="ops-switcher__count" aria-label={`${column.count} ${column.count === 1 ? 'card' : 'cards'}`}>
              {column.count}
            </span>
          </button>
        )
      })}
    </div>
  )
}
