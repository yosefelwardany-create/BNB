import { useId, useState } from 'react'
import { Link } from 'react-router-dom'
import { ArrowRight, BedDouble, ExternalLink, ListTodo, LoaderCircle, MessageSquare, Settings, Undo2 } from 'lucide-react'
import { ApiError } from '@/api/client'
import { appPath, useCardHistory, useCardMutations, type Actor, type CardChange, type CardSource } from '@/api/operationsBoard'
import { AgentAvatar } from '@/components/AgentAvatar'
import { changeRows, type ChangeWords } from '@/components/operations/cardFacts'
import { formatCompact, formatMoment } from '@/lib/datetime'
import { initials } from '@/lib/format'
import { toast } from '@/lib/toast'

/**
 * Everything that happened to a card, newest first: who did it (a bot or a
 * person), what changed, the bot's reason, and the conversation or booking
 * it came from. A change that can still be taken back has Undo.
 */
export function CardHistory({
  taskId,
  canUndo,
  words,
}: {
  taskId: string
  canUndo: boolean
  /** How to name properties and bots, and the clock deadlines are read on. */
  words: ChangeWords
}) {
  const headingId = useId()
  const history = useCardHistory(taskId)
  const { undo } = useCardMutations()
  const [failure, setFailure] = useState<{ id: string; message: string } | null>(null)

  const changes = history.data?.data ?? []

  function takeBack(change: CardChange) {
    setFailure(null)
    undo.mutate(change, {
      onSuccess: () => toast('Change undone', { body: change.summary }),
      onError: (error) =>
        setFailure({ id: change.id, message: error instanceof ApiError ? error.message : 'That change could not be undone.' }),
    })
  }

  return (
    <section className="ops-detail__section ops-history" aria-labelledby={headingId}>
      <h3 className="ops-detail__heading" id={headingId}>
        History
      </h3>

      {history.isLoading && (
        <p className="small muted">
          <LoaderCircle size={14} className="ops-spin" aria-hidden /> Loading the history
        </p>
      )}

      {history.error !== null && (
        <p className="field__error small" role="alert">
          {history.error instanceof ApiError ? history.error.message : 'The history could not be loaded.'}
        </p>
      )}

      {!history.isLoading && history.error === null && changes.length === 0 && <p className="small faint">No changes yet.</p>}

      {changes.length > 0 && (
        <ol className="ops-history__list">
          {changes.map((change) => {
            const rows = changeRows(change, words)
            const pending = undo.isPending && undo.variables?.id === change.id

            return (
              <li key={change.id} className={`ops-change ops-change--${change.actor.type}`} data-testid="ops-change">
                <ActorFace actor={change.actor} />

                <div className="ops-change__main">
                  <p className="ops-change__summary">{change.summary}</p>
                  <p className="ops-change__meta">
                    {change.actor.name}
                    {change.actor.type === 'agent' && <span className="ops-change__kind"> (bot)</span>}
                    {', '}
                    <time dateTime={change.at} title={formatMoment(change.at)}>
                      {formatCompact(change.at)}
                    </time>
                  </p>

                  {change.reason !== null && change.reason !== '' && (
                    <p className="ops-change__reason">
                      <span className="ops-change__why">Why: </span>
                      {change.reason}
                    </p>
                  )}

                  {rows.length > 0 && (
                    <dl className="ops-change__rows">
                      {rows.map((row) => (
                        <div key={row.field} className="ops-change__row">
                          <dt>{row.field}</dt>
                          <dd>
                            <span className="ops-change__before">{row.before}</span>
                            <ArrowRight size={12} aria-hidden />
                            <span className="sr-only"> changed to </span>
                            <span className="ops-change__after">{row.after}</span>
                          </dd>
                        </div>
                      ))}
                    </dl>
                  )}

                  {(change.source !== null || change.undone_at !== null || (change.can_undo && canUndo)) && (
                    <div className="ops-change__actions">
                      {change.source !== null && <SourceLink source={change.source} />}

                      {change.undone_at !== null && (
                        <span className="ops-change__undone">
                          <Undo2 size={12} aria-hidden /> Undone {formatCompact(change.undone_at)}
                        </span>
                      )}

                      {change.can_undo && canUndo && (
                        <button
                          type="button"
                          className="btn btn--sm ops-change__undo"
                          aria-label={`Undo: ${change.summary}`}
                          disabled={undo.isPending}
                          aria-busy={pending || undefined}
                          onClick={() => takeBack(change)}
                        >
                          {pending ? <LoaderCircle size={14} className="ops-spin" aria-hidden /> : <Undo2 size={14} aria-hidden />}
                          Undo
                        </button>
                      )}
                    </div>
                  )}

                  {failure?.id === change.id && (
                    <p className="field__error small" role="alert">
                      {failure.message}
                    </p>
                  )}
                </div>
              </li>
            )
          })}
        </ol>
      )}
    </section>
  )
}

/** Who made a change: a bot's face, a person's initials, or the system. */
export function ActorFace({ actor }: { actor: Actor }) {
  if (actor.type === 'agent') {
    return (
      <span className="ops-actor ops-actor--agent" aria-hidden>
        <AgentAvatar avatar={actor.agent?.avatar} url={actor.agent?.avatar_url} initial={actor.agent?.initials ?? initials(actor.name)} size={28} />
      </span>
    )
  }

  if (actor.type === 'system') {
    return (
      <span className="ops-actor ops-actor--system" aria-hidden>
        <Settings size={14} />
      </span>
    )
  }

  return (
    <span className="ops-actor ops-actor--user" aria-hidden>
      {initials(actor.name)}
    </span>
  )
}

/** The conversation, message, booking or card a change came from, opened in the app. */
export function SourceLink({ source }: { source: CardSource }) {
  const Icon = source.type === 'reservation' ? BedDouble : source.type === 'task' ? ListTodo : MessageSquare
  const to = appPath(source.url)

  if (!to.startsWith('/')) {
    return (
      <a className="ops-source" href={source.url} target="_blank" rel="noopener noreferrer">
        <Icon size={13} aria-hidden /> {source.label} <ExternalLink size={12} aria-hidden />
      </a>
    )
  }

  return (
    <Link className="ops-source" to={to}>
      <Icon size={13} aria-hidden /> {source.label}
    </Link>
  )
}
