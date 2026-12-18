import { useEffect, useId, useRef, useState, type RefObject } from 'react'
import { ArrowRight, Check, Info, Sparkles, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import {
  ALL_PROPERTIES,
  failureText,
  pricingConflict,
  useAcceptSuggestions,
  useRequestSuggestions,
  type AssistantScope,
  type PricingConflict,
  type PricingSuggestion,
  type SuggestionBatch,
  type SuggestionEffect,
  type SuggestionRun,
} from '@/api/pricingAssistant'
import { Chip } from '@/components/Chip'
import { formatCompact, formatMoment } from '@/lib/datetime'
import {
  CONFIDENCE_COLOURS,
  CONFIDENCE_LABELS,
  changeKey,
  datesLabel,
  describeChange,
  formatAmount,
  formatPercentChange,
  formatPoints,
  hasEstimate,
  kindLabel,
} from './format'
import { UndoControls } from './UndoControls'
import type { UndoFlow } from './useUndoFlow'

/** A run on screen, and where it came from. */
export interface ShownRun extends SuggestionRun {
  source: 'chat' | 'request'
}

/** How far ahead "Get suggestions" looks. */
const HORIZONS = [30, 60, 90, 180] as const
const DEFAULT_HORIZON = 90

/** Changes listed before "Show all". */
const CHANGES_SHOWN = 3

type Outcome =
  | { type: 'applied'; batch: SuggestionBatch; count: number }
  | { type: 'conflict'; runId: string; conflict: PricingConflict }
  | { type: 'error'; runId: string; message: string; stale: boolean }

/**
 * The bot's suggestions for the scope, to choose from and accept.
 *
 * The list is one run of the algorithm, from "Get suggestions" or from a
 * reply in the chat; the server keeps the run, so Accept applies exactly what
 * is shown, and only the suggestions ticked. Applied ones stay in the list,
 * marked, and cannot be chosen again. If prices moved since the run, nothing
 * is applied and the list can be worked out again.
 */
export function SuggestionPanel({
  scope,
  scopeName,
  run,
  applied,
  canApply,
  canChangeSettings,
  batches,
  undo,
  anchor,
  onRun,
  onAccepted,
  onShowPrices,
}: {
  scope: AssistantScope
  scopeName: string | null
  run: ShownRun | null
  /** Suggestion id to the batch that applied it, for this run. */
  applied: Record<string, string>
  canApply: boolean
  /** Whether a suggested setting can be accepted too (the Pricing page's settings permission). */
  canChangeSettings: boolean
  /** The history as last read, for what has happened to a batch since. */
  batches: SuggestionBatch[]
  undo: UndoFlow
  /** The heading, for bringing the list into view from the chat. */
  anchor: RefObject<HTMLHeadingElement | null>
  onRun: (run: SuggestionRun) => void
  onAccepted: (runId: string, suggestionIds: string[], batch: SuggestionBatch) => void
  onShowPrices: (propertyId: string) => void
}) {
  const id = useId()
  const [horizon, setHorizon] = useState<number>(DEFAULT_HORIZON)
  const [chosen, setChosen] = useState<{ runId: string | null; ids: ReadonlySet<string> }>({ runId: null, ids: new Set() })
  const [outcome, setOutcome] = useState<Outcome | null>(null)
  const request = useRequestSuggestions()
  const accept = useAcceptSuggestions()

  const runId = run?.run_id ?? null
  const suggestions = run?.suggestions ?? []
  const expired = run?.expired === true
  // A suggested setting also needs the settings permission; without it the
  // server refuses the whole batch, so it is not offered.
  const allowed = (suggestion: PricingSuggestion) =>
    canApply && !expired && (canChangeSettings || !changesSettings(suggestion))
  const selectable = suggestions.filter((suggestion) => allowed(suggestion) && applied[suggestion.id] === undefined)
  // A choice belongs to its run: a new list starts with nothing ticked.
  const ids = chosen.runId === runId ? chosen.ids : new Set<string>()
  const picked = selectable.filter((suggestion) => ids.has(suggestion.id))
  const everything = selectable.length > 0 && picked.length === selectable.length

  const choose = (next: ReadonlySet<string>) => setChosen({ runId, ids: next })

  const toggle = (suggestionId: string) => {
    const next = new Set(ids)
    if (next.has(suggestionId)) next.delete(suggestionId)
    else next.add(suggestionId)
    choose(next)
  }

  const ask = () =>
    request.mutate(
      { scope, horizonDays: horizon },
      {
        onSuccess: (result) => {
          onRun(result.data)
          setOutcome((current) => (current?.type === 'applied' ? current : null))
        },
      },
    )

  const acceptChosen = () => {
    if (run === null || picked.length === 0 || accept.isPending) return

    const suggestionIds = picked.map((suggestion) => suggestion.id)
    const forRun = run.run_id

    accept.mutate(
      { runId: forRun, suggestionIds },
      {
        onSuccess: (result) => {
          onAccepted(forRun, suggestionIds, result.data)
          choose(new Set())
          setOutcome({ type: 'applied', batch: result.data, count: suggestionIds.length })
        },
        onError: (failure) => {
          const conflict = pricingConflict(failure)
          setOutcome(
            conflict !== null
              ? { type: 'conflict', runId: forRun, conflict }
              : {
                  type: 'error',
                  runId: forRun,
                  message: failureText(failure, 'The suggestions could not be applied.'),
                  stale: failure instanceof ApiError && failure.isValidation,
                },
          )
        },
      },
    )
  }

  const shownOutcome = outcome === null || outcome.type === 'applied' || outcome.runId === runId ? outcome : null
  const scopeText = scopeName ?? 'all properties'

  return (
    <section className="card pb-panel" aria-labelledby={`${id}-title`}>
      <header className="card__header">
        <h2 id={`${id}-title`} className="pb-heading" ref={anchor} tabIndex={-1}>
          Suggestions
        </h2>
        <div className="pb-panel__ask">
          <label className="sr-only" htmlFor={`${id}-horizon`}>
            Look ahead
          </label>
          <select id={`${id}-horizon`} value={horizon} onChange={(event) => setHorizon(Number(event.target.value))}>
            {HORIZONS.map((days) => (
              <option key={days} value={days}>
                Next {days} days
              </option>
            ))}
          </select>
          <button type="button" className="btn btn--sm" onClick={ask} disabled={request.isPending}>
            <Sparkles aria-hidden /> {request.isPending ? 'Working...' : 'Get suggestions'}
          </button>
        </div>
      </header>

      <div className="card__body pb-panel__body">
        {request.isError && (
          <div className="notice notice--error" role="alert">
            No suggestions: {failureText(request.error, 'the bot could not be reached.')}
          </div>
        )}

        {shownOutcome !== null && (
          <OutcomeNotice
            outcome={shownOutcome}
            batches={batches}
            undo={undo}
            canApply={canApply}
            refreshing={request.isPending}
            onRefresh={ask}
            onDismiss={() => setOutcome(null)}
            onShowPrices={onShowPrices}
          />
        )}

        {run === null ? (
          <div className="pb-empty">
            <p>
              Get suggestions for {scopeText}: what to change and why, and what it should do to price, occupancy and
              revenue where your data can tell. Or ask in the chat. Nothing changes until you accept.
            </p>
          </div>
        ) : (
          <>
            <p className="small muted pb-panel__source">
              {run.source === 'chat' ? 'From the chat' : 'Worked out'}{' '}
              <time dateTime={run.generated_at} title={formatMoment(run.generated_at)}>
                {formatCompact(run.generated_at)}
              </time>
              {', '}
              {suggestions.length === 1 ? '1 suggestion' : `${suggestions.length} suggestions`}, most useful first.
            </p>

            {run.notes.length > 0 && (
              <ul className="pb-notes">
                {run.notes.map((note, index) => (
                  <li key={index}>{note}</li>
                ))}
              </ul>
            )}

            {expired && suggestions.length > 0 && (
              <div className="notice notice--warning pb-expired">
                <p className="pb-outcome__title">
                  These suggestions are more than a day old, so they can no longer be accepted. Get fresh ones for
                  today&apos;s prices.
                </p>
                <div className="row wrap">
                  <button type="button" className="btn btn--sm" onClick={ask} disabled={request.isPending}>
                    {request.isPending ? 'Working...' : 'Get fresh suggestions'}
                  </button>
                </div>
              </div>
            )}

            {suggestions.length === 0 ? (
              <div className="pb-empty">
                <p>Nothing to change for {scopeText} right now. Ask again after the next bookings come in.</p>
              </div>
            ) : (
              <>
                {expired ? null : canApply ? (
                  <SelectAll
                    total={selectable.length}
                    picked={picked.length}
                    onAll={() => choose(everything ? new Set() : new Set(selectable.map((suggestion) => suggestion.id)))}
                  />
                ) : (
                  <p className="small muted">
                    You can read these suggestions. Accepting them needs permission to change calendar prices.
                  </p>
                )}

                <ul className="pb-suggestions">
                  {suggestions.map((suggestion) => (
                    <SuggestionRow
                      key={suggestion.id}
                      suggestion={suggestion}
                      showProperty={scope === ALL_PROPERTIES}
                      selectable={allowed(suggestion) && applied[suggestion.id] === undefined}
                      applied={applied[suggestion.id] !== undefined}
                      blocked={
                        canApply && !expired && !canChangeSettings && changesSettings(suggestion)
                          ? 'Accepting a setting needs permission to manage pricing settings.'
                          : null
                      }
                      checked={ids.has(suggestion.id)}
                      onToggle={() => toggle(suggestion.id)}
                    />
                  ))}
                </ul>

                {canApply && !expired && (
                  <div className="pb-accept">
                    <span className="pb-accept__count" aria-live="polite">
                      {picked.length === 0 ? 'None selected' : `${picked.length} selected`}
                    </span>
                    <button
                      type="button"
                      className="btn btn--primary"
                      disabled={picked.length === 0 || accept.isPending}
                      onClick={acceptChosen}
                    >
                      <Check aria-hidden size={16} /> {accept.isPending ? 'Applying...' : 'Accept'}
                    </button>
                  </div>
                )}
              </>
            )}

            <p className="small faint pb-panel__channels">
              Accepted prices go where a price you change by hand goes: to the channels already set to take rates from
              Habitat, and nowhere else.
            </p>
          </>
        )}
      </div>
    </section>
  )
}

function SelectAll({ total, picked, onAll }: { total: number; picked: number; onAll: () => void }) {
  const box = useRef<HTMLInputElement>(null)
  const some = picked > 0 && picked < total

  // A box that is neither ticked nor clear: some of the list is chosen.
  useEffect(() => {
    if (box.current !== null) box.current.indeterminate = some
  }, [some])

  return (
    <div className="pb-selectall">
      <label className="pb-selectall__label">
        <input ref={box} type="checkbox" checked={total > 0 && picked === total} disabled={total === 0} onChange={onAll} />
        <span>Select all</span>
      </label>
      <span className="small muted">
        {total === 0 ? 'Nothing left to choose' : `${picked} of ${total} selected`}
      </span>
    </div>
  )
}

function OutcomeNotice({
  outcome,
  batches,
  undo,
  canApply,
  refreshing,
  onRefresh,
  onDismiss,
  onShowPrices,
}: {
  outcome: Outcome
  batches: SuggestionBatch[]
  undo: UndoFlow
  canApply: boolean
  refreshing: boolean
  onRefresh: () => void
  onDismiss: () => void
  onShowPrices: (propertyId: string) => void
}) {
  const dismiss = (
    <button type="button" className="btn btn--ghost btn--sm pb-outcome__close" onClick={onDismiss} aria-label="Dismiss">
      <X aria-hidden size={14} />
    </button>
  )

  if (outcome.type === 'conflict') {
    return (
      <div className="notice notice--warning pb-outcome" role="alert">
        {dismiss}
        <p className="pb-outcome__title">
          {outcome.conflict.message.trim() !== ''
            ? outcome.conflict.message
            : 'Prices changed since these suggestions were made.'}{' '}
          Nothing was applied.
        </p>
        {outcome.conflict.conflicts.length > 0 && (
          <ul className="pb-conflict__list">
            {outcome.conflict.conflicts.map((item, index) => (
              <li key={index}>{item}</li>
            ))}
          </ul>
        )}
        <div className="row wrap">
          <button type="button" className="btn btn--sm" onClick={onRefresh} disabled={refreshing}>
            {refreshing ? 'Working...' : 'Refresh suggestions'}
          </button>
        </div>
      </div>
    )
  }

  if (outcome.type === 'error') {
    return (
      <div className="notice notice--error pb-outcome" role="alert">
        {dismiss}
        <p className="pb-outcome__title">Nothing was applied: {outcome.message}</p>
        {outcome.stale && (
          <div className="row wrap">
            <button type="button" className="btn btn--sm" onClick={onRefresh} disabled={refreshing}>
              {refreshing ? 'Working...' : 'Get fresh suggestions'}
            </button>
          </div>
        )}
      </div>
    )
  }

  // What has happened to the batch since: the history is read again after an undo.
  const batch = batches.find((row) => row.id === outcome.batch.id) ?? outcome.batch
  const properties = [...new Set(batch.suggestions.map((suggestion) => suggestion.property_id))]
  const only = properties.length === 1 ? properties[0] : undefined

  if (batch.status === 'undone') {
    return (
      <div className="notice notice--info pb-outcome" role="status">
        {dismiss}
        <p className="pb-outcome__title">Undone. The prices and settings are back to what they were.</p>
      </div>
    )
  }

  return (
    <div className="notice notice--info pb-outcome" role="status">
      {dismiss}
      <p className="pb-outcome__title">
        <strong>Applied.</strong>{' '}
        {outcome.count === 1 ? '1 suggestion' : `${outcome.count} suggestions`}: {batch.summary}.
      </p>
      <div className="row wrap pb-outcome__actions">
        <UndoControls batch={batch} origin="notice" undo={undo} canApply={canApply} />
        {only !== undefined && (
          <button type="button" className="btn btn--ghost btn--sm" onClick={() => onShowPrices(only)}>
            See the prices
          </button>
        )}
      </div>
    </div>
  )
}

/** Whether accepting it would change a setting rather than nights only. */
function changesSettings(suggestion: PricingSuggestion): boolean {
  return suggestion.changes.some((change) => change.type === 'setting')
}

function SuggestionRow({
  suggestion,
  showProperty,
  selectable,
  applied,
  blocked,
  checked,
  onToggle,
}: {
  suggestion: PricingSuggestion
  showProperty: boolean
  selectable: boolean
  applied: boolean
  /** Why this one cannot be chosen by this person, when that is so. */
  blocked: string | null
  checked: boolean
  onToggle: () => void
}) {
  const id = useId()
  const [why, setWhy] = useState(false)
  const dates = datesLabel(suggestion.dates)

  return (
    <li
      className={`pb-suggestion${checked && selectable ? ' is-selected' : ''}${applied ? ' is-applied' : ''}${why ? ' is-open' : ''}`}
      data-testid={`suggestion-${suggestion.id}`}
    >
      <div className="pb-suggestion__pick">
        {selectable ? (
          <input id={`${id}-pick`} type="checkbox" checked={checked} onChange={onToggle} aria-describedby={`${id}-meta`} />
        ) : applied ? (
          <span className="pb-suggestion__done" title="Applied">
            <Check aria-hidden size={14} />
          </span>
        ) : null}
      </div>

      <div className="pb-suggestion__main">
        <div className="pb-suggestion__head">
          {selectable ? (
            <label htmlFor={`${id}-pick`} className="pb-suggestion__title">
              {suggestion.title}
            </label>
          ) : (
            <span className="pb-suggestion__title">{suggestion.title}</span>
          )}
          {applied && <Chip label="Applied" colour="emerald" />}
        </div>

        <p id={`${id}-meta`} className="pb-suggestion__meta">
          {showProperty && <span>{suggestion.property_name}</span>}
          {dates !== null && <span>{dates}</span>}
          <span>{kindLabel(suggestion.kind)}</span>
        </p>

        <Effect effect={suggestion.effect} currency={suggestion.currency} />

        <div className="pb-suggestion__why">
          <button
            type="button"
            className="pb-why-toggle"
            aria-expanded={why}
            aria-controls={`${id}-reason`}
            onClick={() => setWhy(!why)}
          >
            {why ? 'Hide why' : 'Why'}
          </button>
          <p id={`${id}-reason`} className="pb-suggestion__reason">
            {suggestion.reason}
          </p>
        </div>

        <Changes suggestion={suggestion} />

        {suggestion.data_missing !== null && suggestion.data_missing.trim() !== '' && (
          <p className="pb-suggestion__missing">
            <Info aria-hidden size={14} />
            <span>
              <strong>Missing data:</strong> {suggestion.data_missing}
            </span>
          </p>
        )}

        {blocked !== null && <p className="small muted pb-suggestion__blocked">{blocked}</p>}
      </div>
    </li>
  )
}

function Effect({ effect, currency }: { effect: SuggestionEffect | null; currency: string }) {
  const tone = (value: number) => (value > 0 ? ' is-up' : value < 0 ? ' is-down' : '')

  return (
    <div className="pb-effect">
      <span className="pb-effect__label">Expected effect</span>
      {hasEstimate(effect) ? (
        <span className="pb-effect__figures">
          {effect.price_change_pct !== null && (
            <span className="pb-figure">
              Price <strong>{formatPercentChange(effect.price_change_pct)}</strong>
            </span>
          )}
          {effect.occupancy_change_pts !== null && (
            <span className={`pb-figure${tone(effect.occupancy_change_pts)}`}>
              Occupancy <strong>{formatPoints(effect.occupancy_change_pts)}</strong>
            </span>
          )}
          {effect.revenue_change !== null ? (
            <span className={`pb-figure${tone(effect.revenue_change)}`}>
              Revenue <strong>{formatAmount(effect.revenue_change, currency, { signed: true })}</strong>
            </span>
          ) : (
            <span className="pb-figure pb-figure--none">Revenue: not enough data</span>
          )}
        </span>
      ) : (
        <span className="pb-effect__none">Not enough data to estimate</span>
      )}
      {effect !== null && (
        <Chip
          label={CONFIDENCE_LABELS[effect.confidence] ?? `Confidence: ${String(effect.confidence)}`}
          colour={CONFIDENCE_COLOURS[effect.confidence] ?? 'slate'}
        />
      )}
      {effect !== null && effect.basis.trim() !== '' && <p className="pb-effect__basis">{effect.basis}</p>}
    </div>
  )
}

function Changes({ suggestion }: { suggestion: PricingSuggestion }) {
  const [all, setAll] = useState(false)
  const { changes } = suggestion
  const shown = all ? changes : changes.slice(0, CHANGES_SHOWN)

  if (changes.length === 0) return null

  return (
    <div className="pb-changes">
      <ul aria-label={`What Accept changes: ${changes.length === 1 ? '1 change' : `${changes.length} changes`}`}>
        {shown.map((change, index) => {
          const { what, from, to } = describeChange(change, suggestion.currency)

          return (
            <li key={changeKey(change, index)} className="pb-change">
              <span className="pb-change__what">{what}</span>
              <span className="sr-only">: </span>
              <span className="pb-change__values">
                <span className="pb-change__from">{from}</span>
                <ArrowRight aria-hidden size={13} />
                <span className="sr-only"> to </span>
                <strong className="pb-change__to">{to}</strong>
              </span>
            </li>
          )
        })}
      </ul>
      {changes.length > CHANGES_SHOWN && (
        <button type="button" className="pb-more" aria-expanded={all} onClick={() => setAll(!all)}>
          {all ? 'Show fewer' : `Show all ${changes.length} changes`}
        </button>
      )}
    </div>
  )
}
