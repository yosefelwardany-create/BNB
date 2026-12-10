import { useId, type ComponentType } from 'react'
import { Check, CirclePause, Lightbulb, Zap } from 'lucide-react'
import type { PricingMode } from '@/api/pricing'
import { MODE_LABELS } from './format'

/**
 * The pricing mode as three large cards.
 *
 * Still a group of real radio inputs sharing one name, so the browser gives
 * it one tab stop, the arrow keys move the choice and a screen reader reads
 * "radio, 1 of 3". The input covers its card and is transparent; the card
 * shows the choice and the keyboard focus (`:has(:focus-visible)`).
 *
 * Choosing a card only reports the choice. What it does is the page's call:
 * Automatic opens the preview and its confirmation instead of being chosen.
 */

const MODES: { mode: PricingMode; icon: ComponentType<{ size?: number }>; line: string }[] = [
  { mode: 'off', icon: CirclePause, line: 'Prices stay as you set them. Nothing automatic runs.' },
  { mode: 'suggest', icon: Lightbulb, line: 'See what the strategies would charge. No price changes.' },
  { mode: 'automatic', icon: Zap, line: 'The strategies set prices and send them to your channels.' },
]

export function ModeCards({
  value,
  disabled,
  onChoose,
}: {
  value: PricingMode
  disabled: boolean
  onChoose: (mode: PricingMode) => void
}) {
  const id = useId()

  return (
    <fieldset className="mode-cards">
      <legend className="sr-only">Pricing mode</legend>
      {MODES.map(({ mode, icon: Icon, line }) => {
        const checked = value === mode

        return (
          <label key={mode} className={`mode-card${checked ? ' is-checked' : ''}`} data-mode={mode}>
            <input
              type="radio"
              name="pricing-mode"
              value={mode}
              checked={checked}
              disabled={disabled}
              aria-labelledby={`${id}-${mode}`}
              aria-describedby={`${id}-${mode}-line`}
              onChange={() => onChoose(mode)}
            />
            <span className="mode-card__icon" aria-hidden="true">
              <Icon size={20} />
            </span>
            <span className="mode-card__text">
              <span className="mode-card__title">
                <span id={`${id}-${mode}`}>{MODE_LABELS[mode]}</span>
                {mode === 'off' && <span className="mode-card__badge">Default</span>}
              </span>
              <span id={`${id}-${mode}-line`} className="mode-card__line">
                {line}
              </span>
            </span>
            <span className="mode-card__check" aria-hidden="true">
              <Check size={14} />
            </span>
          </label>
        )
      })}
    </fieldset>
  )
}
