import { useId } from 'react'
import { ChartLine } from 'lucide-react'
import type { PricingNight } from '@/api/pricing'
import type { Money } from '@/api/types'
import { Chip } from '@/components/Chip'
import { formatMoney } from '@/lib/format'
import { formatPrice, moneyOf, nightLabel, percent, PREVIEW_SPANS, weekday, type PreviewSpan } from './format'
import { ManualPriceButton } from './ManualPriceEditor'
import { nightKey, type ManualPriceFailure, type ManualPriceTarget } from './manualPrices'

/**
 * The live preview: the coming nights' base rate against what they would be
 * charged with the strategies as they are set on the page, saved or not.
 *
 * Drawn as inline SVG, one column a night. The base rate is a step line; a
 * bar runs from it to the final price, up or down, and a cap marks the final
 * price. The floor is a dashed line. Booked nights are shaded, and booked,
 * manual-price and floor-held nights are marked under the chart. The plot
 * stretches to the card (`preserveAspectRatio="none"`), so it draws only
 * rectangles and lines that stretch cleanly; text sits outside it in HTML.
 *
 * The text alternative is a summary sentence (read out as it changes) and a
 * night-by-night table one click away. The page's 30-night table below shows
 * the saved settings.
 *
 * A night with a manual price can be changed or cleared from here for
 * whoever may edit the calendar: its diamond under the chart and its row in
 * the table open the manual price editor, and so does clicking its column.
 */

export type PreviewStatus = 'loading' | 'ready' | 'updating' | 'invalid' | 'error'

/** What the preview and the 30-night table need to offer a night's manual price editor. */
export interface ManualPriceControls {
  /** The night's editor target, or null when it has no manual price (or one is on its way). */
  targetFor: (night: PricingNight) => ManualPriceTarget | null
  open: (target: ManualPriceTarget, anchor: HTMLElement | SVGElement) => void
  /** The night whose editor is open. */
  openKey: string | null
  failureFor: (listingId: string, date: string) => ManualPriceFailure | null
}

export function PreviewStrip({
  nights,
  floor,
  span,
  status,
  message,
  modeNote,
  notes,
  manual,
  onSpan,
}: {
  nights: PricingNight[] | undefined
  floor: Money | null
  span: PreviewSpan
  status: PreviewStatus
  message: string | null
  modeNote: string
  notes: string[]
  /** Absent for somebody who may not change the calendar. */
  manual?: ManualPriceControls
  onSpan: (span: PreviewSpan) => void
}) {
  const id = useId()
  const shown = (nights ?? []).slice(0, span)

  return (
    <section className="card pricing-preview" aria-labelledby={`${id}-title`}>
      <header className="card__header pricing-preview__header">
        <h2 id={`${id}-title`} className="pricing-heading">
          <ChartLine size={18} aria-hidden /> Live preview
        </h2>
        <div className="segmented pricing-preview__span" role="group" aria-label="Nights shown">
          {PREVIEW_SPANS.map((option) => (
            <button
              key={option}
              type="button"
              className={`segmented__option${span === option ? ' segmented__option--active' : ''}`}
              aria-pressed={span === option}
              onClick={() => onSpan(option)}
            >
              {span === option && <span className="segmented__thumb" aria-hidden="true" />}
              {option} nights
            </button>
          ))}
        </div>
      </header>
      <div className="card__body stack">
        <p className="small muted pricing-flush">
          {modeNote}
          {status === 'updating' && <span className="pricing-preview__updating"> Updating…</span>}
        </p>

        {status === 'invalid' && (
          <div className="notice notice--warning" role="status">
            The preview waits for settings that can be saved: {message}
          </div>
        )}
        {status === 'error' && (
          <div className="notice notice--error" role="status">
            The preview could not be worked out. The table below still shows the saved settings.
          </div>
        )}

        {status === 'loading' && nights === undefined ? (
          <div className="pricing-preview__placeholder faint">Working out the preview…</div>
        ) : shown.length === 0 ? (
          <div className="pricing-preview__placeholder faint">No listing to preview for this property.</div>
        ) : (
          <Chart nights={shown} floor={floor} stale={status === 'invalid' || status === 'error'} manual={manual} />
        )}

        {notes.map((note) => (
          <div key={note} className="notice notice--info">
            {note}
          </div>
        ))}

        {shown.length > 0 && <NightByNight nights={shown} manual={manual} />}
      </div>
    </section>
  )
}

function Chart({
  nights,
  floor,
  stale,
  manual,
}: {
  nights: PricingNight[]
  floor: Money | null
  stale: boolean
  manual: ManualPriceControls | undefined
}) {
  const id = useId()
  const currency = nights[0]?.base.currency ?? floor?.currency ?? 'EUR'
  const values = nights.flatMap((night) => [night.base.amount, night.final.amount])
  const low = Math.min(...values)
  const high = Math.max(...values)
  // A floor far below every price would squash the chart into a line; it is
  // named in the legend instead.
  const drawFloor = floor !== null && floor.amount >= low - (high - low) * 0.6 - high * 0.05
  const bottom = drawFloor && floor !== null ? Math.min(low, floor.amount) : low
  // The scale always spans at least 30% of the top price, so a 5% drop looks
  // like 5% and not like a cliff.
  const spread = Math.max(high - bottom, high * 0.3, 1)
  const middle = (high + bottom) / 2
  const pad = spread * 0.12
  const yMin = Math.max(0, middle - spread / 2 - pad)
  const yMax = middle + spread / 2 + pad
  const y = (amount: number) => ((yMax - amount) / (yMax - yMin)) * 100
  const showLow = y(low) - y(high) >= 12
  const width = nights.length * 10
  const price = (amount: number) => formatPrice(moneyOf(amount, currency))

  const base = nights.map((night, index) => `${index === 0 ? 'M' : 'L'}${index * 10},${y(night.base.amount)} H${index * 10 + 10}`).join(' ')
  const labelEvery = nights.length > 14 ? 7 : 2

  return (
    <figure className={`pricing-chart${stale ? ' is-stale' : ''}`}>
      <div className="pricing-chart__plot">
        <span className="pricing-chart__axis" style={{ top: `${y(high)}%` }} aria-hidden="true">
          {price(high)}
        </span>
        {showLow && (
          <span className="pricing-chart__axis" style={{ top: `${y(low)}%` }} aria-hidden="true">
            {price(low)}
          </span>
        )}
        {drawFloor && floor !== null && (
          <span className="pricing-chart__floor-label" style={{ top: `${y(floor.amount)}%` }} aria-hidden="true">
            Floor {formatPrice(floor)}
          </span>
        )}
        <svg
          viewBox={`0 0 ${width} 100`}
          preserveAspectRatio="none"
          role="img"
          aria-labelledby={`${id}-summary`}
          data-testid="pricing-preview-chart"
        >
          {nights.map((night, index) =>
            night.available ? null : <rect key={`b${night.date}`} className="pc-booked" x={index * 10} y={0} width={10} height={100} />,
          )}
          {drawFloor && floor !== null && (
            <line className="pc-floor" x1={0} x2={width} y1={y(floor.amount)} y2={y(floor.amount)} vectorEffect="non-scaling-stroke" />
          )}
          {nights.map((night, index) => {
            const from = y(night.base.amount)
            const to = y(night.final.amount)
            const kind = kindOf(night)

            // A removed manual price has no number until the server answers.
            if (night.pending === 'clear') return null

            return (
              <g key={night.date} className={`pc-night pc-night--${kind}`} data-kind={kind}>
                {from !== to && <rect className="pc-change" x={index * 10 + 2} width={6} y={Math.min(from, to)} height={Math.abs(to - from)} />}
                <rect className="pc-final" x={index * 10 + 1.5} width={7} y={to - 1.4} height={2.8} />
              </g>
            )
          })}
          <path className="pc-base" d={base} vectorEffect="non-scaling-stroke" />
          {nights.map((night, index) => {
            const target = manual?.targetFor(night) ?? null

            return (
              <rect
                key={`t${night.date}`}
                className={`pc-hit${target !== null ? ' pc-hit--editable' : ''}`}
                x={index * 10}
                y={0}
                width={10}
                height={100}
                // The keyboard's way in is the diamond under the chart.
                onClick={target === null || manual === undefined ? undefined : (event) => manual.open(target, event.currentTarget)}
              >
                <title>{`${describeNight(night)}${target !== null ? ' · click to change or remove the manual price' : ''}`}</title>
              </rect>
            )
          })}
        </svg>
      </div>

      <div className="pricing-chart__row" style={{ gridTemplateColumns: `repeat(${nights.length}, minmax(0, 1fr))` }}>
        {nights.map((night) => {
          const target = manual?.targetFor(night) ?? null

          return (
            <span key={night.date} className="pricing-chart__marks">
              {!night.available && <span className="pc-mark pc-mark--booked" aria-hidden="true" />}
              {target !== null && manual !== undefined ? (
                <ManualPriceButton
                  target={target}
                  open={manual.openKey === nightKey(target.listingId, target.date)}
                  className="pc-mark-button"
                  onOpen={manual.open}
                >
                  <span className="pc-mark pc-mark--override" aria-hidden="true" />
                </ManualPriceButton>
              ) : (
                night.override !== null && <span className="pc-mark pc-mark--override" aria-hidden="true" />
              )}
              {night.floor_applied && <span className="pc-mark pc-mark--floor" aria-hidden="true" />}
            </span>
          )
        })}
      </div>
      <div className="pricing-chart__row pricing-chart__dates" style={{ gridTemplateColumns: `repeat(${nights.length}, minmax(0, 1fr))` }} aria-hidden="true">
        {nights.map((night, index) => (
          <span key={night.date} className={index % (labelEvery * 2) === 0 ? undefined : 'is-minor'}>
            {index % labelEvery === 0 ? `${weekday(night.date)} ${Number(night.date.slice(8, 10))}` : ''}
          </span>
        ))}
      </div>

      <ul className="pricing-chart__legend" aria-hidden="true">
        <li><span className="pc-key pc-key--base" /> Base rate</li>
        <li><span className="pc-key pc-key--up" /> Higher</li>
        <li><span className="pc-key pc-key--down" /> Lower</li>
        <li><span className="pc-mark pc-mark--booked" /> Booked or closed</li>
        <li><span className="pc-mark pc-mark--override" /> Manual price</li>
        <li><span className="pc-mark pc-mark--floor" /> Held at the floor</li>
        {floor !== null && <li><span className="pc-key pc-key--floor" /> Floor {formatPrice(floor)}{drawFloor ? '' : ', below the chart'}</li>}
      </ul>

      <figcaption id={`${id}-summary`} className="pricing-chart__summary" aria-live="polite" data-testid="pricing-preview-summary">
        {summarise(nights)}
      </figcaption>
    </figure>
  )
}

type NightKind = 'booked' | 'override' | 'floor' | 'up' | 'down' | 'same'

function kindOf(night: PricingNight): NightKind {
  if (!night.available) return 'booked'
  if (night.override !== null) return 'override'
  if (night.floor_applied) return 'floor'
  if (night.final.amount > night.base.amount) return 'up'
  if (night.final.amount < night.base.amount) return 'down'
  return 'same'
}

function describeNight(night: PricingNight): string {
  const parts = [`${nightLabel(night.date)}: base ${formatPrice(night.base)}, would be ${formatPrice(night.final)}`]
  if (night.adjustment_basis_points !== 0) parts.push(`(${percent(night.adjustment_basis_points)})`)
  if (night.strategies.length > 0) parts.push(`· ${night.strategies.map((strategy) => `${strategy.label} ${percent(strategy.basis_points)}`).join(', ')}`)
  if (!night.available) parts.push('· booked or closed')
  if (night.override !== null) parts.push('· manual price')
  if (night.floor_applied) parts.push('· held at the floor')
  return parts.join(' ')
}

/** One sentence for the chart, and for anyone not looking at it. */
function summarise(nights: PricingNight[]): string {
  // Nights the strategies may move: unbooked, with no manual price.
  const open = nights.filter((night) => night.available && night.override === null)
  const higher = open.filter((night) => night.final.amount > night.base.amount).length
  const lower = open.filter((night) => night.final.amount < night.base.amount).length
  const booked = nights.filter((night) => !night.available).length
  const manual = nights.filter((night) => night.available && night.override !== null).length
  const atFloor = nights.filter((night) => night.floor_applied).length

  const currency = nights[0]?.base.currency ?? 'EUR'
  const average = (pick: (night: PricingNight) => number) => open.reduce((sum, night) => sum + pick(night), 0) / Math.max(1, open.length)
  const baseAverage = average((night) => night.base.amount)
  const finalAverage = average((night) => night.final.amount)
  const shift = baseAverage === 0 ? 0 : Math.round(((finalAverage - baseAverage) / baseAverage) * 1000) / 10

  const parts = [
    `Next ${nights.length} nights: ${higher} higher, ${lower} lower, ${open.length - higher - lower} unchanged`,
    booked > 0 ? `${booked} booked or closed` : null,
    manual > 0 ? `${manual} with a manual price` : null,
  ].filter(Boolean)

  let sentence = `${parts.join(', ')}.`
  if (atFloor > 0) sentence += ` ${atFloor} held at the floor.`
  if (open.length > 0) {
    sentence += ` Unbooked nights average ${formatPrice(moneyOf(Math.round(finalAverage), currency))} against a base of ${formatPrice(moneyOf(Math.round(baseAverage), currency))}`
    sentence += shift === 0 ? '.' : ` (${shift > 0 ? '+' : ''}${shift}%).`
  }

  return sentence
}

function NightByNight({ nights, manual }: { nights: PricingNight[]; manual: ManualPriceControls | undefined }) {
  return (
    <details className="pricing-preview__details">
      <summary>Night by night</summary>
      <div className="table-wrap">
        <table className="data" aria-label="Preview, night by night">
          <thead>
            <tr>
              <th>Night</th>
              <th className="numeric">Base</th>
              <th className="numeric">With strategies</th>
              <th>Why</th>
            </tr>
          </thead>
          <tbody>
            {nights.map((night) => {
              const target = manual?.targetFor(night) ?? null
              const failure = manual?.failureFor(night.listing_id, night.date) ?? null

              return (
                <tr key={night.date}>
                  <td>{nightLabel(night.date)}</td>
                  <td className="numeric">{formatMoney(night.base)}</td>
                  <td className="numeric">
                    {night.pending === 'clear' ? (
                      <span className="faint small">Back to the rules…</span>
                    ) : (
                      <>
                        <strong>{formatMoney(night.final)}</strong>
                        {night.adjustment_basis_points !== 0 && <span className="faint small"> {percent(night.adjustment_basis_points)}</span>}
                        {night.pending === 'set' && <div className="faint small">Saving…</div>}
                      </>
                    )}
                  </td>
                  <td className="small">
                    <span className="row wrap" style={{ gap: 4 }}>
                      {night.strategies.map((strategy) => `${strategy.label} ${percent(strategy.basis_points)}`).join(' · ')}
                      {target !== null && manual !== undefined ? (
                        <ManualPriceButton
                          target={target}
                          open={manual.openKey === nightKey(target.listingId, target.date)}
                          onOpen={manual.open}
                        />
                      ) : (
                        night.override !== null && <Chip label="Manual price" colour="amber" />
                      )}
                      {!night.available && <Chip label="Booked or closed" colour="slate" />}
                      {night.floor_applied && <Chip label="At floor" colour="rose" />}
                    </span>
                    {failure !== null && (
                      <p className="manual-price-failure" role="alert">
                        {failure.change.amount === null ? 'Not removed: ' : 'Not saved: '}
                        {failure.message}
                      </p>
                    )}
                  </td>
                </tr>
              )
            })}
          </tbody>
        </table>
      </div>
    </details>
  )
}
