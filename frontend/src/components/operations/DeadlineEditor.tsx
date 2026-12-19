import { useId, useState } from 'react'
import { zoneLabel } from '@/lib/datetime'
import { DEFAULT_TIME, deadlineFrom, deadlineInputs } from '@/components/operations/cardFacts'

/**
 * A day and a time, on the property's clock, which is said under them. Picking
 * a day with no time yet fills in midday, so the deadline is never a surprise.
 */
export function DeadlineFields({
  date,
  time,
  timeZone,
  onChange,
  disabled = false,
}: {
  date: string
  time: string
  timeZone: string | null
  onChange: (value: { date: string; time: string }) => void
  disabled?: boolean
}) {
  const dateId = useId()
  const timeId = useId()
  // "your time (UTC)" reads as a sentence of its own here.
  const zone = zoneLabel(timeZone)

  return (
    <div className="ops-deadline-fields">
      <div className="field">
        <label className="field__label" htmlFor={dateId}>
          Deadline date
        </label>
        <input
          id={dateId}
          type="date"
          value={date}
          disabled={disabled}
          onChange={(event) => {
            const next = event.target.value
            onChange({ date: next, time: next !== '' && time === '' ? DEFAULT_TIME : time })
          }}
        />
      </div>
      <div className="field">
        <label className="field__label" htmlFor={timeId}>
          Time
        </label>
        <input id={timeId} type="time" value={time} disabled={disabled} onChange={(event) => onChange({ date, time: event.target.value })} />
      </div>
      <p className="field__hint small faint ops-deadline-fields__zone">{zone.charAt(0).toUpperCase() + zone.slice(1)}</p>
    </div>
  )
}

/**
 * A card's deadline, changed with Save and taken off with Clear. Drawn
 * afresh (by its key) whenever the card's deadline changes on the server.
 */
export function DeadlineEditor({
  dueAt,
  timeZone,
  pending,
  disabled = false,
  onSave,
}: {
  dueAt: string | null
  timeZone: string | null
  pending: boolean
  disabled?: boolean
  onSave: (dueAt: string | null) => void
}) {
  const initial = deadlineInputs(dueAt, timeZone)
  const [value, setValue] = useState(initial)
  const next = deadlineFrom(value.date, value.time, timeZone)
  const changed = next !== null && (value.date !== initial.date || value.time !== initial.time)

  return (
    <div className="ops-deadline-edit">
      <DeadlineFields date={value.date} time={value.time} timeZone={timeZone} onChange={setValue} disabled={disabled || pending} />
      {!disabled && (
        <div className="ops-detail__buttons">
          <button type="button" className="btn btn--sm btn--primary" disabled={!changed || pending} onClick={() => onSave(next)}>
            Save deadline
          </button>
          {dueAt !== null && (
            <button type="button" className="btn btn--sm btn--ghost" disabled={pending} onClick={() => onSave(null)}>
              Clear deadline
            </button>
          )}
        </div>
      )}
    </div>
  )
}
