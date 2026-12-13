import { useEffect, useId, useRef } from 'react'
import type { CleanerOption, QuickFilter, ScheduleCounts, ScheduleFilters as Filters } from '@/api/turnoverSchedule'
import { QUICK_FILTERS } from '@/api/turnoverSchedule'
import { TURNOVER_STATES, TURNOVER_STATE_COLOURS, TURNOVER_STATE_LABELS, type TurnoverState } from '@/api/turnoverState'
import type { Option } from '@/lib/options'

type Choice = Pick<Filters, 'property_ids' | 'cleaner_ids' | 'states' | 'only'>

/**
 * Which turnovers to show: by property, by cleaner, by state, and the three
 * quick looks a host needs most (nobody on it, a guest arriving the same day,
 * anything wrong). The chips count what the range holds, whatever is picked,
 * so a host sees at once where the work is.
 */
export function ScheduleFilters({
  properties,
  cleaners,
  value,
  counts,
  onChange,
}: {
  properties: Option[]
  cleaners: CleanerOption[]
  value: Choice
  counts: ScheduleCounts | undefined
  onChange: (next: Choice) => void
}) {
  const id = useId()
  const menu = useRef<HTMLDetailsElement>(null)
  const chosenProperties = properties.filter((property) => value.property_ids.includes(property.value))
  const propertySummary =
    chosenProperties.length === 0
      ? 'All properties'
      : chosenProperties.length === 1
        ? (chosenProperties[0]?.label ?? '1 property')
        : `${chosenProperties.length} properties`

  // The property menu closes on a click elsewhere or Escape, like a select.
  useEffect(() => {
    function close(event: MouseEvent | KeyboardEvent) {
      const details = menu.current
      if (details === null || !details.open) return
      if (event instanceof KeyboardEvent ? event.key === 'Escape' : !details.contains(event.target as Node)) {
        details.open = false
        if (event instanceof KeyboardEvent) details.querySelector('summary')?.focus()
      }
    }

    document.addEventListener('mousedown', close)
    document.addEventListener('keydown', close)

    return () => {
      document.removeEventListener('mousedown', close)
      document.removeEventListener('keydown', close)
    }
  }, [])

  function toggleProperty(propertyId: string) {
    const has = value.property_ids.includes(propertyId)
    onChange({
      ...value,
      property_ids: has ? value.property_ids.filter((each) => each !== propertyId) : [...value.property_ids, propertyId],
    })
  }

  function toggleState(state: TurnoverState) {
    const has = value.states.includes(state)
    onChange({ ...value, states: has ? value.states.filter((each) => each !== state) : [...value.states, state] })
  }

  function toggleQuick(quick: QuickFilter) {
    onChange({ ...value, only: value.only === quick ? null : quick })
  }

  const anything = value.property_ids.length > 0 || value.cleaner_ids.length > 0 || value.states.length > 0 || value.only !== null
  const states = TURNOVER_STATES.filter((state) => state !== 'cancelled' || (counts?.states.cancelled ?? 0) > 0)

  return (
    <div className="th-filters" role="group" aria-label="Filter turnovers">
      <div className="th-filters__row">
        <details className="th-multi" ref={menu}>
          <summary className="btn btn--sm th-multi__summary">
            <span className="sr-only">Properties: </span>
            {propertySummary}
          </summary>
          <fieldset className="th-multi__menu">
            <legend className="sr-only">Properties</legend>
            {properties.length === 0 && <p className="small muted">No properties to choose from.</p>}
            {properties.map((property) => (
              <label key={property.value} className="th-multi__option">
                <input
                  type="checkbox"
                  checked={value.property_ids.includes(property.value)}
                  onChange={() => toggleProperty(property.value)}
                />
                <span>{property.label}</span>
              </label>
            ))}
            {value.property_ids.length > 0 && (
              <button type="button" className="btn btn--ghost btn--sm" onClick={() => onChange({ ...value, property_ids: [] })}>
                Show all properties
              </button>
            )}
          </fieldset>
        </details>

        <label className="sr-only" htmlFor={`${id}-cleaner`}>
          Cleaner
        </label>
        <select
          id={`${id}-cleaner`}
          className="th-filters__select"
          value={value.cleaner_ids[0] ?? ''}
          onChange={(event) => onChange({ ...value, cleaner_ids: event.target.value === '' ? [] : [event.target.value] })}
        >
          <option value="">Any cleaner</option>
          {cleaners.map((cleaner) => (
            <option key={cleaner.id} value={cleaner.id}>
              {cleaner.name}
            </option>
          ))}
        </select>

        <div className="th-quick" role="group" aria-label="Quick filters">
          {QUICK_FILTERS.map((quick) => (
            <button
              key={quick.value}
              type="button"
              className={`th-pill th-pill--quick${value.only === quick.value ? ' th-pill--on' : ''}`}
              aria-pressed={value.only === quick.value}
              onClick={() => toggleQuick(quick.value)}
            >
              {quick.label}
              <span className="th-pill__count">{counts?.quick[quick.value] ?? '–'}</span>
            </button>
          ))}
        </div>

        {anything && (
          <button
            type="button"
            className="btn btn--ghost btn--sm th-filters__clear"
            onClick={() => onChange({ property_ids: [], cleaner_ids: [], states: [], only: null })}
          >
            Clear filters
          </button>
        )}
      </div>

      <div className="th-states" role="group" aria-label="States">
        {states.map((state) => (
          <button
            key={state}
            type="button"
            className={`th-pill th-pill--state th-pill--${TURNOVER_STATE_COLOURS[state]}${value.states.includes(state) ? ' th-pill--on' : ''}`}
            aria-pressed={value.states.includes(state)}
            onClick={() => toggleState(state)}
          >
            <span className="th-pill__dot" aria-hidden />
            {TURNOVER_STATE_LABELS[state]}
            <span className="th-pill__count">{counts?.states[state] ?? '–'}</span>
          </button>
        ))}
      </div>
    </div>
  )
}
