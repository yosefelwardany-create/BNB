import { memo, useMemo, type CSSProperties, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { convertMinor, moneyFromMinor, type DisplayRate } from '@/api/currencies'
import type { CalendarDay } from '@/api/types'
import { formatDay, formatMonth } from '@/lib/datetime'
import { formatMoney, initials } from '@/lib/format'
import type { ManualPriceTarget } from '../pricing/manualPrices'
import { calendarMonthQuery, type CalendarRailListing } from './api'
import { inReach, monthWeeks, monthWindow, type Reach } from './reach'
import { lastNight, staySegments, stayName, wholePrice, type CalendarStay } from './stays'

const NO_DAYS: CalendarDay[] = []
const NO_STAYS: CalendarStay[] = []

/**
 * One month of one listing in the month view.
 *
 * Its shape (the weeks, the dates) is drawn at once, so the stream of months
 * has its full height from the start and nothing jumps as months fill in.
 * What happened on each night (its price, a stay, a block) is asked for only
 * once the month comes near the screen: `load` turns true and the month's
 * nights are fetched, one request per visible window, never a year at a time.
 */
export const MonthSection = memo(function MonthSection({
  month,
  listing,
  reach,
  load,
  weekdays,
  weekStart,
  displayCurrency,
  displayRates,
  showMinStay = false,
  canEdit,
  editingDate,
  sectionRef,
  onNight,
  onStay,
}: {
  month: string
  listing: CalendarRailListing
  reach: Reach
  /** The month is near the screen: its nights are asked for. */
  load: boolean
  weekdays: string[]
  weekStart: number
  displayCurrency: string | null
  displayRates: DisplayRate[]
  /** Each open night shows its minimum stay where one is set (the calendar's gear). */
  showMinStay?: boolean
  /** May change a night's manual price (calendar.update and listings.update). */
  canEdit: boolean
  /** The night of this listing whose price editor is open. */
  editingDate: string | null
  sectionRef: (element: HTMLElement | null) => void
  onNight: (target: ManualPriceTarget, anchor: HTMLElement) => void
  onStay: (stay: CalendarStay, anchor: HTMLElement) => void
}) {
  const nights = monthWindow(month, reach)
  const query = useQuery({ ...calendarMonthQuery(listing.listing_id, nights.from, nights.to), enabled: load })

  const row = query.data?.listings.find((candidate) => candidate.listing_id === listing.listing_id)
  const days = row?.days ?? NO_DAYS
  const byDate = useMemo(() => new Map(days.map((day) => [day.date, day])), [days])

  // The stays on this listing's nights: the engine says which bookings hold
  // each night, which is right for a room of a type as for a whole home.
  const stays = useMemo(() => {
    const held = new Set(days.flatMap((day) => day.reservation_ids))

    return (query.data?.reservations ?? NO_STAYS).filter((stay) => held.has(stay.id))
  }, [days, query.data])

  const weeks = useMemo(() => monthWeeks(month, weekStart), [month, weekStart])
  const segments = useMemo(() => staySegments(weeks, stays), [weeks, stays])
  const currency = row?.currency ?? listing.currency
  const today = reach.today
  const title = formatMonth(month)
  const listingName =
    listing.property_name !== null && listing.property_name !== listing.listing_name
      ? `${listing.property_name} — ${listing.listing_name}`
      : listing.listing_name

  return (
    <section
      ref={sectionRef}
      className="cal-month"
      data-month={month}
      aria-labelledby={`cal-month-${month}`}
      aria-busy={load && query.isLoading}
    >
      <h2 id={`cal-month-${month}`} className="cal-month__title">
        {title}
      </h2>

      {query.error !== null && (
        <p className="cal-month__error small" role="alert">
          {title} could not be loaded: {query.error.message}
        </p>
      )}

      <div role="table" aria-label={`${title}, ${listingName}`} className="cal-month__table">
        <div role="row" className="cal-month__weekdays">
          {weekdays.map((name) => (
            <span role="columnheader" key={name} className="cal-month__weekday">
              {name}
            </span>
          ))}
        </div>

        {weeks.map((week, rowIndex) => {
          const rowSegments = segments[rowIndex] ?? []
          const lanes = rowSegments.reduce((most, segment) => Math.max(most, segment.lane + 1), 0)

          return (
            <div role="row" key={week.find((date) => date !== null) ?? rowIndex} className="cal-month__week" data-lanes={Math.min(lanes, 2)}>
              {week.map((date, column) => {
                if (date === null) {
                  return <div role="cell" key={`blank-${column}`} className="cal-night cal-night--blank" />
                }

                const day = byDate.get(date)
                const here = rowSegments.filter((segment) => segment.start === column && segment.lane < 2)
                const hidden = rowSegments.filter((segment) => segment.lane >= 2 && segment.start <= column && segment.end >= column)

                return (
                  <Night
                    key={date}
                    date={date}
                    day={day}
                    loading={load && query.isLoading}
                    today={today}
                    reach={reach}
                    currency={currency}
                    displayCurrency={displayCurrency}
                    displayRates={displayRates}
                    showMinStay={showMinStay}
                    listing={listing}
                    listingName={listingName}
                    floor={row?.floor ?? null}
                    automatic={row?.automatic_pricing === true}
                    canEdit={canEdit}
                    editing={editingDate === date}
                    occupants={stays.filter((stay) => date >= stay.check_in_date && date < stay.check_out_date)}
                    onNight={onNight}
                  >
                    {here.map((segment) => {
                      const span = segment.end - segment.start + 1
                      const name = stayName(segment.stay)
                      const classes = [
                        'cal-stay',
                        segment.startsHere ? 'cal-stay--starts' : '',
                        segment.endsHere ? 'cal-stay--ends' : '',
                        segment.stay.status === 'tentative' ? 'cal-stay--held' : '',
                        segment.stay.check_out_date <= today ? 'cal-stay--past' : '',
                      ]

                      return (
                        <button
                          key={segment.stay.id}
                          type="button"
                          className={classes.filter(Boolean).join(' ')}
                          style={{ '--span': span, '--lane': segment.lane } as CSSProperties}
                          aria-haspopup="dialog"
                          aria-label={`${name}, ${formatDay(segment.stay.check_in_date)} to ${formatDay(segment.stay.check_out_date)}: open the reservation`}
                          title={`${name} · ${formatDay(segment.stay.check_in_date)} – ${formatDay(lastNight(segment.stay))}, ${segment.stay.nights} night${segment.stay.nights === 1 ? '' : 's'}`}
                          onClick={(event) => onStay(segment.stay, event.currentTarget)}
                        >
                          {segment.labelled && (
                            <>
                              <span className="cal-stay__avatar" aria-hidden="true">
                                {initials(name)}
                              </span>
                              <span className="cal-stay__name">{name}</span>
                            </>
                          )}
                        </button>
                      )
                    })}
                    {hidden.length > 0 && column === hidden[0]!.start && (
                      <span className="cal-stay__more" aria-hidden="true">
                        +{hidden.length}
                      </span>
                    )}
                  </Night>
                )
              })}
            </div>
          )
        })}
      </div>
    </section>
  )
})

/**
 * One night's cell: its date, its price in the chosen currency, and what
 * holds it. A night that can still be sold, by somebody who may price it,
 * is a button that opens the manual price editor; every other night is
 * read-only and says why in its label.
 */
function Night({
  date,
  day,
  loading,
  today,
  reach,
  currency,
  displayCurrency,
  displayRates,
  showMinStay,
  listing,
  listingName,
  floor,
  automatic,
  canEdit,
  editing,
  occupants,
  onNight,
  children,
}: {
  date: string
  day: CalendarDay | undefined
  loading: boolean
  today: string
  reach: Reach
  currency: string
  displayCurrency: string | null
  displayRates: DisplayRate[]
  showMinStay: boolean
  listing: CalendarRailListing
  listingName: string
  floor: number | null
  automatic: boolean
  canEdit: boolean
  editing: boolean
  occupants: CalendarStay[]
  onNight: (target: ManualPriceTarget, anchor: HTMLElement) => void
  children: ReactNode
}) {
  const beyond = !inReach(date, reach)
  const past = day?.past === true || date < today
  const sold = (day?.sold_units ?? 0) > 0
  const blocked = day !== undefined && !sold && (!day.available || day.manually_blocked || day.blocked_units > 0)
  const manual = day?.rate_override !== null && day?.rate_override !== undefined
  const rate = typeof day?.rate === 'number' ? day.rate : null

  const converted =
    displayCurrency !== null && rate !== null && rate > 0 ? convertMinor(rate, currency, displayCurrency, displayRates) : null
  const price = rate === null ? null : converted !== null ? wholePrice(converted.minor, converted.currency) : wholePrice(rate, currency)
  const exact = rate === null ? null : formatMoney(moneyFromMinor(rate, currency))

  // A free night: not gone by, not booked, not closed, and not mid-change.
  const editable = canEdit && !beyond && !past && !sold && !blocked && day !== undefined && day.pending === undefined

  const classes = ['cal-night']
  if (date === today) classes.push('cal-night--today')
  if (beyond) classes.push('cal-night--beyond')
  else if (past) classes.push('cal-night--past')
  if (sold) classes.push('cal-night--sold')
  if (blocked) classes.push('cal-night--blocked')
  if (manual) classes.push('cal-night--manual')
  if (day?.pending !== undefined) classes.push('cal-night--pending')
  if (editing) classes.push('cal-night--editing')

  const night = formatDay(date)
  const label = beyond
    ? `${night}: beyond the calendar’s 12-month reach`
    : [
        night,
        date === today ? 'today' : null,
        occupants.length > 0 ? `booked: ${occupants.map(stayName).join(', ')}` : null,
        blocked ? 'not available' : null,
        loading && day === undefined ? 'loading' : null,
        past
          ? day?.rate_source === 'booked'
            ? `sold at ${exact}`
            : day?.rate_source === 'manual'
              ? `manual price ${exact}`
              : day !== undefined
                ? 'no price kept for this night'
                : null
          : exact !== null
            ? `${exact}${manual ? ', set by hand' : ''}${converted !== null ? `, about ${price} in ${converted.currency}` : ''}`
            : null,
        showMinStay && !past && day !== undefined && day.minimum_nights !== null && day.minimum_nights > 1
          ? `minimum stay ${day.minimum_nights} nights`
          : null,
        past ? 'past night, read-only' : null,
      ]
        .filter(Boolean)
        .join(', ')

  const face = (
    <>
      <span className="cal-night__date" aria-hidden="true">
        {Number(date.slice(8))}
      </span>
      {/* A booked night's bar stands where its price would; a past one
          keeps the price it was sold at above the bar. */}
      {!beyond && (!sold || past) && (
        <span className="cal-night__price" aria-hidden="true">
          {day?.pending === 'clear' ? '…' : price}
          {manual && day?.pending === undefined && <span className="pc-mark pc-mark--override cal-night__mark" />}
        </span>
      )}
      {showMinStay && !beyond && !past && !sold && day !== undefined && day.minimum_nights !== null && day.minimum_nights > 1 && (
        <span className="cal-night__minstay" aria-hidden="true" data-testid="calendar-min-stay">
          {day.minimum_nights}+
        </span>
      )}
    </>
  )

  return (
    <div role="cell" className={classes.join(' ')} data-day={date}>
      {editable ? (
        <button
          type="button"
          className="cal-night__button"
          aria-haspopup="dialog"
          aria-expanded={editing}
          aria-label={
            manual
              ? `Manual price ${exact} on ${night}, ${listingName}: change or remove`
              : `Set a price for ${night}, ${listingName}${exact !== null ? `, now ${exact}` : ''}`
          }
          title={label}
          onClick={(event) =>
            onNight(
              {
                listingId: listing.listing_id,
                listingName,
                date,
                amount: manual ? (day.rate_override as number) : (rate ?? 0),
                currency,
                floor,
                automatic,
                manual,
              },
              event.currentTarget,
            )
          }
        >
          {face}
        </button>
      ) : (
        <div className="cal-night__face" title={label}>
          {face}
          <span className="sr-only">{label}</span>
        </div>
      )}
      {children}
    </div>
  )
}
