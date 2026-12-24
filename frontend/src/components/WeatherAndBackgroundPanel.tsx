import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { api, ApiError } from '@/api/client'
import type { SessionUser } from '@/api/types'
import { Segmented } from '@/components/Segmented'
import { useAuth } from '@/lib/auth'
import { useReducedMotion } from '@/lib/motionPreference'
import { isTemperatureUnit, TEMPERATURE_UNIT_OPTIONS, type TemperatureUnit } from '@/lib/weather'
import { NewBadge } from '@/components/NewBadge'

type Change = { temperature_unit: TemperatureUnit } | { background_animation: boolean }

/**
 * Settings > Display, the second card: how temperatures are written on the
 * dashboard's weather, and whether the background moves.
 *
 * Each control saves as it is changed, and sends only its own key, so the
 * date and clock choices above (and the pinned pages) are left as they are.
 */
export function WeatherAndBackgroundPanel() {
  const { session, refresh } = useAuth()
  const display = session?.user.display
  const storedUnit = display?.temperature_unit
  const [unit, setUnit] = useState<TemperatureUnit>(isTemperatureUnit(storedUnit) ? storedUnit : 'auto')
  const [animated, setAnimated] = useState(display?.background_animation !== false)
  const reducedMotion = useReducedMotion()

  const save = useMutation({
    mutationFn: (change: Change) => api.patch<{ data: SessionUser }>('auth/profile', { display: change }),
    onSuccess: () => refresh(),
    onError: (_error, change) => {
      // Put the control back where the account still has it.
      if ('temperature_unit' in change) setUnit(isTemperatureUnit(storedUnit) ? storedUnit : 'auto')
      else setAnimated(display?.background_animation !== false)
    },
  })

  const error = save.error instanceof ApiError ? save.error : null

  return (
    <section className="card mb-3">
      <header className="card__header">
        <h2>Weather and background</h2>
      </header>
      <div className="card__body stack">
        {error !== null && (
          <div className="notice notice--error" role="alert">
            {error.message}
          </div>
        )}

        <div className="field">
          <span className="field__label">Temperature</span>
          <Segmented
            label="Temperature"
            value={unit}
            options={TEMPERATURE_UNIT_OPTIONS.map((option) => ({ value: option.value, label: option.label }))}
            onChange={(next) => {
              if (next === unit) return
              setUnit(next)
              save.mutate({ temperature_unit: next })
            }}
          />
          <p className="field__hint">
            For the weather beside each place on the dashboard. Automatic follows the account&apos;s country:
            Fahrenheit in the United States, Celsius almost everywhere else.
          </p>
        </div>

        <label className="toggle-row">
          <span className="toggle-row__text">
            <span className="toggle-row__title">
              Background animation <NewBadge feature="ambient-background" />
            </span>
            <span className="small faint">
              A faint living background behind the workspace: a slow aurora and a grid of light, with drifting
              leaves by day and fireflies at night. It stays behind everything you read and costs next to
              nothing. Off keeps the backdrop still and drops the leaves and fireflies.
            </span>
          </span>
          <input
            type="checkbox"
            role="switch"
            className="switch"
            aria-label="Background animation"
            checked={animated}
            onChange={(event) => {
              setAnimated(event.target.checked)
              save.mutate({ background_animation: event.target.checked })
            }}
          />
        </label>
        {animated && reducedMotion && (
          <p className="field__hint" data-testid="reduced-motion-note">
            Your device asks for less motion, so the background is drawn but holds still.
          </p>
        )}
      </div>
    </section>
  )
}
