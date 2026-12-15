import { useEffect, useId, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { Settings2 } from 'lucide-react'
import type { AccountCurrency } from '@/api/currencies'
import { NewBadge } from '@/components/NewBadge'
import { DEFAULT_CALENDAR_DISPLAY, type CalendarDisplay } from './displayOptions'

/** The details a row and its nights can show, in the order the panel lists them. */
const DETAILS: { key: 'photo' | 'price' | 'minStay' | 'guestName' | 'channel' | 'occupancy'; label: string; timelineOnly?: boolean }[] = [
  { key: 'photo', label: 'Property photo', timelineOnly: true },
  { key: 'price', label: 'Nightly price', timelineOnly: true },
  { key: 'minStay', label: 'Minimum stay' },
  { key: 'guestName', label: 'Guest name on booked nights', timelineOnly: true },
  { key: 'channel', label: 'Booking channel', timelineOnly: true },
  { key: 'occupancy', label: 'Occupancy', timelineOnly: true },
]

/**
 * The calendar's small gear: what the rows and nights show, how dense the
 * rows are, whether weekends stand out, and which currencies the "Show
 * prices in" switch offers.
 *
 * A panel beside the button rather than a dialog, because every change
 * applies at once and the calendar behind it is what is being adjusted.
 * Escape, the gear again or a click elsewhere closes it, and focus goes
 * back to the gear. In the month view it offers only what that view
 * draws: the minimum stay and the currencies (its nights always show their
 * price, and it has no rows, photos beside names or occupancy bars).
 */
export function DisplayMenu({
  display,
  currencies,
  view = 'timeline',
  onChange,
  onReset,
}: {
  display: CalendarDisplay
  /** The account's currencies; an empty list leaves the currency section out. */
  currencies: AccountCurrency[]
  view?: 'timeline' | 'months'
  onChange: (change: Partial<CalendarDisplay>) => void
  onReset: () => void
}) {
  const id = useId()
  const [open, setOpen] = useState(false)
  const button = useRef<HTMLButtonElement>(null)
  const panel = useRef<HTMLDivElement>(null)

  useEffect(() => {
    if (!open) return

    const close = (refocus: boolean) => {
      setOpen(false)
      if (refocus) button.current?.focus()
    }
    const away = (event: PointerEvent) => {
      const at = event.target as Node | null
      if (at === null || panel.current?.contains(at) || button.current?.contains(at)) return
      close(false)
    }
    const escape = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        event.preventDefault()
        close(true)
      }
    }

    document.addEventListener('pointerdown', away)
    document.addEventListener('keydown', escape)
    // Into the panel, so the keyboard lands on its first choice.
    panel.current?.querySelector<HTMLElement>('input, button, a')?.focus()

    return () => {
      document.removeEventListener('pointerdown', away)
      document.removeEventListener('keydown', escape)
    }
  }, [open])

  const timeline = view === 'timeline'
  const details = DETAILS.filter((detail) => timeline || detail.timelineOnly !== true)
  const changed = JSON.stringify(display) !== JSON.stringify(DEFAULT_CALENDAR_DISPLAY)

  return (
    <span className="cal-display">
      <button
        ref={button}
        type="button"
        className="btn btn--sm cal-display__gear"
        aria-label="Display options"
        title="Display options"
        aria-haspopup="dialog"
        aria-expanded={open}
        aria-controls={open ? `${id}-panel` : undefined}
        onClick={() => setOpen((current) => !current)}
      >
        <Settings2 size={16} aria-hidden />
        <NewBadge feature="calendar-display-options" />
      </button>

      {open && (
        <div ref={panel} id={`${id}-panel`} className="cal-display__panel" role="dialog" aria-modal="false" aria-label="Calendar display options">
          <fieldset className="cal-display__group">
            <legend className="field__label">Show</legend>
            {details.map((detail) => (
              <label key={detail.key} className="cal-display__check small">
                <input
                  type="checkbox"
                  checked={display[detail.key]}
                  onChange={(event) => onChange({ [detail.key]: event.target.checked })}
                />
                {detail.label}
              </label>
            ))}
            {timeline && (
              <label className="cal-display__check small">
                <input type="checkbox" checked={display.weekends} onChange={(event) => onChange({ weekends: event.target.checked })} />
                Weekends highlighted
              </label>
            )}
          </fieldset>

          {timeline && (
            <fieldset className="cal-display__group">
              <legend className="field__label">Rows</legend>
              {(['comfortable', 'compact'] as const).map((density) => (
                <label key={density} className="cal-display__check small">
                  <input
                    type="radio"
                    name={`${id}-density`}
                    checked={display.density === density}
                    onChange={() => onChange({ density })}
                  />
                  {density === 'comfortable' ? 'Comfortable' : 'Compact'}
                </label>
              ))}
            </fieldset>
          )}

          {currencies.length > 0 && (
            <fieldset className="cal-display__group">
              <legend className="field__label">Currencies to switch between</legend>
              {currencies.map((currency) => {
                const shown = !display.hiddenCurrencies.includes(currency.code)

                return (
                  <label key={currency.code} className="cal-display__check small">
                    <input
                      type="checkbox"
                      checked={shown}
                      onChange={() =>
                        onChange({
                          hiddenCurrencies: shown
                            ? [...display.hiddenCurrencies, currency.code]
                            : display.hiddenCurrencies.filter((code) => code !== currency.code),
                        })
                      }
                    />
                    {currency.code} <span className="faint">{currency.name}</span>
                  </label>
                )
              })}
              <p className="field__hint cal-display__hint">
                Each listing’s own currency is always offered. To add a currency to the account, go to{' '}
                <Link to="/settings">Settings, Currencies</Link>.
              </p>
            </fieldset>
          )}

          <div className="row row--between">
            <span className="small faint">Kept in this browser.</span>
            <button type="button" className="btn btn--ghost btn--sm" disabled={!changed} onClick={onReset}>
              Reset to defaults
            </button>
          </div>
        </div>
      )}
    </span>
  )
}
