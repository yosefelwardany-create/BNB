import { useId, useRef, useState, type KeyboardEvent } from 'react'
import { Tags } from 'lucide-react'
import {
  ALL_PROPERTIES,
  APPLY_PERMISSIONS,
  useSuggestionBatches,
  type AssistantScope,
  type SuggestionBatch,
  type SuggestionRun,
} from '@/api/pricingAssistant'
import { NewBadge } from '@/components/NewBadge'
import { useAuth } from '@/lib/auth'
import { toast } from '@/lib/toast'
import { BatchHistory } from './BatchHistory'
import { BotChat } from './BotChat'
import { PRICING_BOT_NAME, PricingBotFace } from './BotFace'
import { InsightCards } from './InsightCards'
import { SuggestionPanel, type ShownRun } from './SuggestionPanel'
import { useUndoFlow } from './useUndoFlow'

export type PricingView = 'prices' | 'bot'

/** Run id to suggestion id to the batch that applied it. */
type Applied = Record<string, Record<string, string>>

/** The marks a batch put on its runs' suggestions, taken off once it is undone. */
function withoutBatch(applied: Applied, batchId: string): Applied {
  return Object.fromEntries(
    Object.entries(applied).map(([runId, marks]) => [
      runId,
      Object.fromEntries(Object.entries(marks).filter(([, batch]) => batch !== batchId)),
    ]),
  )
}

/**
 * Manage > Pricing > Pricing bot.
 *
 * One bot for every property: the same method everywhere, tailored to each
 * property's own bookings, prices and settings. Chat with it about all of
 * them or one, see the figures it reasons from, choose which of its
 * suggestions to accept, and undo any accepted batch from the history.
 *
 * The scope (every property, or one) lives in the address (`?bot=all` or
 * `?bot=<property>`), so the property's own pricing view can open the bot
 * about that property and a link can be shared.
 */
export function PricingBot({
  properties,
  scope: wanted,
  onScope,
  onShowPrices,
}: {
  properties: { id: string; name: string }[]
  scope: AssistantScope
  onScope: (scope: AssistantScope) => void
  /** Back to the prices, on a property. */
  onShowPrices: (propertyId: string) => void
}) {
  const id = useId()
  const { can } = useAuth()
  const canApply = APPLY_PERMISSIONS.every((permission) => can(permission))
  // A suggested setting is saved like the Pricing page's own settings.
  const canChangeSettings = can('revenue.manage')
  // A property named by the address counts only once it is one of this person's.
  const scope = wanted === ALL_PROPERTIES || properties.some((property) => property.id === wanted) ? wanted : ALL_PROPERTIES
  const scopeName = properties.find((property) => property.id === scope)?.name ?? null

  // The list on screen for each scope, and which of its suggestions are applied.
  const [runs, setRuns] = useState<Record<string, ShownRun>>({})
  const [applied, setApplied] = useState<Applied>({})
  const anchor = useRef<HTMLHeadingElement>(null)
  const batches = useSuggestionBatches()

  const undo = useUndoFlow({
    onUndone: (batch: SuggestionBatch) => {
      setApplied((current) => withoutBatch(current, batch.id))
      toast('Undone', { body: `${batch.summary}: back to what they were.` })
    },
  })

  const run = runs[scope] ?? null
  const show = (next: SuggestionRun, source: ShownRun['source']) =>
    setRuns((current) => ({ ...current, [scope]: { ...next, source } }))

  // From a reply in the chat: the list takes its suggestions and comes into view.
  const review = (next: SuggestionRun) => {
    show(next, 'chat')
    requestAnimationFrame(() => {
      anchor.current?.scrollIntoView?.({ block: 'start', behavior: 'smooth' })
      anchor.current?.focus({ preventScroll: true })
    })
  }

  return (
    <div className="pricing-bot">
      <div className="card pb-intro">
        <PricingBotFace size={48} className="pb-intro__face" />
        <div className="pb-intro__text">
          <h2 className="pb-intro__title">{PRICING_BOT_NAME}</h2>
          <p className="small muted">
            One method for every property, worked out from each one&apos;s own bookings, prices and settings. It
            suggests; nothing changes until you accept, and every accepted batch can be undone.
          </p>
        </div>
        <div className="pb-scope">
          <label htmlFor={`${id}-scope`}>Ask about</label>
          <select id={`${id}-scope`} value={scope} onChange={(event) => onScope(event.target.value)}>
            <option value={ALL_PROPERTIES}>All properties</option>
            {properties.map((property) => (
              <option key={property.id} value={property.id}>
                {property.name}
              </option>
            ))}
          </select>
        </div>
      </div>

      <InsightCards scope={scope} onAsk={onScope} />

      <div className="pb-main">
        <BotChat
          key={`chat:${scope}`}
          scope={scope}
          scopeName={scopeName}
          activeRunId={run?.run_id ?? null}
          onSuggestions={(next) => show(next, 'chat')}
          onReview={review}
        />
        <SuggestionPanel
          key={`suggestions:${scope}`}
          scope={scope}
          scopeName={scopeName}
          run={run}
          applied={run === null ? {} : (applied[run.run_id] ?? {})}
          canApply={canApply}
          canChangeSettings={canChangeSettings}
          batches={batches.data?.data ?? []}
          undo={undo}
          anchor={anchor}
          onRun={(next) => show(next, 'request')}
          onAccepted={(runId, suggestionIds, batch) =>
            setApplied((current) => ({
              ...current,
              [runId]: { ...current[runId], ...Object.fromEntries(suggestionIds.map((suggestionId) => [suggestionId, batch.id])) },
            }))
          }
          onShowPrices={onShowPrices}
        />
      </div>

      <BatchHistory batches={batches} canApply={canApply} undo={undo} />
    </div>
  )
}

/**
 * The Pricing page's two views: the prices themselves and the bot. Tabs to
 * assistive technology and the keyboard (the arrow keys move between them).
 */
export function PricingViewTabs({ view, onView }: { view: PricingView; onView: (view: PricingView) => void }) {
  const tabs: { value: PricingView; label: string }[] = [
    { value: 'prices', label: 'Prices' },
    { value: 'bot', label: PRICING_BOT_NAME },
  ]

  const onKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
    if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft' && event.key !== 'Home' && event.key !== 'End') return

    event.preventDefault()
    const next = event.key === 'Home' ? 'prices' : event.key === 'End' ? 'bot' : view === 'prices' ? 'bot' : 'prices'
    onView(next)
    event.currentTarget.querySelector<HTMLElement>(`[data-view="${next}"]`)?.focus()
  }

  return (
    <div className="segmented pricing-views" role="tablist" aria-label="Pricing" onKeyDown={onKeyDown}>
      {tabs.map((tab) => {
        const selected = tab.value === view

        return (
          <button
            key={tab.value}
            type="button"
            role="tab"
            id={`pricing-view-${tab.value}`}
            data-view={tab.value}
            aria-selected={selected}
            tabIndex={selected ? 0 : -1}
            className={`segmented__option${selected ? ' segmented__option--active' : ''}`}
            onClick={() => onView(tab.value)}
          >
            {selected && <span className="segmented__thumb" aria-hidden="true" />}
            {tab.value === 'bot' ? <PricingBotFace size={18} /> : <Tags aria-hidden size={15} />}
            <span>{tab.label}</span>
            {tab.value === 'bot' && <NewBadge feature="pricing-bot" />}
          </button>
        )
      })}
    </div>
  )
}

/** On a property's pricing: the bot, about that property. */
export function AskPricingBotButton({ propertyName, onClick }: { propertyName: string | null; onClick: () => void }) {
  return (
    <button
      type="button"
      className="btn pb-ask"
      onClick={onClick}
      aria-label={propertyName === null ? 'Ask the pricing bot' : `Ask the pricing bot about ${propertyName}`}
    >
      <PricingBotFace size={20} />
      <span>Ask the pricing bot</span>
    </button>
  )
}
