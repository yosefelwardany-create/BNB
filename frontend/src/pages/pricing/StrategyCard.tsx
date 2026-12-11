import { useId, type ComponentType } from 'react'
import { CalendarDays, Check, Gauge, Plus, Puzzle, SunSnow, Telescope, Timer, Trash2 } from 'lucide-react'
import type { StrategyDescription, StrategyExample, StrategyKey, StrategySettings, StrategyStrip } from '@/api/pricing'
import { formatPrice, minorDigits, moneyOf, nightLabel, numberFrom, percent, WEEKDAYS } from './format'
import type { PreviewStatus } from './PreviewStrip'
import { StrategyNights } from './StrategyNights'

/**
 * One pricing strategy as a card: an icon, its name, one plain line on what
 * it does, an on/off switch, and a small worked example.
 *
 * The example comes from the live preview: the first coming night this
 * strategy would move on its own, from this property's real rates and
 * calendar ("Fri 11 Dec 2026: €120 → €138"), worked out whether or not the
 * strategy is on so a person can see what switching it on would do. When the
 * calendar has no such night (no gap between bookings yet) it is a generic
 * example on a round amount, and says so.
 *
 * Under the example, the next 14 nights with this strategy alone
 * ({@link StrategyNights}), on or off, redrawn from the live preview as the
 * card's values are typed.
 *
 * The settings show only while the strategy is on. Every field and range is
 * the server's (`StrategyCatalogue::rules()`), which checks them again.
 */

const ICONS: Record<StrategyKey, ComponentType<{ size?: number }>> = {
  seasonal: SunSnow,
  weekday_premiums: CalendarDays,
  early_booking: Telescope,
  occupancy_pacing: Gauge,
  gap_fill: Puzzle,
  last_minute_decay: Timer,
}

const ONE_LINERS: Record<StrategyKey, string> = {
  seasonal: 'Raise or lower prices on dates you name: a festival, a busy season, a quiet month.',
  weekday_premiums: 'Charge more on weekend nights, or less midweek.',
  early_booking: 'Charge a little more for nights booked far ahead.',
  occupancy_pacing: 'Nudge prices up when the coming weeks fill fast, down when they fill slowly.',
  gap_fill: 'Discount short gaps between bookings so they sell.',
  last_minute_decay: 'Lower the unbooked nights coming up soon, a step more each night.',
}

const FULL_WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']

type OnChange = <K extends StrategyKey>(key: K, value: StrategySettings[K]) => void

export function StrategyCard({
  description,
  settings,
  currency,
  example,
  strip,
  status,
  disabled,
  onChange,
}: {
  description: StrategyDescription
  settings: StrategySettings
  currency: string
  /** Undefined while the preview is still being worked out. */
  example: { night: StrategyExample | null; notes: string[] } | undefined
  /** This strategy's own 14 nights from the live preview; undefined until it arrives. */
  strip: StrategyStrip | undefined
  status: PreviewStatus
  disabled: boolean
  onChange: OnChange
}) {
  const id = useId()
  const key = description.key
  const enabled = settings[key].enabled
  const Icon = ICONS[key]

  return (
    <div className={`strategy-card${enabled ? ' is-on' : ''}`} data-strategy={key} role="group" aria-labelledby={`${id}-title`}>
      <label className="strategy-card__head">
        <span className="strategy-card__icon" aria-hidden="true">
          <Icon size={18} />
        </span>
        <span className="strategy-card__text">
          <span id={`${id}-title`} className="strategy-card__title">
            {description.label}
          </span>
          <span id={`${id}-line`} className="strategy-card__line">
            {ONE_LINERS[key]}
          </span>
        </span>
        <input
          type="checkbox"
          role="switch"
          className="switch"
          aria-labelledby={`${id}-title`}
          aria-describedby={`${id}-line ${id}-example`}
          checked={enabled}
          disabled={disabled}
          onChange={(event) => onChange(key, { ...settings[key], enabled: event.target.checked })}
        />
      </label>

      <div id={`${id}-example`} className="strategy-card__example" data-testid={`strategy-example-${key}`}>
        <Example strategy={key} settings={settings} currency={currency} example={example} />
      </div>

      <div data-testid={`strategy-nights-${key}`}>
        <StrategyNights strip={strip} enabled={enabled} status={status} />
      </div>

      {enabled && (
        <div className="strategy-card__settings">
          <p className="small muted pricing-flush">{description.description}</p>
          {strategyFields(settings, disabled, onChange, key)}
        </div>
      )}
    </div>
  )
}

function Example({
  strategy,
  settings,
  currency,
  example,
}: {
  strategy: StrategyKey
  settings: StrategySettings
  currency: string
  example: { night: StrategyExample | null; notes: string[] } | undefined
}) {
  if (example === undefined) {
    return <span className="faint">Working out an example…</span>
  }

  const night = example.night

  return (
    <>
      {night !== null ? (
        <>
          <span className="strategy-card__tag">From your calendar</span>{' '}
          <span className="strategy-card__night">
            {nightLabel(night.date)}: {formatPrice(night.base)} → <strong>{formatPrice(night.price)}</strong>
          </span>{' '}
          <span className="faint">
            ({percent(night.basis_points)}
            {night.detail !== '' && `, ${night.detail.charAt(0).toLowerCase()}${night.detail.slice(1)}`}
            {night.at_floor && ', held at the floor'})
          </span>
        </>
      ) : (
        <>
          <span className="strategy-card__tag strategy-card__tag--generic">Generic example</span>{' '}
          <span>{genericExample(strategy, settings, currency)}</span>
        </>
      )}
      {example.notes.map((note) => (
        <span key={note} className="strategy-card__note">
          {note}
        </span>
      ))}
    </>
  )
}

/**
 * What a strategy does to a round amount, for when the calendar has no night
 * to show it on. Worked out from the settings as typed.
 */
function genericExample(key: StrategyKey, settings: StrategySettings, currency: string): string {
  const hundred = 100 * 10 ** minorDigits(currency)
  const base = formatPrice(moneyOf(hundred, currency))
  const at = (change: number) => formatPrice(moneyOf(Math.max(0, Math.round(hundred * (1 + change / 100))), currency))
  const signed = (value: number) => percent(Math.round(value * 100))

  switch (key) {
    case 'seasonal': {
      const window = settings.seasonal.windows.find((candidate) => candidate.percent !== 0)
      const change = window?.percent ?? 15
      const name = window?.name.trim() || 'A festival week'
      return `${name} at ${signed(change)}: a ${base} night becomes ${at(change)}.`
    }
    case 'weekday_premiums': {
      const premiums = settings.weekday_premiums
      const day = premiums.weekend_days.includes(5) ? 5 : premiums.weekend_days[0]
      if (day !== undefined && premiums.weekend_percent !== 0) {
        return `A ${FULL_WEEKDAYS[day]} night at ${base} becomes ${at(premiums.weekend_percent)}.`
      }
      if (premiums.weekday_percent !== 0) return `A weekday night at ${base} becomes ${at(premiums.weekday_percent)}.`
      return 'Set a weekend or weekday percentage to see it work.'
    }
    case 'early_booking': {
      const early = settings.early_booking
      return `A night ${early.days_ahead} or more days ahead at ${base} becomes ${at(early.percent)}.`
    }
    case 'occupancy_pacing': {
      const pacing = settings.occupancy_pacing
      return `Booked well above your ${pacing.target_percent}% target: ${base} becomes ${at(pacing.raise_percent)}. Well below it: ${at(-pacing.lower_percent)}.`
    }
    case 'gap_fill': {
      const gap = settings.gap_fill
      return `A ${Math.min(2, gap.max_gap_nights)}-night gap between two bookings at ${base} becomes ${at(-gap.gap_percent)}; a single orphan night ${at(-gap.orphan_percent)}.`
    }
    case 'last_minute_decay': {
      const steps = settings.last_minute_decay.steps_percent.slice(0, 3)
      if (steps.length === 0) return 'Add a step to see it work.'
      return `The first unbooked night at ${base} becomes ${steps.map((step) => at(-step)).join(', then ')}${settings.last_minute_decay.steps_percent.length > 3 ? '…' : ''}`
    }
  }
}

function strategyFields(settings: StrategySettings, disabled: boolean, onChange: OnChange, key: StrategyKey) {
  switch (key) {
    case 'last_minute_decay': {
      const decay = settings.last_minute_decay
      const steps = decay.steps_percent

      return (
        <div className="stack" style={{ gap: 8 }}>
          <NumberField
            label="Look at the next (days)"
            value={decay.window_days}
            disabled={disabled}
            onChange={(value) => onChange('last_minute_decay', { ...decay, window_days: value })}
          />
          <span className="field__label">Drop per night of the first unbooked run (%)</span>
          <div className="row wrap">
            {steps.map((step, index) => (
              <span key={index} className="row" style={{ gap: 4 }}>
                <input
                  type="number"
                  min={0}
                  max={90}
                  step="0.5"
                  aria-label={`Night ${index + 1} drop`}
                  value={step}
                  disabled={disabled}
                  style={{ width: 70 }}
                  onChange={(event) =>
                    onChange('last_minute_decay', {
                      ...decay,
                      steps_percent: steps.map((current, at) => (at === index ? numberFrom(event.target.value) : current)),
                    })
                  }
                />
                {!disabled && steps.length > 1 && (
                  <button
                    type="button"
                    className="btn btn--ghost btn--sm"
                    aria-label={`Remove night ${index + 1}`}
                    onClick={() =>
                      onChange('last_minute_decay', { ...decay, steps_percent: steps.filter((_, at) => at !== index) })
                    }
                  >
                    <Trash2 size={14} aria-hidden />
                  </button>
                )}
              </span>
            ))}
            {!disabled && steps.length < 30 && (
              <button
                type="button"
                className="btn btn--ghost btn--sm"
                onClick={() =>
                  onChange('last_minute_decay', {
                    ...decay,
                    steps_percent: [...steps, Math.min(90, (steps[steps.length - 1] ?? 0) + 5)],
                  })
                }
              >
                <Plus size={14} aria-hidden /> Add a step
              </button>
            )}
          </div>
          <span className="field__hint">
            The first unbooked night gets the first step, the next the second, and so on; the last step repeats until a
            booked night ends the run. A night goes back to its price as soon as it is booked or the days move on.
          </span>
        </div>
      )
    }
    case 'gap_fill': {
      const gap = settings.gap_fill
      return (
        <div className="strategy-fields">
          <NumberField label="Longest gap (nights)" value={gap.max_gap_nights} disabled={disabled} onChange={(value) => onChange('gap_fill', { ...gap, max_gap_nights: value })} />
          <NumberField label="Gap discount (%)" value={gap.gap_percent} disabled={disabled} onChange={(value) => onChange('gap_fill', { ...gap, gap_percent: value })} />
          <NumberField label="Single orphan night discount (%)" value={gap.orphan_percent} disabled={disabled} onChange={(value) => onChange('gap_fill', { ...gap, orphan_percent: value })} />
        </div>
      )
    }
    case 'weekday_premiums': {
      const premiums = settings.weekday_premiums
      return (
        <div className="stack" style={{ gap: 10 }}>
          <fieldset className="day-chips">
            <legend className="field__label">Weekend nights</legend>
            <div className="day-chips__list">
              {WEEKDAYS.map((day, index) => {
                const checked = premiums.weekend_days.includes(index)

                return (
                  <label key={day} className={`day-chip${checked ? ' is-checked' : ''}`}>
                    <input
                      type="checkbox"
                      checked={checked}
                      disabled={disabled}
                      onChange={(event) =>
                        onChange('weekday_premiums', {
                          ...premiums,
                          weekend_days: event.target.checked
                            ? [...premiums.weekend_days, index].sort((a, b) => a - b)
                            : premiums.weekend_days.filter((value) => value !== index),
                        })
                      }
                    />
                    <span className="day-chip__tick" aria-hidden="true">
                      <Check size={12} />
                    </span>
                    {day}
                  </label>
                )
              })}
            </div>
          </fieldset>
          <div className="strategy-fields">
            <NumberField label="Weekend (%)" value={premiums.weekend_percent} disabled={disabled} onChange={(value) => onChange('weekday_premiums', { ...premiums, weekend_percent: value })} />
            <NumberField label="Weekdays (%)" value={premiums.weekday_percent} disabled={disabled} onChange={(value) => onChange('weekday_premiums', { ...premiums, weekday_percent: value })} />
          </div>
        </div>
      )
    }
    case 'early_booking': {
      const early = settings.early_booking
      return (
        <div className="strategy-fields">
          <NumberField label="Nights at least this far ahead (days)" value={early.days_ahead} disabled={disabled} onChange={(value) => onChange('early_booking', { ...early, days_ahead: value })} />
          <NumberField label="Surcharge (%)" value={early.percent} disabled={disabled} onChange={(value) => onChange('early_booking', { ...early, percent: value })} />
        </div>
      )
    }
    case 'occupancy_pacing': {
      const pacing = settings.occupancy_pacing
      return (
        <div className="strategy-fields">
          <NumberField label="Over the next (days)" value={pacing.window_days} disabled={disabled} onChange={(value) => onChange('occupancy_pacing', { ...pacing, window_days: value })} />
          <NumberField label="Target occupancy (%)" value={pacing.target_percent} disabled={disabled} onChange={(value) => onChange('occupancy_pacing', { ...pacing, target_percent: value })} />
          <NumberField label="Leeway (± points)" value={pacing.band_percent} disabled={disabled} onChange={(value) => onChange('occupancy_pacing', { ...pacing, band_percent: value })} />
          <NumberField label="Raise when ahead (%)" value={pacing.raise_percent} disabled={disabled} onChange={(value) => onChange('occupancy_pacing', { ...pacing, raise_percent: value })} />
          <NumberField label="Lower when behind (%)" value={pacing.lower_percent} disabled={disabled} onChange={(value) => onChange('occupancy_pacing', { ...pacing, lower_percent: value })} />
        </div>
      )
    }
    case 'seasonal': {
      const seasonal = settings.seasonal
      const windows = seasonal.windows
      const update = (index: number, patch: Partial<(typeof windows)[number]>) =>
        onChange('seasonal', { ...seasonal, windows: windows.map((window, at) => (at === index ? { ...window, ...patch } : window)) })

      return (
        <div className="stack" style={{ gap: 8 }}>
          {windows.length === 0 && <span className="small muted">No windows yet.</span>}
          {windows.map((window, index) => (
            <div key={index} className="season-row">
              <input aria-label={`Window ${index + 1} name`} placeholder="Name" value={window.name} disabled={disabled} className="season-row__name" onChange={(event) => update(index, { name: event.target.value })} />
              <input aria-label={`Window ${index + 1} from`} type="date" value={window.from} disabled={disabled} onChange={(event) => update(index, { from: event.target.value })} />
              <input aria-label={`Window ${index + 1} to`} type="date" value={window.to} disabled={disabled} onChange={(event) => update(index, { to: event.target.value })} />
              <span className="season-row__percent">
                <input aria-label={`Window ${index + 1} percent`} type="number" step="0.5" value={window.percent} disabled={disabled} onChange={(event) => update(index, { percent: numberFrom(event.target.value) })} />
                <span className="small muted">%</span>
              </span>
              {!disabled && (
                <button type="button" className="btn btn--ghost btn--sm" aria-label={`Remove window ${index + 1}`} onClick={() => onChange('seasonal', { ...seasonal, windows: windows.filter((_, at) => at !== index) })}>
                  <Trash2 size={14} aria-hidden />
                </button>
              )}
            </div>
          ))}
          {!disabled && windows.length < 20 && (
            <button
              type="button"
              className="btn btn--ghost btn--sm"
              style={{ alignSelf: 'flex-start' }}
              onClick={() => onChange('seasonal', { ...seasonal, windows: [...windows, { name: '', from: '', to: '', percent: 10 }] })}
            >
              <Plus size={14} aria-hidden /> Add a window
            </button>
          )}
          <span className="field__hint">A negative percentage lowers prices in the window (a quiet season).</span>
        </div>
      )
    }
  }
}

function NumberField({
  label,
  value,
  disabled,
  onChange,
}: {
  label: string
  value: number
  disabled: boolean
  onChange: (value: number) => void
}) {
  return (
    <label className="field" style={{ marginBottom: 0 }}>
      <span className="field__label">{label}</span>
      <input type="number" step="any" value={value} disabled={disabled} onChange={(event) => onChange(numberFrom(event.target.value))} />
    </label>
  )
}
