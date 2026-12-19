import { useId, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { ArchiveRestore, BedDouble, Bot, LoaderCircle, MessageSquare, Pencil, Trash2, User, X } from 'lucide-react'
import {
  appPath,
  columnLabel,
  findCard,
  isColumnKey,
  movesFor,
  PRIORITIES,
  useCardMutations,
  useRemovedCards,
  type AgentRef,
  type Board,
  type BoardCard,
  type CardInput,
} from '@/api/operationsBoard'
import type { Option } from '@/lib/options'
import { cardZone, deadlineOf, describeFailure } from '@/components/operations/cardFacts'
import { CardHistory, SourceLink } from '@/components/operations/CardHistory'
import { DeadlineEditor } from '@/components/operations/DeadlineEditor'
import { LabelEditor } from '@/components/operations/LabelEditor'
import { BotAvatarButton } from '@/components/operations/MiniChat'
import { OpsDrawer } from '@/components/operations/OpsDrawer'
import { UnitColorDot } from '@/components/UnitColorDot'
import { formatCompact, formatDayShort } from '@/lib/datetime'
import { toast } from '@/lib/toast'

export interface CardPermissions {
  /** Change a card's fields, remove, restore and undo. */
  canEdit: boolean
  /** Move a card between columns (somebody who sees only their own work may still do this). */
  canMove: boolean
  /** Move a card into Done. */
  mayComplete: boolean
}

interface Failure {
  field: string
  message: string
  blockers: string[]
}

/**
 * One card, opened: every field a person can change, the bots looking after
 * it (each opens the mini chat), what it is linked to, and its history with
 * Undo. A removed card opens read-only, with Restore.
 */
export function CardDetail({
  cardId,
  board,
  boardLoading,
  now,
  permissions,
  properties,
  labelsInUse,
  agents,
  onClose,
  onRemove,
}: {
  cardId: string
  board: Board | undefined
  boardLoading: boolean
  now: Date
  permissions: CardPermissions
  properties: Option[]
  labelsInUse: string[]
  /** The bots on the board, to name them in the history. */
  agents: AgentRef[]
  onClose: () => void
  /**
   * Takes the card off the board and closes the panel. The page does it,
   * because the page is still there to say how it went when the server
   * answers; this panel is not.
   */
  onRemove: (card: BoardCard) => void
}) {
  const titleId = useId()
  const live = findCard(board, cardId)
  // A card that is not on the board may have been removed: it is looked for
  // there, to be shown with Restore.
  const removed = useRemovedCards(live === undefined && !boardLoading)
  const removedCard = live === undefined ? removed.data?.data.find((card) => card.id === cardId) : undefined
  const card = live ?? removedCard
  const looking = boardLoading || (live === undefined && removed.isLoading)

  return (
    <OpsDrawer className="ops-detail" labelledBy={titleId} onClose={onClose}>
      {card === undefined ? (
        <>
          <header className="drawer__header ops-detail__header">
            <h2 className="ops-detail__title" id={titleId}>
              {looking ? 'Loading the card' : 'Card not found'}
            </h2>
            <button type="button" className="btn btn--ghost btn--sm" aria-label="Close" onClick={onClose} data-autofocus>
              <X size={16} aria-hidden />
            </button>
          </header>
          <div className="drawer__body">
            {looking ? (
              <p className="small muted">
                <LoaderCircle size={14} className="ops-spin" aria-hidden /> Loading
              </p>
            ) : (
              <p className="small muted">
                This card is not on the board. It may be filtered out, finished more than 30 days ago, or removed more
                than 30 days ago.
              </p>
            )}
          </div>
        </>
      ) : (
        <DetailBody
          key={card.id}
          card={card}
          removed={live === undefined}
          titleId={titleId}
          now={now}
          permissions={permissions}
          properties={properties}
          labelsInUse={labelsInUse}
          agents={agents}
          onClose={onClose}
          onRemove={onRemove}
        />
      )}
    </OpsDrawer>
  )
}

function DetailBody({
  card,
  removed,
  titleId,
  now,
  permissions,
  properties,
  labelsInUse,
  agents,
  onClose,
  onRemove,
}: {
  card: BoardCard
  removed: boolean
  titleId: string
  now: Date
  permissions: CardPermissions
  properties: Option[]
  labelsInUse: string[]
  agents: AgentRef[]
  onClose: () => void
  onRemove: (card: BoardCard) => void
}) {
  const { update, restore } = useCardMutations()
  const [failure, setFailure] = useState<Failure | null>(null)
  const columnId = useId()
  const propertyId = useId()
  const priorityId = useId()
  const deadlineHeading = useId()
  const labelsHeading = useId()
  const notesHeading = useId()
  const botsHeading = useId()
  const linksHeading = useId()

  const editable = permissions.canEdit && !removed
  const movable = permissions.canMove && !removed
  const zone = cardZone(card)
  const deadline = deadlineOf(card, now)
  const moves = movesFor(card, permissions.mayComplete)
  const bots = card.responsible_agents ?? []

  // The property the card is at, offered even when it is not in this
  // person's list (so the select never shows the wrong one).
  const propertyOptions =
    card.property_id !== null && !properties.some((option) => option.value === card.property_id)
      ? [{ value: card.property_id, label: card.property?.name ?? 'This property' }, ...properties]
      : properties

  const words = {
    timeZone: zone,
    propertyName: (id: string) => propertyOptions.find((option) => option.value === id)?.label,
    agentName: (id: string) => [...bots, ...agents].find((agent) => agent.id === id)?.name,
  }

  /** Which field is on its way to the server. */
  const saving = (field: keyof CardInput) =>
    update.isPending && update.variables !== undefined && field in update.variables.changes

  function save(field: keyof CardInput, changes: CardInput, done?: string) {
    setFailure(null)
    update.mutate(
      { id: card.id, changes },
      {
        onSuccess: () => {
          if (done !== undefined) toast(done, { body: card.title })
        },
        onError: (error) => setFailure({ field, ...describeFailure(error) }),
      },
    )
  }

  function restoreCard() {
    setFailure(null)
    restore.mutate(card, {
      onSuccess: () => toast('Card restored', { body: card.title }),
      onError: (error) => setFailure({ field: 'restore', ...describeFailure(error, 'The card could not be restored.') }),
    })
  }

  const errorFor = (...fields: string[]) =>
    failure !== null && fields.includes(failure.field) ? <FailureNote failure={failure} /> : null

  return (
    <>
      <header className="drawer__header ops-detail__header">
        <div className="ops-detail__ids">
          <span className="ops-card__ref">{card.reference}</span>
          {card.managed_by_agents && (
            <span className="ops-card__made">
              <Bot size={12} aria-hidden /> Looked after by bots
            </span>
          )}
          {removed && <span className="ops-detail__removed">Removed</span>}
        </div>
        <button type="button" className="btn btn--ghost btn--sm" aria-label="Close" onClick={onClose} data-autofocus>
          <X size={16} aria-hidden />
        </button>
      </header>

      <div className="drawer__body ops-detail__body">
        <TitleEditor
          key={`${card.id}:${card.title}`}
          card={card}
          titleId={titleId}
          editable={editable}
          pending={saving('title')}
          onSave={(title) => save('title', { title })}
        />
        {errorFor('title')}

        <p className="ops-detail__place">
          {card.property != null && (
            <>
              <UnitColorDot propertyId={card.property_id} />
              <span>{card.property.name}</span>
            </>
          )}
          {deadline !== null && (
            <span className={`ops-deadline ops-deadline--${deadline.tone}`} title={deadline.full}>
              {deadline.text}
            </span>
          )}
        </p>

        {removed && (
          <p className="notice ops-detail__notice" role="status">
            {card.removed_by !== null ? `Removed by ${card.removed_by.name}` : 'Removed'}
            {card.removed_at !== null && ` ${formatCompact(card.removed_at)}`}. Restore it to change it again.
          </p>
        )}

        <div className="ops-detail__grid">
          <div className="field">
            <label className="field__label" htmlFor={columnId}>
              Column
            </label>
            <select
              id={columnId}
              value={card.column}
              disabled={!movable || moves.length === 0 || saving('column')}
              onChange={(event) => {
                const to = event.target.value
                if (isColumnKey(to) && to !== card.column) save('column', { column: to }, `Moved to ${columnLabel(to)}`)
              }}
            >
              <option value={card.column}>{columnLabel(card.column)}</option>
              {moves.map((key) => (
                <option key={key} value={key}>
                  {columnLabel(key)}
                </option>
              ))}
            </select>
            {card.column === 'done' && !removed && <span className="field__hint">A finished card stays in Done.</span>}
          </div>

          <div className="field">
            <label className="field__label" htmlFor={propertyId}>
              Property
            </label>
            <select
              id={propertyId}
              value={card.property_id ?? ''}
              disabled={!editable || saving('property_id')}
              onChange={(event) => {
                if (event.target.value !== '') save('property_id', { property_id: event.target.value })
              }}
            >
              {card.property_id === null && <option value="">No property</option>}
              {propertyOptions.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
          </div>

          <div className="field">
            <label className="field__label" htmlFor={priorityId}>
              Priority
            </label>
            <select
              id={priorityId}
              value={card.priority}
              disabled={!editable || saving('priority')}
              onChange={(event) => save('priority', { priority: event.target.value })}
            >
              {PRIORITIES.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
          </div>
        </div>
        {errorFor('column', 'property_id', 'priority')}

        <section className="ops-detail__section" aria-labelledby={deadlineHeading}>
          <h3 className="ops-detail__heading" id={deadlineHeading}>
            Deadline
          </h3>
          <DeadlineEditor
            key={`${card.id}:${card.due_at ?? 'none'}`}
            dueAt={card.due_at}
            timeZone={zone}
            pending={saving('due_at')}
            disabled={!editable}
            onSave={(dueAt) => save('due_at', { due_at: dueAt }, dueAt === null ? 'Deadline cleared' : 'Deadline saved')}
          />
          {errorFor('due_at')}
        </section>

        <section className="ops-detail__section" aria-labelledby={labelsHeading}>
          <h3 className="ops-detail__heading" id={labelsHeading}>
            Labels
          </h3>
          {editable ? (
            <LabelEditor
              labels={card.labels ?? []}
              suggestions={labelsInUse}
              disabled={saving('labels')}
              onChange={(labels) => save('labels', { labels })}
            />
          ) : (card.labels ?? []).length > 0 ? (
            <p className="small">{card.labels.join(', ')}</p>
          ) : (
            <p className="small faint">No labels.</p>
          )}
          {errorFor('labels')}
        </section>

        <section className="ops-detail__section" aria-labelledby={notesHeading}>
          <h3 className="ops-detail__heading" id={notesHeading}>
            Notes
          </h3>
          <NotesEditor
            key={`${card.id}:${card.description ?? ''}`}
            description={card.description}
            labelledBy={notesHeading}
            editable={editable}
            pending={saving('description')}
            onSave={(description) => save('description', { description }, 'Notes saved')}
          />
          {errorFor('description')}
        </section>

        <section className="ops-detail__section" aria-labelledby={botsHeading}>
          <h3 className="ops-detail__heading" id={botsHeading}>
            Bots on this card
          </h3>
          {bots.length === 0 ? (
            <p className="small faint">No bot looks after this card.</p>
          ) : (
            <>
              <ul className="ops-detail__bots">
                {bots.map((agent) => (
                  <li key={agent.id}>
                    <BotAvatarButton card={card} agent={agent} slot="detail" size={32} showName />
                    {agent.enabled === false && <span className="small faint">Switched off</span>}
                  </li>
                ))}
              </ul>
              <p className="small faint">Point at a bot, or tap it, to ask it about this card.</p>
            </>
          )}
        </section>

        <section className="ops-detail__section" aria-labelledby={linksHeading}>
          <h3 className="ops-detail__heading" id={linksHeading}>
            Linked
          </h3>
          <ul className="ops-detail__links">
            {card.reservation != null && (
              <li>
                <Link className="ops-source" to={appPath(card.reservation.url)}>
                  <BedDouble size={13} aria-hidden /> Booking
                  {card.reservation.confirmation_code !== null && ` ${card.reservation.confirmation_code}`}
                  {card.reservation.guest_name !== null && `, ${card.reservation.guest_name}`}
                </Link>
                {card.reservation.check_in_date !== null && card.reservation.check_out_date !== null && (
                  <span className="small faint">
                    {' '}
                    {formatDayShort(card.reservation.check_in_date)} to {formatDayShort(card.reservation.check_out_date)}
                  </span>
                )}
              </li>
            )}
            {card.conversation != null && (
              <li>
                <Link className="ops-source" to={appPath(card.conversation.url)}>
                  <MessageSquare size={13} aria-hidden /> Guest conversation
                </Link>
              </li>
            )}
            {card.source != null &&
              card.source.url !== card.reservation?.url &&
              card.source.url !== card.conversation?.url && (
                <li>
                  <span className="small faint">Came from </span>
                  <SourceLink source={card.source} />
                </li>
              )}
            <li className="small">
              <User size={13} aria-hidden /> {card.assignee != null ? `Assigned to ${card.assignee.name}` : 'Nobody is assigned yet'}
            </li>
          </ul>
        </section>

        <CardHistory taskId={card.id} canUndo={permissions.canEdit} words={words} />
      </div>

      {permissions.canEdit && (
        <footer className="drawer__footer ops-detail__footer">
          {errorFor('restore')}
          {removed ? (
            <button type="button" className="btn btn--primary btn--sm" onClick={restoreCard} disabled={restore.isPending}>
              <ArchiveRestore size={15} aria-hidden /> Restore card
            </button>
          ) : (
            <button type="button" className="btn btn--danger btn--sm" onClick={() => onRemove(card)}>
              <Trash2 size={15} aria-hidden /> Remove card
            </button>
          )}
          {!removed && <span className="small faint">A removed card can be restored for 30 days.</span>}
        </footer>
      )}
    </>
  )
}

function FailureNote({ failure }: { failure: Failure }) {
  return (
    <div className="field__error small ops-detail__failure" role="alert">
      <p>{failure.message}</p>
      {failure.blockers.length > 0 && (
        <ul>
          {failure.blockers.map((blocker) => (
            <li key={blocker}>{blocker}</li>
          ))}
        </ul>
      )}
    </div>
  )
}

/** The card's title as a heading, renamed in place. */
function TitleEditor({
  card,
  titleId,
  editable,
  pending,
  onSave,
}: {
  card: BoardCard
  titleId: string
  editable: boolean
  pending: boolean
  onSave: (title: string) => void
}) {
  const [editing, setEditing] = useState(false)
  const [draft, setDraft] = useState(card.title)
  const inputId = useId()

  function submit(event: FormEvent) {
    event.preventDefault()

    const title = draft.trim()
    if (title !== '' && title !== card.title) onSave(title)
    setEditing(false)
  }

  if (!editing) {
    return (
      <div className="ops-detail__title-row">
        <h2 className="ops-detail__title" id={titleId}>
          {card.title}
        </h2>
        {editable && (
          <button type="button" className="btn btn--ghost btn--sm" aria-label="Rename card" disabled={pending} onClick={() => setEditing(true)}>
            <Pencil size={14} aria-hidden />
          </button>
        )}
      </div>
    )
  }

  return (
    <form className="ops-detail__title-edit" onSubmit={submit}>
      <h2 className="sr-only" id={titleId}>
        {card.title}
      </h2>
      <label className="field__label" htmlFor={inputId}>
        Title
      </label>
      <input id={inputId} type="text" value={draft} maxLength={255} autoFocus onChange={(event) => setDraft(event.target.value)} />
      <div className="ops-detail__buttons">
        <button type="submit" className="btn btn--sm btn--primary" disabled={draft.trim() === ''}>
          Save title
        </button>
        <button type="button" className="btn btn--sm btn--ghost" onClick={() => setEditing(false)}>
          Cancel
        </button>
      </div>
    </form>
  )
}

/** The card's notes: Save appears once they are changed. */
function NotesEditor({
  description,
  labelledBy,
  editable,
  pending,
  onSave,
}: {
  description: string | null
  labelledBy: string
  editable: boolean
  pending: boolean
  onSave: (description: string | null) => void
}) {
  const [draft, setDraft] = useState(description ?? '')
  const changed = draft.trim() !== (description ?? '').trim()

  if (!editable) {
    return description ? <p className="ops-detail__notes">{description}</p> : <p className="small faint">No notes.</p>
  }

  return (
    <div className="ops-detail__notes-edit">
      <textarea
        rows={4}
        value={draft}
        aria-labelledby={labelledBy}
        placeholder="Anything whoever does this should know"
        onChange={(event) => setDraft(event.target.value)}
      />
      {changed && (
        <div className="ops-detail__buttons">
          <button type="button" className="btn btn--sm btn--primary" disabled={pending} onClick={() => onSave(draft.trim() === '' ? null : draft.trim())}>
            Save notes
          </button>
          <button type="button" className="btn btn--sm btn--ghost" onClick={() => setDraft(description ?? '')}>
            Cancel
          </button>
        </div>
      )}
    </div>
  )
}
