import { ShieldCheck } from 'lucide-react'
import type { PricingNight } from '@/api/pricing'
import type { Money } from '@/api/types'
import { formatPrice, moneyOf, toMinorUnits } from './format'

/**
 * The minimum nightly price: the two amounts a person types, and a scale
 * that shows the floor they make, which of the two sets it, and where this
 * property's base rate sits against it.
 *
 * The floor is worked out here exactly as the server does
 * (`PropertyPricing::floor()`): the higher of the two, ignoring an empty or
 * zero one. It follows what is typed, before saving, and says so.
 */
export function FloorCard({
  currency,
  minimum,
  fixedCosts,
  saved,
  nights,
  disabled,
  onMinimum,
  onFixedCosts,
}: {
  currency: string
  minimum: string
  fixedCosts: string
  /** The floor in use now (saved). */
  saved: Money | null
  /** The coming nights, for their base rate. */
  nights: PricingNight[]
  disabled: boolean
  onMinimum: (value: string) => void
  onFixedCosts: (value: string) => void
}) {
  return (
    <section className="card floor-card">
      <header className="card__header">
        <h2 className="pricing-heading">
          <ShieldCheck size={18} aria-hidden /> Minimum nightly price
        </h2>
      </header>
      <div className="card__body">
        <p className="small muted mt-0">
          A hard floor: no rule, strategy or combination of them prices a night below it, on any channel, in quotes or
          from the agent. A manual price below it is refused. Leave both empty for no floor.
        </p>
        <div className="floor-card__inputs">
          <div className="field">
            <label className="field__label" htmlFor="pricing-minimum">
              Minimum nightly price ({currency})
            </label>
            <input
              id="pricing-minimum"
              type="number"
              min={0}
              step="0.01"
              inputMode="decimal"
              value={minimum}
              disabled={disabled}
              onChange={(event) => onMinimum(event.target.value)}
            />
          </div>
          <div className="field">
            <label className="field__label" htmlFor="pricing-fixed-costs">
              Fixed costs per night ({currency})
            </label>
            <input
              id="pricing-fixed-costs"
              type="number"
              min={0}
              step="0.01"
              inputMode="decimal"
              value={fixedCosts}
              disabled={disabled}
              onChange={(event) => onFixedCosts(event.target.value)}
            />
            <span className="field__hint">
              Cleaning spread over an average stay plus the platform fee. A night below its own costs loses money, so
              the floor is the higher of the two.
            </span>
          </div>
        </div>
        <FloorScale
          currency={currency}
          minimum={toMinorUnits(minimum, currency)}
          fixedCosts={toMinorUnits(fixedCosts, currency)}
          saved={saved}
          nights={nights}
        />
      </div>
    </section>
  )
}

function FloorScale({
  currency,
  minimum,
  fixedCosts,
  saved,
  nights,
}: {
  currency: string
  minimum: number | null
  fixedCosts: number | null
  saved: Money | null
  nights: PricingNight[]
}) {
  const min = minimum !== null && minimum > 0 ? minimum : null
  const fixed = fixedCosts !== null && fixedCosts > 0 ? fixedCosts : null
  const floor = min === null && fixed === null ? null : Math.max(min ?? 0, fixed ?? 0)
  const setBy = floor === null ? null : min === fixed ? 'both' : floor === min ? 'minimum' : 'fixed'
  // The one of the two that is not the floor, when both are set.
  const other = setBy === 'minimum' ? fixed : setBy === 'fixed' ? min : null

  const bases = nights.map((night) => night.base.amount)
  const baseLow = bases.length > 0 ? Math.min(...bases) : null
  const baseHigh = bases.length > 0 ? Math.max(...bases) : null
  // Nights still for sale whose base the floor would lift: a booked night is
  // sold, and a manual price is never raised.
  const below = floor === null ? 0 : nights.filter((night) => night.available && night.override === null && night.base.amount < floor).length

  const top = Math.max(baseHigh ?? 0, floor ?? 0, min ?? 0, fixed ?? 0) * 1.15 || 1
  const at = (amount: number) => `${Math.min(100, (amount / top) * 100)}%`
  const price = (amount: number) => formatPrice(moneyOf(amount, currency))

  const changed = floor !== (saved?.amount ?? null)
  const source =
    setBy === 'both'
      ? 'your minimum and your fixed costs, which are the same'
      : setBy === 'minimum'
        ? 'your minimum nightly price'
        : 'your fixed costs per night'
  const baseText =
    baseLow === null || baseHigh === null ? null : baseLow === baseHigh ? price(baseLow) : `${price(baseLow)} to ${price(baseHigh)}`

  const description = [
    floor === null ? 'No floor.' : `Floor at ${price(floor)}, set by ${source}.`,
    other !== null && `${setBy === 'minimum' ? 'Fixed costs' : 'Minimum'} at ${price(other)}.`,
    baseText !== null && `Base rate over the next ${nights.length} nights: ${baseText}.`,
  ]
    .filter(Boolean)
    .join(' ')

  return (
    <div className="floor-scale" data-testid="floor-scale">
      <p className="floor-scale__headline">
        {floor === null ? (
          <>
            {changed ? 'After saving: ' : ''}
            <strong>No floor</strong>
          </>
        ) : (
          <>
            {changed ? 'Floor after saving: ' : 'Floor in use: '}
            <strong>{price(floor)}</strong>
            <span className="muted"> · set by {source}</span>
          </>
        )}
        {changed && <span className="faint"> (in use now: {saved === null ? 'none' : formatPrice(saved)})</span>}
      </p>

      <div className="floor-scale__track" role="img" aria-label={description}>
        {floor !== null && <span className="floor-scale__below" style={{ width: at(floor) }} />}
        {baseLow !== null && baseHigh !== null && (
          <span
            className="floor-scale__base"
            style={{ left: at(baseLow), width: `max(4px, calc(${at(baseHigh)} - ${at(baseLow)}))` }}
          />
        )}
        {other !== null && <span className="floor-scale__mark floor-scale__mark--other" style={{ left: at(other) }} />}
        {floor !== null && <span className="floor-scale__mark floor-scale__mark--floor" style={{ left: at(floor) }} />}
      </div>
      <div className="floor-scale__axis" aria-hidden="true">
        <span>{price(0)}</span>
        <span>{price(Math.round(top))}</span>
      </div>

      <ul className="floor-scale__legend">
        {floor !== null && (
          <li>
            <span className="floor-scale__key floor-scale__key--floor" aria-hidden="true" />
            Floor {price(floor)}
          </li>
        )}
        {other !== null && (
          <li>
            <span className="floor-scale__key floor-scale__key--other" aria-hidden="true" />
            {setBy === 'minimum' ? 'Fixed costs' : 'Minimum'} {price(other)}, lower, so not the floor
          </li>
        )}
        {baseText !== null && (
          <li>
            <span className="floor-scale__key floor-scale__key--base" aria-hidden="true" />
            Base rate, next {nights.length} nights: {baseText}
          </li>
        )}
      </ul>

      <p className="small pricing-flush">
        {floor === null
          ? 'Without a floor nothing stops a deep discount. Set a minimum, your fixed costs, or both.'
          : below > 0
            ? `${below} of the next ${nights.length} nights ${below === 1 ? 'has a base rate below the floor and is' : 'have a base rate below the floor and are'} charged the floor instead.`
            : baseLow !== null
              ? `The lowest base rate is ${price(baseLow - floor)} above the floor, so the floor only steps in when a discount goes deep.`
              : null}
      </p>
    </div>
  )
}
