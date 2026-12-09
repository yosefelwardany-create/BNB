import { useEffect, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { api, ApiError } from '@/api/client'
import type { ScheduleChoice, ScheduleOptions, SchedulePreview } from '@/api/scheduling'
import { formatCountdown, formatMoment, fromZonedInput, toZonedInput, zoneLabel } from '@/lib/datetime'
import { useNow } from '@/lib/useNow'
import { DEFAULT_RULE, ruleTiming, type Direction, type Rule, type Unit } from '@/lib/schedule'

/**
 * When a message goes, chosen the way people think about it.
 *
 * Quick picks first ("Tomorrow morning", "Day before check-in"), then a rule
 * ("2 days before check-in at 10:00"), then an exact date and time. Every
 * choice is worked out by the server on the property's clock and shown back
 * as a real date, in the format the person chose, with the zone named, before
 * anything is saved.
 */
export function SchedulePicker({
  conversationId,
  timeZone,
  value,
  onChange,
  error,
}: {
  conversationId: string
  timeZone: string | null | undefined
  value: ScheduleChoice | null
  onChange: (choice: ScheduleChoice | null) => void
  /** A refusal from saving, shown where the time is chosen. */
  error?: string | null
}) {
  const now = useNow()
  const [mode, setMode] = useState<'quick' | 'rule' | 'exact'>(value?.kind === 'exact' ? 'exact' : 'quick')
  const [rule, setRule] = useState<Rule>(DEFAULT_RULE)

  const options = useQuery({
    queryKey: ['schedule-options', conversationId],
    queryFn: () => api.get<ScheduleOptions>(`conversations/${conversationId}/schedule-options`),
    retry: false,
  })

  const zone = options.data?.meta.timezone ?? timeZone ?? null
  const ruleChoice = value?.kind === 'timing' && value.key === undefined ? value.timing : null

  const preview = useQuery({
    queryKey: ['schedule-preview', conversationId, ruleChoice],
    queryFn: () =>
      api.post<{ data: SchedulePreview }>(`conversations/${conversationId}/schedule-preview`, { timing: ruleChoice }),
    enabled: ruleChoice !== null,
    retry: false,
  })

  // A rule is applied as it is written, so the date below follows the typing.
  useEffect(() => {
    if (mode === 'rule') onChange({ kind: 'timing', timing: ruleTiming(rule) })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [mode, rule])

  const picked = value?.kind === 'timing' && value.key !== undefined
    ? options.data?.data.find((option) => option.key === value.key)
    : undefined

  const resolved: string | null =
    value === null
      ? null
      : value.kind === 'exact'
        ? value.sendAt
        : value.key !== undefined
          ? (picked?.send_at ?? null)
          : (preview.data?.data.send_at ?? null)

  const problem =
    error ??
    (mode === 'rule' && preview.error !== null
      ? preview.error instanceof ApiError
        ? preview.error.message
        : 'That rule could not be worked out.'
      : null)

  return (
    <div className="schedule-picker" aria-label="When to send">
      <div className="schedule-picker__modes" role="tablist" aria-label="How to choose the time">
        {(
          [
            ['quick', 'Quick picks'],
            ['rule', 'Relative to the stay'],
            ['exact', 'Date and time'],
          ] as const
        ).map(([key, label]) => (
          <button
            key={key}
            type="button"
            role="tab"
            aria-selected={mode === key}
            className={mode === key ? 'btn btn--sm' : 'btn btn--sm btn--ghost'}
            onClick={() => {
              setMode(key)
              if (key === 'quick') onChange(null)
              if (key === 'exact') {
                const start = resolved !== null ? new Date(resolved) : new Date(Date.now() + 60 * 60 * 1000)
                onChange({ kind: 'exact', sendAt: start.toISOString() })
              }
            }}
          >
            {label}
          </button>
        ))}
      </div>

      {mode === 'quick' && (
        <div className="schedule-picker__picks" role="group" aria-label="Quick picks">
          {options.isLoading && <span className="small faint">Working out the times…</span>}
          {(options.data?.data ?? []).map((option) => {
            const selected = value?.kind === 'timing' && value.key === option.key

            return (
              <button
                key={option.key}
                type="button"
                className={selected ? 'schedule-pick schedule-pick--selected' : 'schedule-pick'}
                aria-pressed={selected}
                disabled={option.unavailable !== null}
                title={option.unavailable ?? option.description}
                onClick={() => onChange({ kind: 'timing', key: option.key, timing: option.timing })}
              >
                <span className="strong">{option.label}</span>
                <span className="small faint">
                  {option.send_at !== null
                    ? formatMoment(option.send_at, { timeZone: zone })
                    : option.unavailable}
                </span>
              </button>
            )
          })}
        </div>
      )}

      {mode === 'rule' && (
        <div className="row wrap schedule-picker__rule" role="group" aria-label="Relative to the stay">
          <input
            type="number"
            min={0}
            max={60}
            value={rule.amount}
            aria-label="How many"
            className="schedule-picker__amount"
            onChange={(event) => setRule({ ...rule, amount: Math.max(0, Math.min(60, Number(event.target.value) || 0)) })}
          />
          <select
            value={rule.unit}
            aria-label="Days or hours"
            onChange={(event) => setRule({ ...rule, unit: event.target.value as Unit })}
          >
            <option value="days">{rule.amount === 1 ? 'day' : 'days'}</option>
            <option value="hours">{rule.amount === 1 ? 'hour' : 'hours'}</option>
          </select>
          <select
            value={rule.direction}
            aria-label="Before or after"
            onChange={(event) => setRule({ ...rule, direction: event.target.value as Direction })}
          >
            <option value="before">before</option>
            <option value="after">after</option>
          </select>
          <select
            value={rule.anchor}
            aria-label="Check-in or check-out"
            onChange={(event) => setRule({ ...rule, anchor: event.target.value as Rule['anchor'] })}
          >
            <option value="check_in">check-in</option>
            <option value="check_out">check-out</option>
          </select>
          {rule.unit === 'days' && (
            <label className="row small">
              at
              <input
                type="time"
                value={rule.time}
                aria-label="Time of day"
                onChange={(event) => setRule({ ...rule, time: event.target.value })}
              />
            </label>
          )}
        </div>
      )}

      {mode === 'exact' && (
        <div className="row wrap">
          <input
            type="datetime-local"
            aria-label="Send on"
            value={value?.kind === 'exact' ? toZonedInput(new Date(value.sendAt), zone) : ''}
            min={toZonedInput(now, zone)}
            onChange={(event) => {
              if (event.target.value === '') return
              onChange({ kind: 'exact', sendAt: fromZonedInput(event.target.value, zone).toISOString() })
            }}
          />
        </div>
      )}

      <div className="small schedule-picker__result" aria-live="polite">
        {problem !== null ? (
          <span className="danger" role="alert">
            {problem}
          </span>
        ) : resolved !== null ? (
          <span data-testid="schedule-resolved">
            Sends <strong>{formatMoment(resolved, { timeZone: zone })}</strong>
            <span className="faint">
              {' '}
              · {zoneLabel(zone)} · {formatCountdown(resolved, now)}
            </span>
          </span>
        ) : (
          <span className="faint">Times are {zoneLabel(zone)}.</span>
        )}
      </div>
    </div>
  )
}
