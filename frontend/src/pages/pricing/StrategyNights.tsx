import { useId } from 'react'
import type { StrategyStrip, StrategyStripNight } from '@/api/pricing'
import type { Money } from '@/api/types'
import { formatPrice, nightLabel, percent, weekday } from './format'
import type { PreviewStatus } from './PreviewStrip'

/**
 * A strategy card's own small calendar: the next 14 nights with that
 * strategy alone, so a person sees what the numbers they are typing would do
 * before saving, card by card. The live preview beside the cards shows them
 * all together.
 *
 * Every number is the server's, from the live preview's one request (see
 * `DraftPricingPreview::strips()`): the night's price with this strategy and
 * the floor, and the change against its price without the strategy. Nothing
 * is worked out here. A strategy switched off still gets its strip, saying
 * that it is what the strategy would do.
 *
 * One cell a night: the day, the price in whole units (the currency is in
 * the caption) and the change, with the preview's marks for booked, manual
 * and floor-held nights. Seven to a row on a phone, fourteen when the card
 * is wide enough. The text alternative is a sentence for the strip and one
 * per night, read in order.
 */
export function StrategyNights({
  strip,
  enabled,
  status,
}: {
  /** Undefined until the first preview arrives. */
  strip: StrategyStrip | undefined
  /** The card's switch as it is now, which can be ahead of the strip. */
  enabled: boolean
  status: PreviewStatus
}) {
  const id = useId()

  if (strip === undefined) {
    return (
      <div className="strategy-nights strategy-nights--placeholder faint">
        {status === 'error' || status === 'invalid' ? 'The next 14 nights could not be worked out.' : 'Working out the next 14 nights…'}
      </div>
    )
  }

  if (strip.nights.length === 0) return null

  const currency = strip.nights[0]?.price.currency ?? ''
  const stale = status === 'invalid' || status === 'error'

  return (
    <figure
      className={`strategy-nights${stale ? ' is-stale' : ''}${status === 'updating' ? ' is-updating' : ''}`}
      aria-labelledby={`${id}-caption`}
      aria-describedby={`${id}-summary`}
    >
      <figcaption id={`${id}-caption`} className="strategy-nights__caption">
        <span>Next {strip.nights.length} nights, this strategy alone · {currency}</span>
        {!enabled && <span className="strategy-nights__would">Switched off: what it would do</span>}
      </figcaption>
      <ol className="strategy-nights__grid">
        {strip.nights.map((night) => {
          const kind = kindOf(night)
          const text = describe(night)

          return (
            <li key={night.date} className={`strategy-night strategy-night--${kind}`} data-kind={kind} title={text}>
              <span className="sr-only">{text}</span>
              <span className="strategy-night__day" aria-hidden="true">
                {weekday(night.date)}
                <b>{Number(night.date.slice(8, 10))}</b>
              </span>
              <span className="strategy-night__price" aria-hidden="true">
                {kind === 'booked' ? <span className="pc-mark pc-mark--booked" /> : amount(night.price)}
              </span>
              <span className="strategy-night__change" aria-hidden="true">
                {kind === 'manual' && <span className="pc-mark pc-mark--override" />}
                {kind === 'floor' && <span className="pc-mark pc-mark--floor" />}
                {kind === 'up' || kind === 'down' || (kind === 'floor' && night.change_basis_points !== 0)
                  ? percent(night.change_basis_points)
                  : kind === 'same'
                    ? '–'
                    : null}
              </span>
            </li>
          )
        })}
      </ol>
      <p id={`${id}-summary`} className="strategy-nights__summary" data-testid="strategy-nights-summary">
        {summarise(strip.nights, enabled)}
      </p>
    </figure>
  )
}

type NightKind = 'booked' | 'manual' | 'held' | 'floor' | 'up' | 'down' | 'same'

function kindOf(night: StrategyStripNight): NightKind {
  if (!night.available) return 'booked'
  if (night.manual) return 'manual'
  if (night.held) return 'held'
  if (night.floor_applied) return 'floor'
  if (night.change.amount > 0) return 'up'
  if (night.change.amount < 0) return 'down'
  return 'same'
}

/** A price in whole units where it has no cents, without the currency the caption names. */
function amount(money: Money): string {
  const value = Number(money.formatted)

  return Number.isFinite(value) && Number.isInteger(value) ? String(value) : money.formatted
}

/** What one night says to a screen reader and in its tooltip. */
function describe(night: StrategyStripNight): string {
  const day = nightLabel(night.date)

  switch (kindOf(night)) {
    case 'booked':
      return `${day}: booked or closed, left alone`
    case 'manual':
      return `${day}: manual price ${formatPrice(night.price)}, left alone`
    case 'held':
      return `${day}: ${formatPrice(night.price)}, reverted by a person and left alone`
    case 'floor':
      return `${day}: ${formatPrice(night.price)}, held at the floor (${change(night)})`
    case 'same':
      return `${day}: ${formatPrice(night.price)}, unchanged`
    default:
      return `${day}: ${formatPrice(night.price)}, ${change(night)}${night.detail ? ` · ${night.detail}` : ''}`
  }
}

function change(night: StrategyStripNight): string {
  const share = percent(Math.abs(night.change_basis_points)).replace('+', '')
  const direction = night.change.amount > 0 ? 'higher' : night.change.amount < 0 ? 'lower' : 'unchanged'

  return direction === 'unchanged' ? direction : `${share} ${direction}`
}

/** One sentence for the whole strip. */
function summarise(nights: StrategyStripNight[], enabled: boolean): string {
  const count = (kind: NightKind) => nights.filter((night) => kindOf(night) === kind).length
  const lower = count('down') + nights.filter((night) => kindOf(night) === 'floor' && night.change.amount < 0).length
  const higher = count('up') + nights.filter((night) => kindOf(night) === 'floor' && night.change.amount > 0).length
  const left = count('booked') + count('manual') + count('held')
  const unchanged = nights.length - lower - higher - left

  const parts = [
    `${higher} higher`,
    `${lower} lower`,
    `${unchanged} unchanged`,
    count('booked') > 0 ? `${count('booked')} booked or closed` : null,
    count('manual') > 0 ? `${count('manual')} with a manual price` : null,
    count('held') > 0 ? `${count('held')} reverted` : null,
  ].filter(Boolean)

  const atFloor = count('floor')
  const sentence = `${parts.join(', ')}${atFloor > 0 ? `; ${atFloor} held at the floor` : ''}.`

  return enabled ? `With only this strategy: ${sentence}` : `Off. Switched on alone it would make ${sentence}`
}
