import { useEffect, useId, useLayoutEffect, useRef, useState, type FormEvent, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { Pencil, Undo2, X } from 'lucide-react'
import { formatPrice, minorDigits, moneyOf, nightLabel } from './format'
import { parsePrice, type ManualPriceTarget } from './manualPrices'

/**
 * Change or remove one night's manual price, next to the night.
 *
 * A small panel beside whatever opened it (a bottom sheet on a phone):
 * the price in the listing's own currency, checked against the property's
 * minimum before anything is sent, and "Remove manual price", which asks
 * once more because the night's price then comes from the rules again.
 *
 * It only says what the person chose. Saving, the optimistic change on
 * screen and putting it back on a refusal are the caller's
 * ({@link useManualPrices}), so the panel closes at once and the night shows
 * the change straight away.
 */
export function ManualPriceEditor({
  target,
  anchor,
  onSubmit,
  onClose,
}: {
  target: ManualPriceTarget
  /** What opened it: the panel sits next to it and focus goes back to it. */
  anchor: HTMLElement | SVGElement | null
  /** A price in minor units, or null to remove the manual price. */
  onSubmit: (amount: number | null) => void
  onClose: () => void
}) {
  const id = useId()
  const panel = useRef<HTMLDivElement>(null)
  const input = useRef<HTMLInputElement>(null)
  const confirmButton = useRef<HTMLButtonElement>(null)
  const digits = minorDigits(target.currency)
  const current = moneyOf(target.amount, target.currency)
  const [value, setValue] = useState(current.formatted)
  const [error, setError] = useState<string | null>(null)
  const [confirming, setConfirming] = useState(false)

  // Next to the anchor, below it unless there is no room; kept there while
  // the page scrolls. Written straight onto the panel so moving it redraws
  // nothing else.
  useLayoutEffect(() => {
    const place = () => {
      const element = panel.current
      if (element === null || anchor === null) return

      const box = anchor.getBoundingClientRect()
      const margin = 8
      const width = element.offsetWidth
      const height = element.offsetHeight
      const left = Math.min(Math.max(margin, box.left + box.width / 2 - width / 2), window.innerWidth - width - margin)
      const below = box.bottom + 6
      const above = box.top - height - 6
      const top = below + height + margin > window.innerHeight && above > margin ? above : below

      element.style.setProperty('--manual-price-top', `${Math.max(margin, top)}px`)
      element.style.setProperty('--manual-price-left', `${Math.max(margin, left)}px`)
    }

    place()
    window.addEventListener('resize', place)
    window.addEventListener('scroll', place, true)

    return () => {
      window.removeEventListener('resize', place)
      window.removeEventListener('scroll', place, true)
    }
  })

  useEffect(() => {
    input.current?.focus()
    input.current?.select()

    // Back to whatever opened it, if it is still there.
    return () => {
      if (anchor?.isConnected) anchor.focus()
    }
  }, [anchor])

  useEffect(() => {
    if (confirming) confirmButton.current?.focus()
  }, [confirming])

  useEffect(() => {
    const away = (event: PointerEvent) => {
      const at = event.target as Node | null
      if (at === null || panel.current?.contains(at) || anchor?.contains(at)) return
      onClose()
    }
    const escape = (event: KeyboardEvent) => {
      if (event.key === 'Escape') onClose()
    }

    document.addEventListener('pointerdown', away)
    document.addEventListener('keydown', escape)

    return () => {
      document.removeEventListener('pointerdown', away)
      document.removeEventListener('keydown', escape)
    }
  }, [anchor, onClose])

  const submit = (event: FormEvent) => {
    event.preventDefault()

    const parsed = parsePrice(value, target.currency, digits, target.floor)
    if ('error' in parsed) {
      setError(parsed.error)
      return
    }

    // Unchanged is nothing to send, except on a night with no manual price
    // yet: there, saving the price it has now pins it.
    if (parsed.amount === target.amount && target.manual !== false) {
      onClose()
      return
    }

    onSubmit(parsed.amount)
  }

  const night = nightLabel(target.date)

  return createPortal(
    <div
      ref={panel}
      className="manual-price"
      role="dialog"
      aria-modal="false"
      aria-labelledby={`${id}-title`}
      aria-describedby={`${id}-night`}
      data-testid="manual-price-editor"
    >
      <header className="manual-price__header">
        <div className="manual-price__heading">
          <h2 id={`${id}-title`} className="manual-price__title">
            <span className="pc-mark pc-mark--override" aria-hidden="true" /> Manual price
          </h2>
          <p id={`${id}-night`} className="manual-price__night">
            {night}
            {target.listingName !== undefined && ` · ${target.listingName}`}
          </p>
        </div>
        <button type="button" className="btn btn--ghost btn--sm" aria-label="Close" onClick={onClose}>
          <X size={14} aria-hidden />
        </button>
      </header>

      {confirming ? (
        <div className="manual-price__body">
          <p className="manual-price__confirm">
            Remove the manual price of <strong>{formatPrice(current)}</strong> on {night}? The night goes back to following
            the pricing rules
            {target.automatic
              ? '; with Automatic on, the strategies set it again at the next recompute (after the property’s midnight or the next booking).'
              : '.'}
          </p>
          <div className="row wrap">
            <button ref={confirmButton} type="button" className="btn btn--danger btn--sm" onClick={() => onSubmit(null)}>
              <Undo2 size={14} aria-hidden /> Remove manual price
            </button>
            <button type="button" className="btn btn--ghost btn--sm" onClick={() => setConfirming(false)}>
              Keep it
            </button>
          </div>
        </div>
      ) : (
        <form className="manual-price__body" onSubmit={submit} noValidate>
          <label className="field__label" htmlFor={`${id}-price`}>
            Price for the night
          </label>
          <div className="manual-price__input">
            <input
              ref={input}
              id={`${id}-price`}
              type="text"
              inputMode="decimal"
              autoComplete="off"
              value={value}
              aria-invalid={error !== null}
              aria-describedby={`${id}-hint${error !== null ? ` ${id}-error` : ''}`}
              onChange={(event) => {
                setValue(event.target.value)
                setError(null)
              }}
            />
            <span className="manual-price__currency">{target.currency}</span>
          </div>
          <p id={`${id}-hint`} className="field__hint manual-price__hint">
            {target.manual === false && <>No manual price on this night yet: it follows the pricing rules. </>}
            In the listing’s own currency.
            {target.floor !== null && <> Not below the minimum nightly price, {formatPrice(moneyOf(target.floor, target.currency))}.</>}
          </p>
          {error !== null && (
            <p id={`${id}-error`} className="field__error manual-price__hint" role="alert">
              {error}
            </p>
          )}
          <div className="row wrap">
            <button type="submit" className="btn btn--primary btn--sm">
              <Pencil size={14} aria-hidden /> Save price
            </button>
            <button type="button" className="btn btn--ghost btn--sm" onClick={onClose}>
              Cancel
            </button>
          </div>
          {target.manual !== false && (
            <div className="manual-price__remove">
              <button type="button" className="btn btn--ghost btn--sm manual-price__remove-button" onClick={() => setConfirming(true)}>
                <Undo2 size={14} aria-hidden /> Remove manual price
              </button>
              <span className="field__hint">Back to the pricing rules for this night.</span>
            </div>
          )}
        </form>
      )}

      <p className="manual-price__note">Sent to the connected channels by the usual push, like any change made on the calendar.</p>
    </div>,
    document.body,
  )
}

/**
 * The control on a night with a manual price: the diamond the preview uses
 * for one, and what opens the editor.
 */
export function ManualPriceButton({
  target,
  open,
  className = 'manual-price-trigger',
  children,
  onOpen,
}: {
  target: ManualPriceTarget
  /** Its editor is the one open. */
  open: boolean
  className?: string
  /** In place of the diamond and "Manual price", such as a calendar cell's price. */
  children?: ReactNode
  onOpen: (target: ManualPriceTarget, anchor: HTMLElement) => void
}) {
  const price = formatPrice(moneyOf(target.amount, target.currency))

  return (
    <button
      type="button"
      className={className}
      aria-haspopup="dialog"
      aria-expanded={open}
      aria-label={`Manual price ${price} on ${nightLabel(target.date)}${target.listingName !== undefined ? `, ${target.listingName}` : ''}: change or remove`}
      data-manual-price={`${target.listingId}|${target.date}`}
      onClick={(event) => onOpen(target, event.currentTarget)}
    >
      {children ?? (
        <>
          <span className="pc-mark pc-mark--override" aria-hidden="true" />
          <span>Manual price</span>
          <Pencil size={12} aria-hidden />
        </>
      )}
    </button>
  )
}
