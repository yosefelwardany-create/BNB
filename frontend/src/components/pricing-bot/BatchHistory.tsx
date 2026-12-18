import { useId, useState } from 'react'
import { ArrowRight } from 'lucide-react'
import type { UseQueryResult } from '@tanstack/react-query'
import type { SuggestionBatch } from '@/api/pricingAssistant'
import { Chip } from '@/components/Chip'
import { QueryState } from '@/components/QueryState'
import { formatMoment } from '@/lib/datetime'
import { describeBatchChange, kindLabel } from './format'
import { UndoControls } from './UndoControls'
import type { UndoFlow } from './useUndoFlow'

/** Batches listed before "Show older". */
const BATCHES_SHOWN = 5

/** Suggestions listed in a batch before "Show all". */
const ITEMS_SHOWN = 3

/**
 * Every batch of accepted suggestions, newest first, each with what it
 * applied and an Undo that puts every price and setting it changed back
 * exactly as it was.
 */
export function BatchHistory({
  batches,
  canApply,
  undo,
}: {
  batches: UseQueryResult<{ data: SuggestionBatch[] }>
  canApply: boolean
  undo: UndoFlow
}) {
  const id = useId()
  const [older, setOlder] = useState(false)
  const rows = batches.data?.data ?? []
  const shown = older ? rows : rows.slice(0, BATCHES_SHOWN)

  return (
    <section className="card pb-history" aria-labelledby={`${id}-title`}>
      <header className="card__header">
        <h2 id={`${id}-title`} className="pb-heading">
          History
        </h2>
        <span className="small muted">Accepted suggestions, newest first</span>
      </header>
      <div className="card__body">
        <QueryState
          isLoading={batches.isLoading}
          error={batches.error}
          isEmpty={rows.length === 0}
          emptyTitle="Nothing accepted yet"
          emptyBody="Suggestions you accept are listed here, each batch with an Undo that puts its prices and settings back exactly."
        >
          <ol className="pb-batches" aria-label="Accepted batches">
            {shown.map((batch) => (
              <BatchRow key={batch.id} batch={batch} canApply={canApply} undo={undo} />
            ))}
          </ol>
          {rows.length > BATCHES_SHOWN && (
            <button type="button" className="pb-more" aria-expanded={older} onClick={() => setOlder(!older)}>
              {older ? 'Show fewer' : `Show all ${rows.length}`}
            </button>
          )}
        </QueryState>
      </div>
    </section>
  )
}

function BatchRow({ batch, canApply, undo }: { batch: SuggestionBatch; canApply: boolean; undo: UndoFlow }) {
  const id = useId()
  const [all, setAll] = useState(false)
  const [changesOpen, setChangesOpen] = useState(false)
  const items = all ? batch.suggestions : batch.suggestions.slice(0, ITEMS_SHOWN)
  const undone = batch.status === 'undone'
  const changes = batch.changes ?? []
  const notes = batch.undo_notes ?? []

  return (
    <li className={`pb-batch${undone ? ' is-undone' : ''}`} data-testid={`batch-${batch.id}`}>
      <div className="pb-batch__head">
        <strong className="pb-batch__summary">{batch.summary}</strong>
        <Chip label={undone ? 'Undone' : 'Applied'} colour={undone ? 'slate' : 'emerald'} />
      </div>

      <p className="small muted pb-batch__who">
        Accepted{batch.created_by !== null && <> by {batch.created_by.name}</>},{' '}
        <time dateTime={batch.created_at}>{formatMoment(batch.created_at)}</time>.
        {undone && (
          <>
            {' '}
            Undone{batch.undone_by !== null && <> by {batch.undone_by.name}</>}
            {batch.undone_at !== null && (
              <>
                , <time dateTime={batch.undone_at}>{formatMoment(batch.undone_at)}</time>
              </>
            )}
            .
          </>
        )}
        {undone && batch.undo_forced === true && <> It put back what was there over changes made by hand since.</>}
      </p>

      {undone && notes.length > 0 && (
        <ul className="small muted pb-batch__notes" aria-label="About this undo">
          {notes.map((note, index) => (
            <li key={index}>{note}</li>
          ))}
        </ul>
      )}

      {batch.suggestions.length > 0 && (
        <ul className="pb-batch__items">
          {items.map((suggestion) => (
            <li key={suggestion.id}>
              <span>{suggestion.title}</span>
              <span className="pb-batch__where">
                {suggestion.property_name}, {kindLabel(suggestion.kind).toLowerCase()}
              </span>
            </li>
          ))}
        </ul>
      )}
      {batch.suggestions.length > ITEMS_SHOWN && (
        <button type="button" className="pb-more" aria-expanded={all} onClick={() => setAll(!all)}>
          {all ? 'Show fewer' : `Show all ${batch.suggestions.length} suggestions`}
        </button>
      )}

      {changes.length > 0 && (
        <>
          <button
            type="button"
            className="pb-more"
            aria-expanded={changesOpen}
            aria-controls={`${id}-changes`}
            onClick={() => setChangesOpen(!changesOpen)}
          >
            {changesOpen ? 'Hide what it changed' : `What it changed (${changes.length})`}
          </button>
          {changesOpen && (
            <ul id={`${id}-changes`} className="pb-batch__changes" aria-label="What it changed">
              {changes.map((change, index) => {
                const text = describeBatchChange(change)

                return (
                  <li key={index} className="pb-change">
                    <span className="pb-change__what">{text.what}</span>
                    <span className="sr-only">: </span>
                    <span className="pb-change__values">
                      <span className="pb-change__from">{text.from}</span>
                      <ArrowRight aria-hidden size={13} />
                      <span className="sr-only"> to </span>
                      <strong className="pb-change__to">{text.to}</strong>
                    </span>
                  </li>
                )
              })}
            </ul>
          )}
        </>
      )}

      <UndoControls batch={batch} origin="history" undo={undo} canApply={canApply} />
    </li>
  )
}
