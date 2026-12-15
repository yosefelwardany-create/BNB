import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { api, ApiError } from '@/api/client'
import type { SessionUser } from '@/api/types'
import { AppearancePanel } from '@/components/AppearancePanel'
import { WeatherAndBackgroundPanel } from '@/components/WeatherAndBackgroundPanel'
import { InboxDisplayPanel } from '@/components/InboxDisplayPanel'
import { useAuth } from '@/lib/auth'
import {
  CLOCK_OPTIONS,
  DATE_STYLE_OPTIONS,
  DEFAULT_DISPLAY,
  formatMoment,
  zoneLabel,
  type Clock,
  type DateStyle,
} from '@/lib/datetime'

/** The moment every preview is written with, so the examples line up. */
const SAMPLE = new Date('2026-11-19T16:20:00Z')

/**
 * How dates and times are written for you, everywhere: the inbox, chat
 * bubbles, the scheduler, the calendar, reservations and reviews.
 *
 * The choice is kept on your account, so it follows you to another device.
 * Below it, the theme and the dark theme's brightness (kept in this
 * browser), then the dashboard weather's unit and the background animation.
 * Times that belong to a property are still read on that property's clock,
 * and each screen says which zone it shows.
 */
export function DisplayPanel() {
  const { session, refresh } = useAuth()
  const stored = session?.user.display ?? DEFAULT_DISPLAY
  const [dateStyle, setDateStyle] = useState<DateStyle>(stored.date_style)
  const [clock, setClock] = useState<Clock>(stored.clock)
  const [saved, setSaved] = useState(false)

  const save = useMutation({
    mutationFn: () =>
      api.patch<{ data: SessionUser }>('auth/profile', { display: { date_style: dateStyle, clock } }),
    onSuccess: async () => {
      setSaved(true)
      await refresh()
    },
  })

  const error = save.error instanceof ApiError ? save.error : null
  const preview = formatMoment(SAMPLE, { timeZone: 'UTC', preferences: { date_style: dateStyle, clock } })

  return (
    <>
      <section className="card mb-3">
        <header className="card__header">
          <h2>Dates and times</h2>
        </header>
        <form
          className="card__body"
          onSubmit={(event) => {
            event.preventDefault()
            setSaved(false)
            save.mutate()
          }}
        >
          {error !== null && (
            <div className="notice notice--error" role="alert">
              {error.message}
            </div>
          )}
          {saved && !save.isPending && <div className="notice notice--info">Saved. Every screen now uses it.</div>}

          <fieldset className="field choice-cards">
            <legend className="field__label">Date</legend>
            {DATE_STYLE_OPTIONS.map((option) => (
              <label key={option.value} className="small">
                <input
                  type="radio"
                  name="date-style"
                  value={option.value}
                  checked={dateStyle === option.value}
                  onChange={() => setDateStyle(option.value)}
                />
                <span>
                  <strong>{option.label}</strong>
                  <span className="muted block">{option.example}</span>
                </span>
              </label>
            ))}
          </fieldset>

          <fieldset className="field choice-cards">
            <legend className="field__label">Clock</legend>
            {CLOCK_OPTIONS.map((option) => (
              <label key={option.value} className="small">
                <input
                  type="radio"
                  name="clock"
                  value={option.value}
                  checked={clock === option.value}
                  onChange={() => setClock(option.value)}
                />
                <span>
                  <strong>{option.label}</strong>
                  <span className="muted block">{option.example}</span>
                </span>
              </label>
            ))}
          </fieldset>

          <p className="field__hint" aria-live="polite">
            Looks like: <strong data-testid="display-preview">{preview}</strong>
          </p>
          <p className="field__hint">
            Guest messages, check-ins and scheduled sends are shown on the property&apos;s own clock, and
            each screen names the zone (for example, {zoneLabel('America/Toronto', SAMPLE)}).
          </p>

          <button type="submit" className="btn" disabled={save.isPending}>
            {save.isPending ? 'Saving…' : 'Save'}
          </button>
        </form>
      </section>

      <AppearancePanel />

      <WeatherAndBackgroundPanel />

      <InboxDisplayPanel />
    </>
  )
}
