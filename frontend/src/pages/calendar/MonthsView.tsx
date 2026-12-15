import { useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { useQueries, useQuery } from '@tanstack/react-query'
import { ArrowUp, ChevronLeft, ChevronRight } from 'lucide-react'
import { api } from '@/api/client'
import { FRESH } from '@/api/queries'
import {
  convertMinor,
  CURRENCIES_KEY,
  useDisplayCurrency,
  type CurrenciesResponse,
  type DisplayRate,
} from '@/api/currencies'
import type { CalendarResponse } from '@/api/types'
import { QueryState } from '@/components/QueryState'
import { Segmented } from '@/components/Segmented'
import { formatDay, formatMonth, weekdayNames } from '@/lib/datetime'
import { dateInTimezone } from '@/lib/format'
import { prefersReducedMotion } from '@/lib/interactions'
import { useAuth } from '@/lib/auth'
import { nightLabel } from '../pricing/format'
import { ManualPriceEditor } from '../pricing/ManualPriceEditor'
import { useManualPrices, type ManualPriceTarget } from '../pricing/manualPrices'
import { calendarMonthQuery, calendarRailQuery, railName, type CalendarRailListing } from './api'
import { ListingRail } from './ListingRail'
import { ListingSummary, type NightlyRange } from './ListingSummary'
import { MonthSection } from './MonthSection'
import { calendarPricePatch } from './prices'
import { calendarReach, inReach, monthOf, monthsInReach, monthWindow, WEEK_STARTS_ON } from './reach'
import { StayCard } from './StayCard'
import type { CalendarStay } from './stays'
import { useMonthsListing } from './view'
import { DisplayMenu } from './DisplayMenu'
import { useCalendarDisplay } from './displayOptions'

const NO_RATES: DisplayRate[] = []
const NO_LISTINGS: CalendarRailListing[] = []

/**
 * The calendar's month view: one listing at a time, month after month, the
 * way a host reads their own diary.
 *
 * A rail of the listings down the left, the months in one scrolling stream
 * (opening at this month, reaching twelve months either way and no further),
 * and the listing's pricing, discounts, stay rules and cancellation policy
 * down the right. Each month asks for its own nights as it comes near the
 * screen, so scrolling a year never makes a year-long request.
 *
 * Nights that can still be sold open the manual price editor; past nights,
 * and anything beyond the reach, are read-only. Stays are bars with the
 * guest's initials and name, and open the booking.
 */
export function MonthsView({ viewSwitch }: { viewSwitch: ReactNode }) {
  const { can, canAny, session } = useAuth()

  // Prices in another currency, for reading only: the same choice as the
  // timeline's, kept per person in this browser.
  const currencies = useQuery({
    queryKey: CURRENCIES_KEY,
    queryFn: () => api.get<CurrenciesResponse>('currencies'),
    enabled: canAny(['calendar.view', 'organization.view']),
    staleTime: FRESH.reference,
  })
  const accountCurrencies = currencies.data?.data ?? []
  const displayRates = currencies.data?.meta.rates ?? NO_RATES
  const [chosenCurrency, chooseCurrency] = useDisplayCurrency(session?.user.id)
  // The timeline's gear choices, shared: the currencies the switch offers
  // and whether a night shows its minimum stay.
  const [display, changeDisplay, resetDisplay] = useCalendarDisplay(session?.user.id)
  const switchable = accountCurrencies.filter((currency) => !display.hiddenCurrencies.includes(currency.code))
  const displayCurrency = switchable.some((currency) => currency.code === chosenCurrency) ? chosenCurrency : null

  const today = dateInTimezone(new Date(), session?.organization?.timezone ?? 'UTC')
  const reach = useMemo(() => calendarReach(today), [today])
  const months = useMemo(() => monthsInReach(reach), [reach])
  const currentIndex = Math.max(0, months.indexOf(monthOf(today)))
  const weekdays = useMemo(() => weekdayNames(WEEK_STARTS_ON), [])

  const rail = useQuery(calendarRailQuery())
  const listings = rail.data?.data ?? NO_LISTINGS
  const [chosenListing, chooseListing] = useMonthsListing()
  const listing = listings.find((candidate) => candidate.listing_id === chosenListing) ?? listings[0]

  // The month at the top of the stream: set at once by every way of moving,
  // and followed while the stream is scrolled by hand.
  const [focus, setFocus] = useState(currentIndex)
  const [seen, setSeen] = useState<ReadonlySet<string>>(() => new Set())
  const stream = useRef<HTMLDivElement>(null)
  const sections = useRef(new Map<string, HTMLElement>())
  const observers = useRef<{ near: IntersectionObserver; top: IntersectionObserver } | null>(null)

  const sectionRefs = useMemo(
    () =>
      new Map(
        months.map((month) => [
          month,
          (element: HTMLElement | null) => {
            const previous = sections.current.get(month)
            if (previous !== undefined && previous !== element) {
              observers.current?.near.unobserve(previous)
              observers.current?.top.unobserve(previous)
            }
            if (element === null) {
              sections.current.delete(month)
              return
            }
            sections.current.set(month, element)
            observers.current?.near.observe(element)
            observers.current?.top.observe(element)
          },
        ]),
      ),
    [months],
  )

  const hasStream = listing !== undefined

  useEffect(() => {
    const root = stream.current
    if (!hasStream || root === null || typeof IntersectionObserver === 'undefined') return

    // Months coming within a screen or so: their nights are asked for.
    const near = new IntersectionObserver(
      (entries) => {
        const arriving = entries
          .filter((entry) => entry.isIntersecting)
          .map((entry) => entry.target.getAttribute('data-month'))
          .filter((month): month is string => month !== null)

        if (arriving.length > 0) {
          setSeen((current) => (arriving.every((month) => current.has(month)) ? current : new Set([...current, ...arriving])))
        }
      },
      { root, rootMargin: '600px 0px' },
    )

    // The topmost month in the upper part of the stream is the one shown.
    const showing = new Map<string, boolean>()
    const top = new IntersectionObserver(
      (entries) => {
        for (const entry of entries) {
          const month = entry.target.getAttribute('data-month')
          if (month !== null) showing.set(month, entry.isIntersecting)
        }
        const first = months.findIndex((month) => showing.get(month) === true)
        if (first !== -1) setFocus(first)
      },
      { root, rootMargin: '0px 0px -60% 0px' },
    )

    for (const element of sections.current.values()) {
      near.observe(element)
      top.observe(element)
    }
    observers.current = { near, top }

    return () => {
      near.disconnect()
      top.disconnect()
      observers.current = null
    }
  }, [hasStream, months])

  const scrollToMonth = useCallback(
    (index: number, smooth = true) => {
      const target = Math.min(months.length - 1, Math.max(0, index))
      setFocus(target)

      const month = months[target]
      const element = month === undefined ? undefined : sections.current.get(month)
      const root = stream.current
      if (element === undefined || root === null) return

      const behavior: ScrollBehavior = smooth && !prefersReducedMotion() ? 'smooth' : 'auto'
      if (typeof root.scrollTo === 'function') root.scrollTo({ top: element.offsetTop, behavior })
      else root.scrollTop = element.offsetTop
    },
    [months],
  )

  // Opens at this month, once there is a stream to scroll.
  const opened = useRef(false)
  useLayoutEffect(() => {
    if (!hasStream || opened.current) return
    opened.current = true
    scrollToMonth(currentIndex, false)
  }, [hasStream, currentIndex, scrollToMonth])

  // A night's manual price, changed on the spot, exactly as on the timeline.
  const canSetManual = can('calendar.update') && can('listings.update')
  const manualPrices = useManualPrices({
    patches: [calendarPricePatch],
    refresh: [['calendar'], ['pricing-property'], ['pricing-draft-preview']],
  })
  const [editingPrice, setEditingPrice] = useState<{ target: ManualPriceTarget; anchor: HTMLElement } | null>(null)
  const editManualPrice = useCallback(
    (target: ManualPriceTarget, anchor: HTMLElement) => setEditingPrice({ target, anchor }),
    [setEditingPrice],
  )
  const closeEditor = useCallback(() => setEditingPrice(null), [setEditingPrice])

  const [openStay, setOpenStay] = useState<{ stay: CalendarStay; anchor: HTMLElement } | null>(null)
  const showStay = useCallback((stay: CalendarStay, anchor: HTMLElement) => setOpenStay({ stay, anchor }), [])
  const closeStay = useCallback(() => setOpenStay(null), [])

  // The nightly range over the months on screen, from the months already
  // fetched (nothing extra is asked for).
  const onScreen = months.slice(focus, focus + 2)
  const windows = useQueries({
    queries:
      listing === undefined
        ? []
        : onScreen.map((month) => {
            const nights = monthWindow(month, reach)

            return { ...calendarMonthQuery(listing.listing_id, nights.from, nights.to), enabled: false }
          }),
  })
  const range = nightlyRange(
    windows.map((window) => window.data),
    listing,
    today,
    displayCurrency,
    displayRates,
    onScreen,
  )

  const limitId = useId()
  const atStart = focus <= 0
  const atEnd = focus >= months.length - 1
  const backLimit = `The calendar goes back 12 months, to ${formatDay(reach.earliest)}.`
  const aheadLimit = `The calendar goes 12 months ahead, to ${formatDay(reach.latest)}.`
  const [goTo, setGoTo] = useState('')
  const [goToNote, setGoToNote] = useState<string | null>(null)

  function jumpToDate(value: string) {
    setGoTo(value)
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return

    const date = inReach(value, reach) ? value : value < reach.earliest ? reach.earliest : reach.latest
    setGoToNote(date === value ? null : value < reach.earliest ? backLimit : aheadLimit)
    scrollToMonth(months.indexOf(monthOf(date)))
    window.setTimeout(() => {
      stream.current?.querySelector<HTMLElement>(`[data-day="${date}"] button, [data-day="${date}"] .cal-night__face`)?.focus?.()
    }, 0)
  }

  return (
    <>
      <div className="page-header">
        <div>
          <h1>Calendar</h1>
          <div className="page-header__subtitle">One listing at a time, month by month</div>
        </div>
        <div className="row">{viewSwitch}</div>
      </div>

      <div className="filters cal-months__toolbar">
        <div className="row wrap cal-months__nav">
          <button
            type="button"
            className="btn btn--sm"
            aria-label="Previous month"
            aria-disabled={atStart}
            aria-describedby={atStart ? `${limitId}-back` : undefined}
            title={atStart ? backLimit : 'Previous month'}
            onClick={() => !atStart && scrollToMonth(focus - 1)}
          >
            <ChevronLeft size={16} aria-hidden />
          </button>
          <div className="field">
            <label className="field__label" htmlFor={`${limitId}-month`}>
              Month
            </label>
            <select id={`${limitId}-month`} value={months[focus]} onChange={(event) => scrollToMonth(months.indexOf(event.target.value))}>
              {months.map((month) => (
                <option key={month} value={month}>
                  {formatMonth(month)}
                </option>
              ))}
            </select>
          </div>
          <button
            type="button"
            className="btn btn--sm"
            aria-label="Next month"
            aria-disabled={atEnd}
            aria-describedby={atEnd ? `${limitId}-ahead` : undefined}
            title={atEnd ? aheadLimit : 'Next month'}
            onClick={() => !atEnd && scrollToMonth(focus + 1)}
          >
            <ChevronRight size={16} aria-hidden />
          </button>
          <div className="field">
            <label className="field__label" htmlFor={`${limitId}-date`}>
              Go to date
            </label>
            <input
              id={`${limitId}-date`}
              type="date"
              min={reach.earliest}
              max={reach.latest}
              value={goTo}
              onChange={(event) => jumpToDate(event.target.value)}
            />
          </div>
          <button type="button" className="btn" onClick={() => scrollToMonth(currentIndex)}>
            Today
          </button>
        </div>

        <DisplayMenu display={display} currencies={accountCurrencies} view="months" onChange={changeDisplay} onReset={resetDisplay} />

        {switchable.length > 0 && (
          <div className="field filters__end">
            <span className="field__label">Show prices in</span>
            <Segmented
              label="Show prices in"
              value={displayCurrency ?? 'own'}
              onChange={(value) => chooseCurrency(value === 'own' ? null : value)}
              options={[
                { value: 'own', label: 'Listing’s own' },
                ...switchable.map((currency) => ({ value: currency.code, label: currency.code })),
              ]}
            />
          </div>
        )}
      </div>

      <div className="cal-months__notes small muted">
        {atStart && <p id={`${limitId}-back`}>{backLimit}</p>}
        {atEnd && <p id={`${limitId}-ahead`}>{aheadLimit}</p>}
        {goToNote !== null && !atStart && !atEnd && <p>{goToNote}</p>}
        {focus <= currentIndex && (
          <p data-testid="calendar-past-note">
            Nights before today are read-only: they show who stayed, and the price each was sold at or set to where one was kept.
          </p>
        )}
        {displayCurrency !== null && (
          <p>Prices shown in {displayCurrency}, rounded to whole units, for reading only. Each listing’s own currency is what prices are set in.</p>
        )}
      </div>

      {manualPrices.failure !== null && (
        <div className="notice notice--error mb-3 row row--between" role="alert">
          <span>
            {manualPrices.failure.change.amount === null ? 'The manual price was not removed' : 'The manual price was not saved'}{' '}
            for {manualPrices.failure.change.target.listingName ?? 'the listing'} on {nightLabel(manualPrices.failure.change.target.date)}:{' '}
            {manualPrices.failure.message}
          </span>
          <button type="button" className="btn btn--ghost btn--sm" onClick={manualPrices.dismiss}>
            Dismiss
          </button>
        </div>
      )}

      {editingPrice !== null && (
        <ManualPriceEditor
          key={`${editingPrice.target.listingId}|${editingPrice.target.date}`}
          target={editingPrice.target}
          anchor={editingPrice.anchor}
          onClose={closeEditor}
          onSubmit={(amount) => {
            manualPrices.change({ target: editingPrice.target, amount })
            setEditingPrice(null)
          }}
        />
      )}

      {openStay !== null && <StayCard stay={openStay.stay} anchor={openStay.anchor} today={today} onClose={closeStay} />}

      <QueryState
        isLoading={rail.isLoading}
        error={rail.error}
        isEmpty={listings.length === 0}
        emptyTitle="Nothing to show a calendar for"
        emptyBody="Add a property and it appears here. A listing does not have to be published — a draft shows too, because bookings can be taken against one by hand."
      >
        {listing !== undefined && (
          <div className="cal-months">
            <ListingRail listings={listings} selected={listing.listing_id} onSelect={chooseListing} />

            <div className="cal-months__main">
              <p className="cal-months__listing">
                <strong>{railName(listing)}</strong>
                {listing.listing_status !== 'published' && <span className="small faint"> · not on sale · {listing.listing_status}</span>}
              </p>

              <div className="cal-months__frame">
                <div ref={stream} className="cal-months__stream" tabIndex={-1} aria-label={`Months of ${railName(listing)}`}>
                  {months.map((month, index) => (
                    <MonthSection
                      key={month}
                      month={month}
                      listing={listing}
                      reach={reach}
                      load={seen.has(month) || Math.abs(index - focus) <= 1}
                      weekdays={weekdays}
                      weekStart={WEEK_STARTS_ON}
                      displayCurrency={displayCurrency}
                      displayRates={displayRates}
                      showMinStay={display.minStay}
                      canEdit={canSetManual}
                      editingDate={editingPrice?.target.listingId === listing.listing_id ? editingPrice.target.date : null}
                      sectionRef={sectionRefs.get(month)!}
                      onNight={editManualPrice}
                      onStay={showStay}
                    />
                  ))}
                  <p className="cal-months__edge small muted">{aheadLimit}</p>
                </div>

                {focus !== currentIndex && (
                  <button type="button" className="btn cal-months__today" onClick={() => scrollToMonth(currentIndex)}>
                    <ArrowUp size={15} aria-hidden className={focus > currentIndex ? undefined : 'cal-months__today-down'} /> Back to today
                  </button>
                )}
              </div>
            </div>

            <ListingSummary listing={listing} range={range} />
          </div>
        )}
      </QueryState>
    </>
  )
}

/**
 * The lowest and highest price of the nights still for sale in the months
 * given, in the currency the screen shows prices in.
 */
function nightlyRange(
  windows: (CalendarResponse | undefined)[],
  listing: CalendarRailListing | undefined,
  today: string,
  displayCurrency: string | null,
  displayRates: DisplayRate[],
  months: string[],
): NightlyRange | null {
  if (listing === undefined) return null

  let min = Infinity
  let max = -Infinity
  let currency: string | null = null

  for (const window of windows) {
    const row = window?.listings.find((candidate) => candidate.listing_id === listing.listing_id)
    if (row === undefined) continue

    for (const day of row.days) {
      if (day.past === true || day.date < today || day.sold_units > 0 || !day.available) continue
      if (typeof day.rate !== 'number' || day.rate <= 0) continue

      const converted = displayCurrency !== null ? convertMinor(day.rate, row.currency, displayCurrency, displayRates) : null
      const amount = converted?.minor ?? day.rate
      const unit = converted?.currency ?? row.currency

      // One currency per range: a night with no rate to convert at is left
      // in its own and not mixed in.
      if (currency !== null && unit !== currency) continue
      currency = unit
      min = Math.min(min, amount)
      max = Math.max(max, amount)
    }
  }

  if (currency === null) return null

  const first = months[0]
  const last = months[months.length - 1]

  return {
    min,
    max,
    currency,
    months: first === undefined ? '' : first === last || last === undefined ? formatMonth(first) : `${formatMonth(first)} – ${formatMonth(last)}`,
  }
}

