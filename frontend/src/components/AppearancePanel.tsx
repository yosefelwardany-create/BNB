import { useId } from 'react'
import { NewBadge } from '@/components/NewBadge'
import {
  DARK_LIFT_DEFAULT,
  DARK_LIFT_MAX,
  DARK_LIFT_MIN,
  setDarkLift,
  setThemePreference,
  useDarkLift,
  useTheme,
  type ThemePreference,
} from '@/lib/theme'
import { setMenuFolds, useMenuFolds } from '@/lib/menuFolds'
import { setMotionLevel, useMotionLevel, type MotionLevel } from '@/lib/motionLevel'

const THEME_OPTIONS: { value: ThemePreference; label: string; example: string }[] = [
  { value: 'light', label: 'Light', example: 'Always light' },
  { value: 'dark', label: 'Dark', example: 'Always dark' },
  { value: 'system', label: 'Match this device', example: 'Follows the system setting' },
]

const MOTION_OPTIONS: { value: MotionLevel; label: string; example: string }[] = [
  { value: 'full', label: 'Full', example: 'The living backdrop, the blinking mark, panels that materialise' },
  { value: 'calm', label: 'Calm', example: 'Only the movement that tells you something happened' },
]

/**
 * Settings > Display: light or dark, how light the dark theme is, whether the
 * menu folds away on Home, and how much the interface moves.
 *
 * All are kept in this browser, the way the theme switch in the top bar
 * always was, and take effect as they are changed: there is nothing to save,
 * and a phone and a laptop can each have their own. The brightness only
 * changes the dark theme's backgrounds and surfaces (and the soft text drawn
 * on them, so it stays readable); the light theme is left alone.
 */
export function AppearancePanel() {
  const id = useId()
  const { theme, preference } = useTheme()
  const lift = useDarkLift()
  const motion = useMotionLevel()
  const folds = useMenuFolds()

  return (
    <section className="card mb-3">
      <header className="card__header">
        <h2>
          Theme <NewBadge feature="dark-brightness" />
        </h2>
      </header>
      <div className="card__body stack">
        <fieldset className="field choice-cards">
          <legend className="field__label">Theme</legend>
          {THEME_OPTIONS.map((option) => (
            <label key={option.value} className="small">
              <input
                type="radio"
                name={`${id}-theme`}
                value={option.value}
                checked={preference === option.value}
                onChange={() => setThemePreference(option.value)}
              />
              <span>
                <strong>{option.label}</strong>
                <span className="muted block">{option.example}</span>
              </span>
            </label>
          ))}
        </fieldset>

        <div className="field">
          <label className="field__label" htmlFor={`${id}-lift`}>
            Dark theme brightness
          </label>
          <div className="row appearance-lift">
            <span className="small muted">Darker</span>
            <input
              id={`${id}-lift`}
              type="range"
              min={DARK_LIFT_MIN}
              max={DARK_LIFT_MAX}
              step={1}
              value={lift}
              aria-describedby={`${id}-lift-hint`}
              aria-valuetext={liftText(lift)}
              onChange={(event) => setDarkLift(Number(event.target.value))}
            />
            <span className="small muted">Lighter</span>
            <button
              type="button"
              className="btn btn--ghost btn--sm"
              disabled={lift === DARK_LIFT_DEFAULT}
              onClick={() => setDarkLift(DARK_LIFT_DEFAULT)}
            >
              Reset to default
            </button>
          </div>
          <p id={`${id}-lift-hint`} className="field__hint">
            {liftText(lift)}.{' '}
            {theme === 'dark'
              ? 'Changes the backgrounds and panels as you move it.'
              : 'Used whenever the dark theme is on; the light theme stays as it is.'}{' '}
            Kept in this browser.
          </p>
        </div>

        <label className="toggle-row">
          <span className="toggle-row__text">
            <span className="toggle-row__title">
              Fold the menu away on Home <NewBadge feature="menu-folds" />
            </span>
            <span className="small muted">
              On: Home shows only the icons, and the whole menu comes out while you point at them. Off: the menu stays open
              on Home. Other pages are not affected. Kept in this browser.
            </span>
          </span>
          <input
            type="checkbox"
            role="switch"
            className="switch"
            checked={folds}
            onChange={(event) => setMenuFolds(event.target.checked)}
          />
        </label>

        <fieldset className="field choice-cards" aria-describedby={`${id}-motion-hint`}>
          <legend className="field__label">
            Motion <NewBadge feature="motion-level" />
          </legend>
          {MOTION_OPTIONS.map((option) => (
            <label key={option.value} className="small">
              <input
                type="radio"
                name={`${id}-motion`}
                value={option.value}
                checked={motion === option.value}
                onChange={() => setMotionLevel(option.value)}
              />
              <span>
                <strong>{option.label}</strong>
                <span className="muted block">{option.example}</span>
              </span>
            </label>
          ))}
          <p id={`${id}-motion-hint`} className="field__hint">
            Kept in this browser. If this device is set to reduce motion, everything stays still whichever you pick.
          </p>
        </fieldset>
      </div>
    </section>
  )
}

function liftText(lift: number): string {
  if (lift === DARK_LIFT_DEFAULT) return 'Default brightness'
  if (lift === DARK_LIFT_MIN) return 'Darkest'

  return lift < DARK_LIFT_DEFAULT ? `Darker than the default (${lift} of ${DARK_LIFT_MAX})` : `Lighter than the default (${lift} of ${DARK_LIFT_MAX})`
}
