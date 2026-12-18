import { useId, type DragEvent, type MouseEvent } from 'react'
import { Bot, Clock, Flag, User } from 'lucide-react'
import { columnLabel, isColumnKey, movesFor, type BoardCard, type ColumnKey } from '@/api/operationsBoard'
import { UnitColorDot } from '@/components/UnitColorDot'
import { deadlineOf } from '@/components/operations/cardFacts'
import { LabelChips } from '@/components/operations/LabelEditor'
import { BotAvatarButton } from '@/components/operations/MiniChat'
import { formatCompact, formatMoment } from '@/lib/datetime'

/** Faces drawn on a card before the rest are counted. */
const FACES_SHOWN = 3

/**
 * One card on the board: what needs doing, where, by when, its labels and
 * priority, who has it, and the faces of the bots looking after it.
 *
 * Pressing anywhere on it (or its title, from the keyboard) opens its panel.
 * Its controls (a bot's face, Move to) do their own thing instead. On a
 * computer it can be dragged to another column.
 */
export function CardTile({
  card,
  now,
  canMove,
  mayComplete,
  draggable,
  dragging,
  onOpen,
  onMove,
  onDragStart,
  onDragEnd,
}: {
  card: BoardCard
  now: Date
  canMove: boolean
  mayComplete: boolean
  draggable: boolean
  dragging: boolean
  onOpen: (card: BoardCard) => void
  onMove: (card: BoardCard, to: ColumnKey) => void
  onDragStart: (card: BoardCard) => void
  onDragEnd: () => void
}) {
  const titleId = useId()
  const deadline = deadlineOf(card, now)
  const agents = card.responsible_agents ?? []
  const shown = agents.slice(0, FACES_SHOWN)
  const hidden = agents.length - shown.length
  const labels = card.labels ?? []
  const movable = canMove && movesFor(card, mayComplete).length > 0

  function openFromCard(event: MouseEvent<HTMLElement>) {
    // The card's own controls answer for themselves.
    if (event.target instanceof Element && event.target.closest('button, a, select, input, textarea, label')) return
    // Its title takes the focus, so closing the panel brings it back here.
    event.currentTarget.querySelector<HTMLElement>('.ops-card__open')?.focus({ preventScroll: true })
    onOpen(card)
  }

  function startDrag(event: DragEvent<HTMLElement>) {
    event.dataTransfer?.setData('text/plain', card.id)
    if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move'
    onDragStart(card)
  }

  return (
    <article
      className={['ops-card', card.managed_by_agents ? 'ops-card--bot' : '', dragging ? 'is-dragging' : ''].filter(Boolean).join(' ')}
      data-card-id={card.id}
      data-testid="ops-card"
      aria-labelledby={titleId}
      draggable={draggable}
      onDragStart={draggable ? startDrag : undefined}
      onDragEnd={draggable ? onDragEnd : undefined}
      onClick={openFromCard}
    >
      <div className="ops-card__top">
        <span className="ops-card__ref">{card.reference}</span>
        {card.managed_by_agents && (
          <span className="ops-card__made" title="Added or looked after by the bots">
            <Bot size={12} aria-hidden /> Bot
          </span>
        )}
        <PriorityTag priority={card.priority} label={card.priority_label} />
      </div>

      <h3 className="ops-card__title" id={titleId}>
        <button type="button" className="ops-card__open" onClick={() => onOpen(card)}>
          {card.title}
        </button>
      </h3>

      <p className="ops-card__place">
        {card.property != null && (
          <>
            <UnitColorDot propertyId={card.property_id} />
            <span className="ops-card__property truncate">{card.property.name}</span>
          </>
        )}
        <span className="ops-card__assignee">
          <User size={12} aria-hidden />
          <span className="truncate">{card.assignee?.name ?? 'Unassigned'}</span>
        </span>
      </p>

      {(deadline !== null || labels.length > 0) && (
        <ul className="ops-card__chips">
          {deadline !== null && (
            <li className={`ops-deadline ops-deadline--${deadline.tone}`} title={deadline.full}>
              <Clock size={12} aria-hidden />
              {deadline.text}
              <span className="sr-only"> ({deadline.full})</span>
            </li>
          )}
          <LabelChips labels={labels} />
        </ul>
      )}

      {card.last_change != null && (
        <p className="ops-card__last" title={formatMoment(card.last_change.at)}>
          {card.last_change.actor.type === 'agent' && <Bot size={12} aria-hidden />}
          <span className="truncate">
            {card.last_change.actor.name}: {card.last_change.summary}
          </span>
          <time dateTime={card.last_change.at}>{formatCompact(card.last_change.at, { now })}</time>
        </p>
      )}

      {(shown.length > 0 || movable) && (
        <div className="ops-card__footer">
          {shown.length > 0 && (
            <div className="ops-card__bots" role="group" aria-label="Bots on this card">
              {shown.map((agent) => (
                <BotAvatarButton key={agent.id} card={card} agent={agent} slot="card" />
              ))}
              {hidden > 0 && <span className="ops-card__more">+{hidden}</span>}
            </div>
          )}

          {movable && <MoveToSelect card={card} mayComplete={mayComplete} onMove={onMove} />}
        </div>
      )}
    </article>
  )
}

/** A card's priority, worded and coloured; "Normal" sits back. */
export function PriorityTag({ priority, label }: { priority: string; label?: string }) {
  const text = label ?? priority.charAt(0).toUpperCase() + priority.slice(1)

  return (
    <span className={`ops-priority ops-priority--${priority}`}>
      <Flag size={12} aria-hidden />
      <span className="sr-only">Priority: </span>
      {text}
    </span>
  )
}

/**
 * Moving a card without dragging it: from the keyboard, on a phone, or
 * anywhere a drag is awkward. Offers only the moves the card may make; a
 * finished card has none.
 */
export function MoveToSelect({
  card,
  mayComplete,
  onMove,
  disabled = false,
}: {
  card: BoardCard
  mayComplete: boolean
  onMove: (card: BoardCard, to: ColumnKey) => void
  disabled?: boolean
}) {
  const moves = movesFor(card, mayComplete)
  if (moves.length === 0) return null

  return (
    <select
      className="ops-move"
      value=""
      aria-label={`Move ${card.title} to`}
      disabled={disabled}
      onClick={(event) => event.stopPropagation()}
      onChange={(event) => {
        const to = event.target.value
        if (isColumnKey(to)) onMove(card, to)
      }}
    >
      <option value="" disabled>
        Move to
      </option>
      {moves.map((key) => (
        <option key={key} value={key}>
          {columnLabel(key)}
        </option>
      ))}
    </select>
  )
}
