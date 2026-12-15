import { useEffect, useId, useRef, useState, type KeyboardEvent, type MouseEvent, type PointerEvent } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, X } from 'lucide-react'
import { api } from '@/api/client'
import type { PricingNight, PricingPropertyDetail } from '@/api/pricing'
import { Chip } from '@/components/Chip'
import { NewBadge } from '@/components/NewBadge'
import { QueryState } from '@/components/QueryState'
import { formatDay } from '@/lib/datetime'
import { addCalendarDays, formatMoney } from '@/lib/format'
import { useBulkNights } from './bulkNights'
import { formatPrice, minorDigits, moneyOf, nightLabel, percent, pluralNights, signedMoney, weekday } from './format'
import { ManualPriceButton } from './ManualPriceEditor'
import { nightKey, parsePrice, type ManualPriceChange, type ManualPriceTarget } from './manualPrices'
import type { ManualPriceControls } from './PreviewStrip'

const TABLE_NIGHTS = 30

/**
 * Manage > Pricing's table of nights: the next 30, and any 30 after them up
 * to a year ahead.
 *
 * For somebody who may change the calendar's prices, each night's final
 * price is edited where it stands (click it, type, Enter or click away to
 * save, Escape to leave it), and nights can be chosen together to change at
 * once: click a night to choose it, shift-click to choose every night up to
 * it, or press on one and drag across the rest. A bar then sets a price or a
 * minimum stay on all of them, or takes their manual prices off, in as few
 * requests as their runs of consecutive dates.
 *
 * Every change goes through the calendar's own endpoint, so it is checked
 * against the saved floor there and reaches the channels like any calendar
 * edit. A later window is the same table the server works out from today
 * (`?from=`), so its columns mean exactly what the first 30's do.
 */
export function NightsTable({
  detail,
  from,
  onFrom,
  manual,
  onPrice,
}: {
  detail: PricingPropertyDetail
  /** The first night shown, or null for the next 30. */
  from: string | null
  onFrom: (from: string | null) => void
  /** The diamond's editor, for a night that has a manual price. */
  manual: ManualPriceControls | undefined
  /** Absent for somebody who may not change the calendar's prices. */
  onPrice: ((change: ManualPriceChange) => void) | undefined
}) {
  const id = useId()
  const off = detail.settings.mode === 'off'
  const today = detail.nights_from ?? detail.nights[0]?.date ?? null
  const latest = detail.nights_latest_from ?? null
  const listingId = detail.listing_id

  const later = useQuery({
    queryKey: ['pricing-property', detail.property.id, listingId, { from }],
    queryFn: () =>
      api.get<{ data: PricingPropertyDetail }>(`pricing/properties/${detail.property.id}`, {
        listing_id: listingId,
        from,
      }),
    enabled: from !== null,
    placeholderData: keepPreviousData,
  })

  const shown = from === null ? detail : later.data?.data
  const nights = shown?.nights ?? []
  const notes = shown?.notes ?? []
  const start = from ?? today
  const title = from === null ? 'Next 30 nights' : `30 nights from ${formatDay(start)}`
  const atToday = from === null || (today !== null && from <= today)
  const atLatest = latest !== null && start !== null && start >= latest

  const move = (days: number) => {
    if (start === null) return
    let next = addCalendarDays(start, days)
    if (today !== null && next <= today) {
      onFrom(null)
      return
    }
    if (latest !== null && next > latest) next = latest
    onFrom(next)
  }

  const floor = detail.settings.floor
  const currency = nights[0]?.final.currency ?? detail.property.currency

  const targetFor = (night: PricingNight): ManualPriceTarget => ({
    listingId: night.listing_id,
    listingName: detail.listings.length > 1 ? detail.listings.find((listing) => listing.id === night.listing_id)?.name : undefined,
    date: night.date,
    amount: night.override?.amount ?? night.final.amount,
    currency: night.override?.currency ?? night.final.currency,
    floor: floor !== null && floor.currency === (night.override?.currency ?? night.final.currency) ? floor.amount : null,
    automatic: detail.settings.mode === 'automatic',
    manual: night.override !== null,
  })

  // ---------- Choosing nights ----------

  const editable = onPrice !== undefined && listingId !== null
  const [selected, setSelected] = useState<Set<string>>(() => new Set())
  const anchor = useRef<string | null>(null)
  const drag = useRef<{ start: number; select: boolean; base: Set<string>; moved: boolean } | null>(null)
  const swallowClick = useRef(false)

  useEffect(() => {
    const end = () => {
      if (drag.current?.moved === true) swallowClick.current = true
      drag.current = null
    }
    window.addEventListener('pointerup', end)
    window.addEventListener('pointercancel', end)

    return () => {
      window.removeEventListener('pointerup', end)
      window.removeEventListener('pointercancel', end)
    }
  }, [])

  // Presses on the night's own controls (its price, the diamond, a field)
  // are theirs, not a choice of the night.
  const ownControl = (target: EventTarget) =>
    target instanceof Element && target.closest('button, a, input:not([type="checkbox"]), select, textarea') !== null

  const between = (from: number, to: number) =>
    nights.slice(Math.min(from, to), Math.max(from, to) + 1).map((night) => night.date)

  const onPointerDown = (event: PointerEvent, index: number) => {
    // The main button only: a right-click opens the browser's menu, not a choice.
    if (!editable || event.button > 0 || ownControl(event.target)) return
    const date = nights[index]?.date
    if (date === undefined) return
    drag.current = { start: index, select: !selected.has(date), base: new Set(selected), moved: false }
  }

  const onPointerOver = (index: number) => {
    const current = drag.current
    if (current === null) return
    if (index === current.start && !current.moved) return
    current.moved = true
    const next = new Set(current.base)
    for (const date of between(current.start, index)) {
      if (current.select) next.add(date)
      else next.delete(date)
    }
    anchor.current = nights[index]?.date ?? anchor.current
    setSelected(next)
  }

  const onRowClick = (event: MouseEvent, index: number) => {
    if (!editable || ownControl(event.target)) return
    if (swallowClick.current) {
      swallowClick.current = false
      return
    }
    const date = nights[index]?.date
    if (date === undefined) return

    const next = new Set(selected)
    const from = anchor.current === null ? -1 : nights.findIndex((night) => night.date === anchor.current)

    if (event.shiftKey && from !== -1) {
      for (const each of between(from, index)) next.add(each)
    } else if (next.has(date)) {
      next.delete(date)
    } else {
      next.add(date)
    }

    anchor.current = date
    setSelected(next)
  }

  const clear = () => {
    setSelected(new Set())
    anchor.current = null
  }

  const bulk = useBulkNights({
    patches: [['pricing-property', detail.property.id], ['pricing-draft-preview', detail.property.id]],
    refresh: [['pricing-property', detail.property.id], ['pricing-draft-preview', detail.property.id], ['calendar']],
    onDone: clear,
  })

  return (
    <section className="card mb-3">
      <header className="card__header row row--between">
        <h2>
          {title} <NewBadge feature="manual-price-on-the-spot" /> {editable && <NewBadge feature="pricing-bulk-nights" />}
        </h2>
        <span className="small muted">
          {off ? 'Off: no strategy adjustment.' : detail.settings.mode === 'suggest' ? 'Suggest only: what Automatic would set. Nothing is changed.' : 'Automatic.'}
        </span>
      </header>

      <div className="card__body stack">
        <div className="row pricing-nights__nav">
          <button
            type="button"
            className="btn btn--sm"
            aria-label="Earlier 30 nights"
            disabled={atToday}
            onClick={() => move(-TABLE_NIGHTS)}
          >
            <ChevronLeft size={16} aria-hidden />
          </button>
          <button
            type="button"
            className="btn btn--sm"
            aria-label="Later 30 nights"
            disabled={atLatest}
            onClick={() => move(TABLE_NIGHTS)}
          >
            <ChevronRight size={16} aria-hidden />
          </button>
          <label className="small muted" htmlFor={`${id}-from`}>
            Starting
          </label>
          <input
            id={`${id}-from`}
            type="date"
            style={{ width: 'auto' }}
            min={today ?? undefined}
            max={latest ?? undefined}
            value={start ?? ''}
            onChange={(event) => {
              const value = event.target.value
              if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return
              if (today !== null && value <= today) onFrom(null)
              else onFrom(latest !== null && value > latest ? latest : value)
            }}
          />
          {from !== null && (
            <button type="button" className="btn btn--ghost btn--sm" onClick={() => onFrom(null)}>
              Back to the next 30
            </button>
          )}
          {editable && (
            <span className="small faint">
              Click a price to change it. Click, shift-click or drag across nights to change several at once.
            </span>
          )}
        </div>

        {notes.map((note) => (
          <div key={note} className="notice notice--info">
            {note}
          </div>
        ))}
      </div>

      <QueryState isLoading={from !== null && later.isLoading} error={from !== null ? later.error : null}>
        <div className="table-wrap" style={{ opacity: from !== null && later.isPlaceholderData ? 0.6 : 1 }}>
          <table className="data pricing-nights__table" aria-label={title}>
            <thead>
              <tr>
                {editable && (
                  <th className="pricing-nights__select">
                    <span className="sr-only">Chosen</span>
                  </th>
                )}
                <th>Night</th>
                <th className="numeric">Base</th>
                <th className="numeric">Strategy adjustment</th>
                <th className="numeric">Floor</th>
                <th className="numeric">Final</th>
                <th className="numeric">Min stay</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {nights.map((night, index) => (
                <NightRow
                  key={night.date}
                  night={night}
                  off={off}
                  manual={manual}
                  target={editable ? targetFor(night) : null}
                  chosen={selected.has(night.date)}
                  onPrice={onPrice}
                  onPointerDown={(event) => onPointerDown(event, index)}
                  onPointerOver={() => onPointerOver(index)}
                  onClick={(event) => onRowClick(event, index)}
                />
              ))}
            </tbody>
          </table>
        </div>
      </QueryState>

      {editable && selected.size > 0 && (
        <BulkBar
          count={selected.size}
          currency={currency}
          floor={floor !== null && floor.currency === currency ? floor.amount : null}
          pending={bulk.isPending}
          onApply={(change) => bulk.change({ listingId, currency, dates: [...selected], ...change })}
          onClear={clear}
        />
      )}
    </section>
  )
}

function NightRow({
  night,
  off,
  manual,
  target,
  chosen,
  onPrice,
  onPointerDown,
  onPointerOver,
  onClick,
}: {
  night: PricingNight
  off: boolean
  manual: ManualPriceControls | undefined
  /** The night as an inline edit sends it; null when it may not be edited here. */
  target: ManualPriceTarget | null
  chosen: boolean
  onPrice: ((change: ManualPriceChange) => void) | undefined
  onPointerDown: (event: PointerEvent) => void
  onPointerOver: () => void
  onClick: (event: MouseEvent) => void
}) {
  const adjusted = !off && night.adjustment_basis_points !== 0
  const diamond = manual?.targetFor(night) ?? null
  const failure = manual?.failureFor(night.listing_id, night.date) ?? null

  return (
    <tr
      className={chosen ? 'is-selected' : undefined}
      aria-selected={target !== null ? chosen : undefined}
      onPointerDown={onPointerDown}
      onPointerOver={onPointerOver}
      onClick={onClick}
    >
      {target !== null && (
        <td className="pricing-nights__select">
          <input
            type="checkbox"
            checked={chosen}
            aria-label={`Choose ${nightLabel(night.date)}`}
            // The row's click toggles it, so a press here and a press on the
            // night's date do the same thing.
            onChange={() => {}}
          />
        </td>
      )}
      <td className={target !== null ? 'pricing-nights__night' : undefined}>
        {formatDay(night.date)} <span className="faint small">{weekday(night.date)}</span>
      </td>
      <td className="numeric">{formatMoney(night.base)}</td>
      <td className="numeric">
        {adjusted ? (
          <>
            {signedMoney(night.adjustment)} <span className="muted small">({percent(night.adjustment_basis_points)})</span>
            {night.strategies.length > 0 && (
              <div className="faint small">{night.strategies.map((strategy) => `${strategy.label} ${percent(strategy.basis_points)}`).join(' · ')}</div>
            )}
          </>
        ) : (
          '—'
        )}
      </td>
      <td className="numeric">{formatMoney(night.floor)}</td>
      <td className="numeric">
        {night.pending === 'clear' ? (
          <span className="faint small">Back to the rules…</span>
        ) : (
          <>
            {target !== null && onPrice !== undefined && night.pending === undefined ? (
              <InlinePrice night={night} target={target} onSave={(amount) => onPrice({ target, amount })} />
            ) : (
              <strong>{formatMoney(night.final)}</strong>
            )}
            {night.pending === 'set' && <div className="faint small">Saving…</div>}
            {night.changes && !off && <div className="faint small">now {formatMoney(night.current)}</div>}
          </>
        )}
      </td>
      <td className="numeric">{night.minimum_nights != null && night.minimum_nights > 0 ? pluralNights(night.minimum_nights) : '—'}</td>
      <td>
        <span className="row wrap" style={{ gap: 4 }}>
          {diamond !== null && manual !== undefined ? (
            <ManualPriceButton target={diamond} open={manual.openKey === nightKey(diamond.listingId, diamond.date)} onOpen={manual.open} />
          ) : (
            night.override !== null && <Chip label="Manual price" colour="amber" />
          )}
          {!night.available && <Chip label="Booked or closed" colour="slate" />}
          {night.floor_applied && <Chip label="At floor" colour="rose" />}
          {night.held && <Chip label="Reverted" colour="sky" />}
        </span>
        {failure !== null && (
          <p className="manual-price-failure" role="alert">
            {failure.change.amount === null ? 'Not removed: ' : 'Not saved: '}
            {failure.message}
          </p>
        )}
      </td>
    </tr>
  )
}

/**
 * A night's final price, changed where it stands.
 *
 * The price is a button; pressed, it becomes a field with the night's price
 * (its manual price, or what it charges now). Enter or moving away saves,
 * Escape leaves it as it was, and the button has focus again either way.
 * Saving the price the night already has sends nothing, so clicking in and
 * out never pins a night's price by accident.
 */
function InlinePrice({ night, target, onSave }: { night: PricingNight; target: ManualPriceTarget; onSave: (amount: number) => void }) {
  const id = useId()
  const [editing, setEditing] = useState(false)
  const [value, setValue] = useState('')
  const [error, setError] = useState<string | null>(null)
  const button = useRef<HTMLButtonElement>(null)
  const input = useRef<HTMLInputElement>(null)
  const wasEditing = useRef(false)
  // Whether the field is still waiting for an answer: Enter or Escape
  // settles it, and the blur that follows the field going away must not
  // save a second time, or save what Escape meant to drop.
  const active = useRef(false)

  useEffect(() => {
    if (editing) {
      input.current?.focus()
      input.current?.select()
    } else if (wasEditing.current) {
      button.current?.focus()
    }
    wasEditing.current = editing
  }, [editing])

  const open = () => {
    setValue(moneyOf(target.amount, target.currency).formatted)
    setError(null)
    active.current = true
    setEditing(true)
  }

  const cancel = () => {
    active.current = false
    setEditing(false)
  }

  const commit = () => {
    if (!active.current) return
    const parsed = parsePrice(value, target.currency, minorDigits(target.currency), target.floor)
    if ('error' in parsed) {
      setError(parsed.error)
      return
    }
    active.current = false
    setEditing(false)
    if (parsed.amount !== target.amount) onSave(parsed.amount)
  }

  const keys = (event: KeyboardEvent) => {
    if (event.key === 'Enter') {
      event.preventDefault()
      commit()
    } else if (event.key === 'Escape') {
      event.preventDefault()
      event.stopPropagation()
      cancel()
    }
  }

  if (!editing) {
    return (
      <button
        ref={button}
        type="button"
        className="pricing-inline"
        aria-label={`${formatPrice(night.final)} on ${nightLabel(night.date)}: change the price`}
        onClick={open}
      >
        {formatMoney(night.final)}
      </button>
    )
  }

  return (
    <>
      <input
        ref={input}
        className="pricing-inline__input"
        type="text"
        inputMode="decimal"
        autoComplete="off"
        aria-label={`Price for ${nightLabel(night.date)}, in ${target.currency}`}
        aria-invalid={error !== null}
        aria-describedby={error !== null ? `${id}-error` : undefined}
        value={value}
        onChange={(event) => {
          setValue(event.target.value)
          setError(null)
        }}
        onKeyDown={keys}
        onBlur={commit}
      />
      {error !== null && (
        <p id={`${id}-error`} className="pricing-inline__error" role="alert">
          {error}
        </p>
      )}
    </>
  )
}

/**
 * What to do with the nights chosen: a price, a minimum stay, or both, or
 * their manual prices taken off. Checked here before anything is sent; the
 * server checks the floor again.
 */
function BulkBar({
  count,
  currency,
  floor,
  pending,
  onApply,
  onClear,
}: {
  count: number
  currency: string
  floor: number | null
  pending: boolean
  onApply: (change: { amount?: number | null; minimumNights?: number }) => void
  onClear: () => void
}) {
  const id = useId()
  const [price, setPrice] = useState('')
  const [minimum, setMinimum] = useState('')
  const [error, setError] = useState<string | null>(null)

  const apply = () => {
    const change: { amount?: number; minimumNights?: number } = {}

    if (price.trim() !== '') {
      const parsed = parsePrice(price, currency, minorDigits(currency), floor)
      if ('error' in parsed) {
        setError(parsed.error)
        return
      }
      change.amount = parsed.amount
    }

    if (minimum.trim() !== '') {
      const nights = Number(minimum)
      if (!Number.isInteger(nights) || nights < 1 || nights > 365) {
        setError('A minimum stay is a whole number of nights, from 1 to 365.')
        return
      }
      change.minimumNights = nights
    }

    if (change.amount === undefined && change.minimumNights === undefined) {
      setError('Type a price, a minimum stay, or both.')
      return
    }

    setError(null)
    onApply(change)
    setPrice('')
    setMinimum('')
  }

  return (
    <div className="pricing-bulk" role="region" aria-label="Change the chosen nights">
      <span className="pricing-bulk__count" aria-live="polite">
        {pluralNights(count)} chosen
      </span>
      <div className="field">
        <label className="field__label" htmlFor={`${id}-price`}>
          Price per night ({currency})
        </label>
        <input
          id={`${id}-price`}
          type="text"
          inputMode="decimal"
          autoComplete="off"
          value={price}
          placeholder="Keep"
          onChange={(event) => {
            setPrice(event.target.value)
            setError(null)
          }}
          onKeyDown={(event) => event.key === 'Enter' && apply()}
        />
      </div>
      <div className="field">
        <label className="field__label" htmlFor={`${id}-minimum`}>
          Minimum stay (nights)
        </label>
        <input
          id={`${id}-minimum`}
          type="number"
          min={1}
          max={365}
          value={minimum}
          placeholder="Keep"
          onChange={(event) => {
            setMinimum(event.target.value)
            setError(null)
          }}
          onKeyDown={(event) => event.key === 'Enter' && apply()}
        />
      </div>
      <button type="button" className="btn btn--primary btn--sm" disabled={pending} onClick={apply}>
        {pending ? 'Saving…' : `Apply to ${pluralNights(count)}`}
      </button>
      <button type="button" className="btn btn--ghost btn--sm" disabled={pending} onClick={() => onApply({ amount: null })}>
        Remove manual prices
      </button>
      <button type="button" className="btn btn--ghost btn--sm" onClick={onClear}>
        <X size={14} aria-hidden /> Clear
      </button>
      {floor !== null && <span className="small faint">Not below the minimum nightly price, {formatPrice(moneyOf(floor, currency))}.</span>}
      {error !== null && (
        <p className="field__error small" role="alert" style={{ flexBasis: '100%', margin: 0 }}>
          {error}
        </p>
      )}
    </div>
  )
}
