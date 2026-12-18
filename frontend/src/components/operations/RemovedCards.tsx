import { useId, useState } from 'react'
import { ArchiveRestore, Bot, LoaderCircle, User, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import { useCardMutations, useRemovedCards, type BoardCard } from '@/api/operationsBoard'
import { describeFailure } from '@/components/operations/cardFacts'
import { OpsDrawer } from '@/components/operations/OpsDrawer'
import { formatCompact, formatMoment } from '@/lib/datetime'
import { toast } from '@/lib/toast'

type Who = 'all' | 'agent' | 'user'

const WHO: { value: Who; label: string }[] = [
  { value: 'all', label: 'All' },
  { value: 'agent', label: 'By bots' },
  { value: 'user', label: 'By people' },
]

/**
 * Cards taken off the board in the last 30 days, by the bots (a cancelled
 * booking, a duplicate) or by people, with who removed each one, and Restore,
 * which puts it back in the column it was in.
 */
export function RemovedCards({ canRestore, onClose, onOpen }: { canRestore: boolean; onClose: () => void; onOpen: (card: BoardCard) => void }) {
  const titleId = useId()
  const removed = useRemovedCards(true)
  const { restore } = useCardMutations()
  const [who, setWho] = useState<Who>('all')
  const [failure, setFailure] = useState<{ id: string; message: string } | null>(null)

  const cards = removed.data?.data ?? []
  const shown = who === 'all' ? cards : cards.filter((card) => card.removed_by?.type === who)

  function bringBack(card: BoardCard) {
    setFailure(null)
    restore.mutate(card, {
      onSuccess: () => toast('Card restored', { body: card.title }),
      onError: (error) => setFailure({ id: card.id, ...describeFailure(error, 'The card could not be restored.') }),
    })
  }

  return (
    <OpsDrawer className="ops-removed" labelledBy={titleId} onClose={onClose}>
      <header className="drawer__header ops-detail__header ops-detail__header--top">
        <div className="stack stack--tight">
          <h2 className="ops-detail__title" id={titleId}>
            Removed cards
          </h2>
          <p className="small faint">The last 30 days, newest first. Restore puts a card back where it was.</p>
        </div>
        <button type="button" className="btn btn--ghost btn--sm" aria-label="Close" onClick={onClose} data-autofocus>
          <X size={16} aria-hidden />
        </button>
      </header>

      <div className="drawer__body ops-removed__body">
        <div className="ops-removed__who" role="radiogroup" aria-label="Removed by">
          {WHO.map((option) => (
            <button
              key={option.value}
              type="button"
              role="radio"
              aria-checked={who === option.value}
              className={who === option.value ? 'ops-chip-toggle is-active' : 'ops-chip-toggle'}
              onClick={() => setWho(option.value)}
            >
              {option.label}
            </button>
          ))}
        </div>

        {removed.isLoading && (
          <p className="small muted">
            <LoaderCircle size={14} className="ops-spin" aria-hidden /> Loading
          </p>
        )}

        {removed.error !== null && (
          <p className="field__error small" role="alert">
            {removed.error instanceof ApiError ? removed.error.message : 'The removed cards could not be loaded.'}
          </p>
        )}

        {!removed.isLoading && removed.error === null && shown.length === 0 && (
          <p className="small faint">
            {who === 'agent' ? 'The bots have removed nothing' : who === 'user' ? 'Nobody has removed anything' : 'Nothing was removed'} in
            the last 30 days.
          </p>
        )}

        {shown.length > 0 && (
          <ul className="ops-removed__list">
            {shown.map((card) => (
              <li key={card.id} className="ops-removed__item" data-testid="ops-removed-card">
                <div className="ops-removed__main">
                  <button type="button" className="ops-removed__title" onClick={() => onOpen(card)}>
                    {card.title}
                  </button>
                  <p className="small faint">
                    {card.reference}
                    {card.property != null && `, ${card.property.name}`}
                  </p>
                  <p className="ops-removed__by small">
                    {card.removed_by?.type === 'agent' ? <Bot size={13} aria-hidden /> : <User size={13} aria-hidden />}
                    {card.removed_by !== null ? `Removed by ${card.removed_by.name}` : 'Removed'}
                    {card.removed_by?.type === 'agent' && ' (bot)'}
                    {card.removed_at !== null && (
                      <>
                        {', '}
                        <time dateTime={card.removed_at} title={formatMoment(card.removed_at)}>
                          {formatCompact(card.removed_at)}
                        </time>
                      </>
                    )}
                  </p>
                  {card.last_change != null && <p className="small muted">{card.last_change.summary}</p>}
                  {failure?.id === card.id && (
                    <p className="field__error small" role="alert">
                      {failure.message}
                    </p>
                  )}
                </div>

                {canRestore && (
                  <button
                    type="button"
                    className="btn btn--sm"
                    aria-label={`Restore ${card.title}`}
                    disabled={restore.isPending}
                    onClick={() => bringBack(card)}
                  >
                    <ArchiveRestore size={14} aria-hidden /> Restore
                  </button>
                )}
              </li>
            ))}
          </ul>
        )}
      </div>
    </OpsDrawer>
  )
}
