import { useId, useState, type ReactNode } from 'react'
import { Info } from 'lucide-react'
import { ALL_PROPERTIES, useAssistantInsights, type AssistantScope, type PropertyInsight } from '@/api/pricingAssistant'
import { QueryState } from '@/components/QueryState'
import { formatAmount, formatDays, formatNights, formatShare, formatSignedShare } from './format'

/** Cards shown before "Show all". */
const CARDS_SHOWN = 3

type MetricKey = keyof PropertyInsight['metrics']

interface Metric {
  key: MetricKey
  label: ReactNode
  value: (value: number, currency: string) => string
  /** Drawn as a bar too: a share between 0 and 1. */
  share?: boolean
}

const METRICS: Metric[] = [
  { key: 'occupancy_next_30', label: 'Booked, next 30 nights', value: formatShare, share: true },
  { key: 'occupancy_next_90', label: 'Booked, next 90 nights', value: formatShare, share: true },
  { key: 'occupancy_last_90', label: 'Booked, last 90 nights', value: formatShare, share: true },
  { key: 'adr_last_90', label: 'Average rate, last 90 nights', value: (value, currency) => formatAmount(value, currency) },
  {
    key: 'revpar_last_90',
    label: (
      <>
        <abbr title="Revenue per available night">RevPAR</abbr>, last 90 nights
      </>
    ),
    value: (value, currency) => formatAmount(value, currency),
  },
  { key: 'avg_lead_time_days', label: 'Booked ahead, on average', value: formatDays },
  { key: 'avg_length_of_stay', label: 'Average stay', value: formatNights },
  { key: 'gap_nights_next_60', label: 'Gap nights, next 60 days', value: (value) => String(Math.round(value)) },
  { key: 'weekend_premium_observed', label: 'Weekend premium seen', value: formatSignedShare },
]

/**
 * How each property in scope is doing, from Habitat's own bookings and
 * prices: the same figures the bot reasons from, with what it could not
 * work out said plainly rather than filled in.
 */
export function InsightCards({ scope, onAsk }: { scope: AssistantScope; onAsk: (propertyId: string) => void }) {
  const id = useId()
  const insights = useAssistantInsights(scope)
  const [all, setAll] = useState(false)
  const rows = insights.data?.data ?? []
  const shown = all ? rows : rows.slice(0, CARDS_SHOWN)

  return (
    <section className="pb-insights" aria-labelledby={`${id}-title`}>
      <div className="pb-section-head">
        <h2 id={`${id}-title`} className="pb-subheading">
          How {scope === ALL_PROPERTIES ? 'your properties are' : 'it is'} doing
        </h2>
        <span className="small muted">From your own bookings and prices in Habitat. No outside market data.</span>
      </div>

      <QueryState
        isLoading={insights.isLoading}
        error={insights.error}
        isEmpty={rows.length === 0}
        emptyTitle="No figures yet"
        emptyBody="Figures appear once a property has nights and bookings in Habitat."
      >
        <div className="pb-insights__grid">
          {shown.map((insight) => (
            <InsightCard
              key={insight.property_id}
              insight={insight}
              onAsk={scope === ALL_PROPERTIES ? () => onAsk(insight.property_id) : undefined}
            />
          ))}
        </div>
        {rows.length > CARDS_SHOWN && (
          <button type="button" className="pb-more" aria-expanded={all} onClick={() => setAll(!all)}>
            {all ? 'Show fewer' : `Show all ${rows.length} properties`}
          </button>
        )}
      </QueryState>
    </section>
  )
}

function InsightCard({ insight, onAsk }: { insight: PropertyInsight; onAsk: (() => void) | undefined }) {
  return (
    <article className="pb-insight" data-testid={`insight-${insight.property_id}`}>
      <header className="pb-insight__head">
        <h3>{insight.property_name}</h3>
        {onAsk !== undefined && (
          <button
            type="button"
            className="btn btn--ghost btn--sm"
            onClick={onAsk}
            aria-label={`Ask the bot about ${insight.property_name}`}
          >
            Ask the bot
          </button>
        )}
      </header>

      <dl className="pb-metrics">
        {METRICS.map((metric) => {
          const value = insight.metrics[metric.key]

          return (
            <div key={metric.key} className="pb-metric">
              <dt>{metric.label}</dt>
              <dd>
                {value === null || value === undefined || !Number.isFinite(value) ? (
                  <span className="pb-metric__none">No data</span>
                ) : (
                  <>
                    <span className="pb-metric__value">{metric.value(value, insight.currency)}</span>
                    {metric.share === true && (
                      <span className="pb-meter" aria-hidden="true">
                        <span style={{ width: `${Math.max(0, Math.min(1, value)) * 100}%` }} />
                      </span>
                    )}
                  </>
                )}
              </dd>
            </div>
          )
        })}
      </dl>

      {insight.data_notes.length > 0 && (
        <ul className="pb-insight__notes" aria-label="About these figures">
          {insight.data_notes.map((note, index) => (
            <li key={index}>
              <Info aria-hidden size={13} />
              <span>{note}</span>
            </li>
          ))}
        </ul>
      )}
    </article>
  )
}
