import { memo, useCallback, useId, useMemo, useRef, useState, type MouseEvent, type ReactNode } from 'react'
import { UnitColorDot } from '@/components/UnitColorDot'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, Pencil, Plus, Trash2 } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import { CALENDAR_DEFAULT_SPAN, calendarQuery, FRESH } from '@/api/queries'
import {
  approxLabel,
  approxShort,
  convertMinor,
  CURRENCIES_KEY,
  findRate,
  rateBasis,
  useDisplayCurrency,
  type CurrenciesResponse,
  type DisplayRate,
} from '@/api/currencies'
import type { CalendarDay, CalendarResponse, CalendarRow as CalendarListing } from '@/api/types'
import { GridSkeleton, QueryState } from '@/components/QueryState'
import { RecordDialog } from '@/components/RecordDialog'
import { Segmented } from '@/components/Segmented'
import { useRecordDialog } from '@/lib/useRecordDialog'
import type { FieldSpec, RecordValues } from '@/components/RecordDialog'
import { bookingChannelName, channelBadge } from '@/lib/channelBadge'
import { addCalendarDays, dateInTimezone, formatDateRange, toDateInput } from '@/lib/format'
import { useAuth } from '@/lib/auth'
import { usePropertyOptions } from '@/lib/options'
import { useWindowRows } from '@/lib/virtual'
import { formatDay } from '@/lib/datetime'
import { nightLabel } from './pricing/format'
import { ManualPriceButton, ManualPriceEditor } from './pricing/ManualPriceEditor'
import { cachePatch, useManualPrices, type ManualPriceTarget } from './pricing/manualPrices'
import { MonthsView } from './calendar/MonthsView'
import { calendarReach } from './calendar/reach'
import { ViewSwitch } from './calendar/ViewSwitch'
import { useCalendarView } from './calendar/view'
import { DisplayMenu } from './calendar/DisplayMenu'
import { ListingPhoto } from './calendar/ListingPhoto'
import { useCalendarDisplay, type CalendarDisplay } from './calendar/displayOptions'
import { NewBadge } from '@/components/NewBadge'

const NO_LISTINGS: CalendarListing[] = []
const NO_RATES: DisplayRate[] = []

const RANGE_OPTIONS = [
  { days: 14, label: '2 weeks' },
  { days: 30, label: '1 month' },
  { days: 60, label: '2 months' },
]

/**
 * The calendar, in either of its two views: the timeline of every listing
 * (the default) or one listing month by month. The choice is kept in the
 * address and in this browser.
 */
export function CalendarPage() {
  const [view, chooseView] = useCalendarView()
  const viewSwitch = (
    <span className="row">
      <ViewSwitch view={view} onChange={chooseView} />
      <NewBadge feature="calendar-months" />
    </span>
  )

  return view === 'months' ? <MonthsView viewSwitch={viewSwitch} /> : <TimelineCalendar viewSwitch={viewSwitch} />
}

/**
 * The multi-calendar.
 *
 * One row per listing, one cell per night. Every cell's state comes from the
 * availability engine rather than being derived in the browser, so what an
 * operator sees here is exactly what the booking engine will accept.
 */
function TimelineCalendar({ viewSwitch }: { viewSwitch: ReactNode }) {
  const { can, canAny, session } = useAuth()
  const calendarClient = useQueryClient()

  /*
   * Showing prices in another currency.
   *
   * For the screen only. Each listing keeps its own currency, which is what a
   * price is typed in, saved in and sent to channels; a converted figure is
   * drawn in whole units, with the exact amount, the rate and the rate's date
   * in its tooltip, and goes nowhere. The
   * default is each listing's own currency, so nothing changes until somebody
   * picks, and the choice is kept per person in this browser.
   */
  const currencies = useQuery({
    queryKey: CURRENCIES_KEY,
    queryFn: () => api.get<CurrenciesResponse>('currencies'),
    enabled: canAny(['calendar.view', 'organization.view']),
    staleTime: FRESH.reference,
  })
  const accountCurrencies = currencies.data?.data ?? []
  const displayRates = currencies.data?.meta.rates ?? NO_RATES
  const [chosenCurrency, chooseCurrency] = useDisplayCurrency(session?.user.id)

  // What the rows and nights show, from the gear beside the date controls.
  const [display, changeDisplay, resetDisplay] = useCalendarDisplay(session?.user.id)
  // The currencies the switch offers: the account's, less any put away in
  // the gear. A choice no longer offered falls back to each listing's own.
  const switchable = accountCurrencies.filter((currency) => !display.hiddenCurrencies.includes(currency.code))
  const displayCurrency = switchable.some((currency) => currency.code === chosenCurrency) ? chosenCurrency : null

  const { options: blockProperties } = usePropertyOptions()
  const blockDialog = useRecordDialog<never>()

  const blockFields: FieldSpec[] = useMemo(
    () => [
      { name: 'property_id', label: 'Property', type: 'select', options: blockProperties, required: true },
      {
        name: 'kind',
        label: 'Why',
        type: 'select',
        required: true,
        options: [
          { value: 'owner_stay', label: 'Owner staying' },
          { value: 'maintenance', label: 'Maintenance' },
          { value: 'cleaning', label: 'Cleaning' },
          { value: 'renovation', label: 'Renovation' },
          { value: 'hold', label: 'Held' },
          { value: 'manual', label: 'Blocked by hand' },
        ],
      },
      { name: 'start_date', label: 'From', type: 'date', required: true },
      { name: 'end_date', label: 'To', type: 'date', required: true },
      { name: 'title', label: 'Label', type: 'text' },
      { name: 'notes', label: 'Notes', type: 'textarea' },
    ],
    [blockProperties],
  )

  const createBlock = useMutation({
    mutationFn: (values: RecordValues) => api.post('calendar/blocks', values),
    onSuccess: () => {
      blockDialog.close()
      void calendarClient.invalidateQueries({ queryKey: ['calendar'] })
    },
  })

  /*
   * Unblocking. The endpoint has always been there and nothing called it, so
   * blocking dates was a one-way door: the nights stayed shut for good, every
   * booking across them was refused as "already booked or blocked", and there
   * was no way to find out which block was doing it or undo it.
   *
   * Deleted rather than archived, unlike a listing or a reservation. A block is
   * an intention about empty nights — nobody was sold anything, no money moved,
   * nothing points at it. There is no history in it to keep.
   */
  const removeBlock = useMutation({
    mutationFn: (id: string) => api.delete(`calendar/blocks/${id}`),
    onSuccess: () => void calendarClient.invalidateQueries({ queryKey: ['calendar'] }),
  })

  const today = dateInTimezone(new Date(), session?.organization?.timezone ?? 'UTC')
  const [chosenStart, setStart] = useState(today)
  const [span, setSpan] = useState(CALENDAR_DEFAULT_SPAN)

  /*
   * Twelve months back and twelve months ahead, and no further: the server
   * refuses a window beyond either end. The first night shown is kept where
   * the whole window fits, whatever was typed or however far the steps went.
   */
  const reach = useMemo(() => calendarReach(today), [today])
  const lastStart = addCalendarDays(reach.latest, 1 - span)
  const start = /^\d{4}-\d{2}-\d{2}$/.test(chosenStart)
    ? chosenStart < reach.earliest
      ? reach.earliest
      : chosenStart > lastStart
        ? lastStart
        : chosenStart
    : today
  const atEarliest = start <= reach.earliest
  const atLatest = start >= lastStart
  const limitId = useId()
  const backLimit = `The calendar goes back 12 months, to ${formatDay(reach.earliest)}.`
  const aheadLimit = `The calendar goes 12 months ahead, to ${formatDay(reach.latest)}.`

  /*
   * The date under the pointer lights up its whole column. Done with one
   * style rule written straight into the page rather than with state: as
   * state, every cell the pointer crossed redrew the whole grid, a hundred
   * listings by sixty nights, to move one highlight.
   */
  const highlight = useRef<HTMLStyleElement>(null)
  const hovered = useRef<string | null>(null)
  const hoverColumn = (date: string | null) => {
    if (date === hovered.current) return
    hovered.current = date
    if (highlight.current !== null) highlight.current.textContent = date === null ? '' : columnRule(date)
  }
  const pointAt = (event: MouseEvent) => {
    const cell = (event.target as Element).closest('[data-date]')
    hoverColumn(cell?.getAttribute('data-date') ?? null)
  }

  const end = useMemo(() => addCalendarDays(start, span), [start, span])

  const query = useQuery(calendarQuery(start, end))

  const rows = query.data?.listings ?? NO_LISTINGS
  const blocks = query.data?.blocks ?? []

  /*
   * What a night costs and the rules for staying it.
   *
   * The endpoint has always been there and nothing on any screen called it,
   * so a price for one night, a minimum stay, an arrival rule or a stop-sell
   * could only be set through the API. Channex certifies by watching exactly
   * these changes being made in the product.
   *
   * Every field is optional and an empty one is left out of the request, so
   * changing a price cannot quietly clear an arrival rule set last week. The
   * yes/no rules are selects for the same reason: a checkbox has no way to
   * say "leave it as it is".
   */
  const nightsDialog = useRecordDialog<never>()

  const nightsFields: FieldSpec[] = useMemo(() => {
    const rule = (name: string, label: string, hint: string): FieldSpec => ({
      name,
      label,
      type: 'select',
      hint,
      options: [
        { value: 'yes', label: 'Yes' },
        { value: 'no', label: 'No' },
      ],
    })

    return [
      {
        name: 'listing_id',
        label: 'Listing',
        type: 'select',
        required: true,
        options: (query.data?.listings ?? []).map((row) => ({
          value: row.listing_id,
          label: `${row.property_name} — ${row.listing_name}`,
        })),
      },
      { name: 'from', label: 'First night', type: 'date', required: true },
      {
        name: 'to',
        label: 'Last night',
        type: 'date',
        required: true,
        hint: 'Both nights are included. For one night, use the same date twice.',
      },
      {
        name: 'rate_override',
        label: 'Price per night',
        type: 'money',
        hint:
          displayCurrency === null
            ? 'In the listing’s own currency. Empty keeps the price as it is.'
            : `In the listing’s own currency, not ${displayCurrency}, which the calendar only shows. Empty keeps the price as it is.`,
      },
      { name: 'minimum_nights', label: 'Minimum nights', type: 'number', hint: 'For stays arriving on these nights.' },
      { name: 'maximum_nights', label: 'Maximum nights', type: 'number' },
      rule('closed_to_arrival', 'Closed to arrival', 'No stay may start on these nights.'),
      rule('closed_to_departure', 'Closed to departure', 'No stay may end on these nights.'),
      rule('is_blocked', 'Closed to sale (stop sell)', 'Nobody may book these nights, whatever is free.'),
    ]
  }, [query.data, displayCurrency])

  /*
   * A night's manual price, changed or removed on the spot from its cell.
   *
   * The same edit as "Change nights" for one night, through the same
   * endpoint, so the floor, the permissions and the channel push are the
   * calendar's own. The server also wants `listings.update` for it, so the
   * control is only offered with both. The cell changes at once and is put
   * back if the server refuses, with the reason above the grid.
   */
  const canSetManual = can('calendar.update') && can('listings.update')
  const manualPrices = useManualPrices({
    patches: [
      cachePatch<CalendarResponse>(['calendar'], (cached, { target, amount }) => ({
        ...cached,
        listings: cached.listings.map((row) =>
          row.listing_id !== target.listingId
            ? row
            : {
                ...row,
                days: row.days.map((day): CalendarDay => {
                  if (day.date !== target.date) return day
                  // A manual price is what the night is sent; a removed one has
                  // no price until the server says what the rules make it.
                  return amount === null
                    ? { ...day, rate_override: null, pending: 'clear' }
                    : { ...day, rate_override: amount, rate: amount, pending: 'set' }
                }),
              },
        ),
      })),
    ],
    refresh: [['calendar'], ['pricing-property'], ['pricing-draft-preview']],
  })
  const [editingPrice, setEditingPrice] = useState<{ target: ManualPriceTarget; anchor: HTMLElement } | null>(null)
  const editManualPrice = useCallback(
    (target: ManualPriceTarget, anchor: HTMLElement) => setEditingPrice({ target, anchor }),
    [setEditingPrice],
  )

  const changeNights = useMutation({
    mutationFn: (values: RecordValues) => {
      const { listing_id: listingId, ...rest } = values
      const body: Record<string, unknown> = {}

      for (const [key, value] of Object.entries(rest)) {
        if (value === 'yes' || value === 'no') {
          body[key] = value === 'yes'
        } else if (key === 'minimum_nights' || key === 'maximum_nights') {
          body[key] = Number(value)
        } else {
          body[key] = value
        }
      }

      return api.patch(`calendar/listings/${String(listingId)}/days`, body)
    },
    onSuccess: () => {
      nightsDialog.close()
      void calendarClient.invalidateQueries({ queryKey: ['calendar'] })
    },
  })

  // The grid already knows every property's name; the block list only carries an
  // id, and "01m3q8…" is not a thing to ask somebody to recognise.
  const propertyNames = useMemo(
    () => new Map((query.data?.listings ?? []).map((row) => [row.property_id, row.property_name])),
    [query.data],
  )

  const dates = useMemo(() => {
    const list: Date[] = []
    for (let index = 0; index < span; index++) {
      list.push(new Date(`${addCalendarDays(start, index)}T12:00:00Z`))
    }

    return list
  }, [start, span])

  const columns = useMemo<Column[]>(
    () =>
      dates.map((date) => ({
        date,
        key: toDateInput(date),
        weekend: date.getUTCDay() === 0 || date.getUTCDay() === 6,
      })),
    [dates],
  )

  // Only the listings in view are drawn; the rest are spacer height.
  const gridBody = useRef<HTMLTableSectionElement>(null)
  const grid = useWindowRows(gridBody, {
    count: rows.length,
    estimate: 96,
    getKey: useCallback((index: number) => rows[index]?.listing_id ?? index, [rows]),
    overscan: 6,
  })

  /*
   * A booking's guest name, keyed by the dates it covers, so a cell can show who
   * is in the property rather than only that it is sold.
   *
   * Keyed by listing *and* by property. A reservation's listing is nullable — a
   * listing removed outright takes the reference with it — and a row is drawn per
   * listing, so keying on the listing alone meant such a booking matched nothing
   * and its nights were sold with no name on them. The fallback was written and
   * could never fire, which is the kind of dead branch that reads as handled.
   */
  const occupants = useMemo(() => {
    const map = new Map<string, Occupant>()

    for (const reservation of query.data?.reservations ?? []) {
      const cursor = new Date(reservation.check_in_date)
      const until = new Date(reservation.check_out_date)
      const who: Occupant = {
        name: reservation.guest_name ?? reservation.display_reference ?? reservation.confirmation_code,
        channel: reservation.channel,
        channelName: reservation.channel_name ?? null,
      }

      while (cursor < until) {
        const date = toDateInput(cursor)

        if (reservation.listing_id !== null) {
          map.set(`${reservation.listing_id}|${date}`, who)
        }

        // Only as a fallback: a listing's own entry must win where both exist.
        const propertyKey = `property:${reservation.property_id}|${date}`

        if (!map.has(propertyKey)) map.set(propertyKey, who)

        cursor.setUTCDate(cursor.getUTCDate() + 1)
      }
    }

    return map
  }, [query.data])

  // The channels of the bookings on screen, for the legend.
  const channels = useMemo(() => {
    const seen = new Map<string, string>()

    for (const reservation of query.data?.reservations ?? []) {
      if (reservation.channel !== undefined && !seen.has(reservation.channel)) {
        seen.set(reservation.channel, bookingChannelName(reservation.channel, reservation.channel_name))
      }
    }

    return [...seen.entries()]
  }, [query.data])

  return (
    <>
      <div className="page-header">
        <div>
          <h1>Calendar</h1>
          <div className="page-header__subtitle">Availability across every listing on the books</div>
        </div>

        <div className="row wrap">
          {viewSwitch}
          {can('calendar.update') && (
            <>
              <button type="button" className="btn" onClick={nightsDialog.create} disabled={rows.length === 0}>
                <Pencil size={16} aria-hidden /> Change nights
              </button>
              <button type="button" className="btn btn--primary" onClick={blockDialog.create}>
                <Plus size={16} aria-hidden /> Block dates
              </button>
            </>
          )}
        </div>
      </div>

      {nightsDialog.isOpen && (
        <RecordDialog
          title="Change nights"
          description="Price, stay rules and closures for one listing’s nights. Leave a field empty to keep what is there. Channels with pushing turned on hear about it within five minutes."
          fields={nightsFields}
          submitLabel="Save these nights"
          pending={changeNights.isPending}
          error={changeNights.error}
          onSubmit={(values) => changeNights.mutate(values)}
          onClose={nightsDialog.close}
        />
      )}

      {blockDialog.isOpen && (
        <RecordDialog
          title="Block dates"
          description="Dates nobody may book — an owner staying, a repair, a hold. Existing bookings in the range are refused rather than overwritten."
          fields={blockFields}
          submitLabel="Block them"
          pending={createBlock.isPending}
          error={createBlock.error}
          onSubmit={(values) => createBlock.mutate(values)}
          onClose={blockDialog.close}
        />
      )}

      <div className="filters">
        <div className="field">
          <label className="field__label" htmlFor="calendar-start">
            From
          </label>
          <input
            id="calendar-start"
            type="date"
            min={reach.earliest}
            max={lastStart}
            value={start}
            onChange={(event) => setStart(event.target.value)}
          />
        </div>

        <div className="field">
          <label className="field__label" htmlFor="calendar-span">
            Range
          </label>
          <select
            id="calendar-span"
            value={span}
            onChange={(event) => setSpan(Number(event.target.value))}
          >
            {RANGE_OPTIONS.map((option) => (
              <option key={option.days} value={option.days}>
                {option.label}
              </option>
            ))}
          </select>
        </div>

        <button
          type="button"
          className="btn"
          onClick={() => setStart(dateInTimezone(new Date(), session?.organization?.timezone ?? 'UTC'))}
        >
          Today
        </button>

        <div className="row calendar__steps">
          <button
            type="button"
            className="btn btn--sm"
            aria-label="Earlier nights"
            aria-disabled={atEarliest}
            aria-describedby={atEarliest ? `${limitId}-back` : undefined}
            title={atEarliest ? backLimit : 'Earlier nights'}
            onClick={() => !atEarliest && setStart(addCalendarDays(start, -span))}
          >
            <ChevronLeft size={16} aria-hidden />
          </button>
          <button
            type="button"
            className="btn btn--sm"
            aria-label="Later nights"
            aria-disabled={atLatest}
            aria-describedby={atLatest ? `${limitId}-ahead` : undefined}
            title={atLatest ? aheadLimit : 'Later nights'}
            onClick={() => !atLatest && setStart(addCalendarDays(start, span))}
          >
            <ChevronRight size={16} aria-hidden />
          </button>
        </div>

        <DisplayMenu display={display} currencies={accountCurrencies} onChange={changeDisplay} onReset={resetDisplay} />

        {switchable.length > 0 && display.price && (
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

      {(atEarliest || atLatest || start < today) && (
        <div className="small muted mb-3 calendar__reach-notes">
          {atEarliest && <p id={`${limitId}-back`}>{backLimit}</p>}
          {atLatest && <p id={`${limitId}-ahead`}>{aheadLimit}</p>}
          {start < today && (
            <p data-testid="calendar-past-note">
              Nights before today are read-only: they show who stayed, and the price each was sold at or set to
              where one was kept.
            </p>
          )}
        </div>
      )}

      {displayCurrency !== null && display.price && (
        <p className="small muted mb-3" data-testid="calendar-currency-note">
          Prices shown in {displayCurrency}, rounded to whole units, for reading only, at the stored rate and its
          date. Each listing’s own currency is what prices are typed, saved and sent to channels in.
        </p>
      )}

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
          onClose={() => setEditingPrice(null)}
          onSubmit={(amount) => {
            manualPrices.change({ target: editingPrice.target, amount })
            setEditingPrice(null)
          }}
        />
      )}

      <div className="card">
        <QueryState
          isLoading={query.isLoading}
          error={query.error}
          isEmpty={rows.length === 0}
          skeleton={<GridSkeleton rows={6} columns={Math.min(span, 30)} />}
          emptyTitle="Nothing to show a calendar for"
          emptyBody="Add a property and it appears here. A listing does not have to be published — a draft shows too, because bookings can be taken against one by hand."
        >
          <div
            className={`calendar${display.density === 'compact' ? ' calendar--compact' : ''}`}
            onMouseOver={pointAt}
            onMouseLeave={() => hoverColumn(null)}
          >
            <style ref={highlight} />
            <table>
              <thead>
                <tr>
                  <th className="calendar__listing">Listing</th>
                  {columns.map(({ date, key, weekend }) => (
                    <th
                      key={key}
                      data-date={key}
                      className={[
                        'calendar__header',
                        weekend && display.weekends ? 'calendar__day--weekend' : '',
                        key === today ? 'calendar__day--today' : '',
                        key < today ? 'calendar__day--past' : '',
                      ]
                        .filter(Boolean)
                        .join(' ')}
                    >
                      <div>{date.toLocaleDateString('en-GB', { weekday: 'narrow', timeZone: 'UTC' })}</div>
                      <div className="strong">{date.getUTCDate()}</div>
                    </th>
                  ))}
                </tr>
              </thead>

              <tbody ref={gridBody}>
                {grid.before > 0 && <SpacerRow height={grid.before} columns={columns.length + 1} />}
                {grid.rows.map((item) => {
                  const row = rows[item.index]
                  if (row === undefined) return null

                  return (
                    <ListingRow
                      key={item.key}
                      index={item.index}
                      measure={grid.measure}
                      row={row}
                      columns={columns}
                      today={today}
                      occupants={occupants}
                      displayCurrency={displayCurrency}
                      displayRates={displayRates}
                      display={display}
                      onEditManualPrice={canSetManual ? editManualPrice : undefined}
                      editingDate={editingPrice?.target.listingId === row.listing_id ? editingPrice.target.date : null}
                    />
                  )
                })}
                {grid.after > 0 && <SpacerRow height={grid.after} columns={columns.length + 1} />}
              </tbody>
            </table>
          </div>
        </QueryState>
      </div>

      {/*
        * The blocks behind the shut nights, each with a way out.
        *
        * Listed rather than only shaded into the grid because a blocked cell does
        * not say which block shut it, and "the property is already booked or
        * blocked on those dates" is the refusal a person gets when they try to
        * sell across one. Without this, the only cure for a block put in by
        * mistake was to stop using those dates.
        */}
      {blocks.length > 0 && (
        <div className="card mt-3">
          <div className="card__body stack">
            <h2 className="small strong">Blocked dates in this range</h2>

            <table className="data">
              <tbody>
                {blocks.map((block) => (
                  <tr key={block.id}>
                    <td>{propertyNames.get(block.property_id) ?? '—'}</td>
                    <td className="small muted">{block.label}</td>
                    <td className="nowrap small">
                      {formatDateRange(block.start_date, block.end_date)}
                    </td>
                    <td className="numeric small">
                      {block.nights} night{block.nights === 1 ? '' : 's'}
                    </td>
                    <td>
                      {can('calendar.update') && (
                        <button
                          type="button"
                          className="btn btn--sm btn--ghost"
                          disabled={removeBlock.isPending}
                          onClick={() => removeBlock.mutate(block.id)}
                        >
                          <Trash2 size={14} aria-hidden /> Unblock
                        </button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>

            {removeBlock.error !== null && (
              <p className="field__error small" role="alert">
                {removeBlock.error instanceof ApiError
                  ? removeBlock.error.message
                  : 'Those dates could not be unblocked.'}
              </p>
            )}
          </div>
        </div>
      )}

      <div className="row wrap mt-3 small muted">
        <span className="row">
          <span
            className="calendar__day calendar__day--sold"
            style={{ width: 14, height: 14, display: 'inline-block', borderRadius: 3 }}
          />
          Sold
        </span>
        <span className="row">
          <span
            className="calendar__day calendar__day--blocked"
            style={{ width: 14, height: 14, display: 'inline-block', borderRadius: 3 }}
          />
          Blocked
        </span>
        <span className="row">
          <span
            style={{
              width: 14,
              height: 14,
              display: 'inline-block',
              borderRadius: 3,
              boxShadow: 'inset 0 3px 0 var(--rose)',
              border: '1px solid var(--border)',
            }}
          />
          Closed to arrival
        </span>
        <span className="row">
          <span
            className="calendar__day calendar__day--past calendar__legend-swatch"
            style={{ width: 14, height: 14, display: 'inline-block', borderRadius: 3 }}
          />
          Past, read-only
        </span>
        {channels.length > 0 && (
          <ul className="row wrap calendar__channels" aria-label="Booking channels">
            {channels.map(([channel, name]) => (
              <li key={channel} className="row">
                <span className={`calendar__channel calendar__channel--${channelBadge(channel).tone}`} aria-hidden>
                  {channelBadge(channel).letter}
                </span>
                {name}
              </li>
            ))}
          </ul>
        )}
      </div>
    </>
  )
}

/** Who is staying a night, and where they booked it. */
interface Column {
  date: Date
  key: string
  weekend: boolean
}

/**
 * One listing's nights. Drawn again only when its own nights, the dates shown,
 * the bookings or the currency change; not when the pointer moves, and not for
 * the rows scrolled out of view.
 */
const ListingRow = memo(function ListingRow({
  index,
  measure,
  row,
  columns,
  today,
  occupants,
  displayCurrency,
  displayRates,
  display,
  onEditManualPrice,
  editingDate,
}: {
  index: number
  measure: (element: Element | null) => void
  row: CalendarListing
  columns: Column[]
  today: string
  occupants: Map<string, Occupant>
  displayCurrency: string | null
  displayRates: DisplayRate[]
  /** What the person chose to see, from the gear. */
  display: CalendarDisplay
  /** Absent for somebody who may not change the calendar's prices. */
  onEditManualPrice?: (target: ManualPriceTarget, anchor: HTMLElement) => void
  /** The night of this listing whose manual price editor is open. */
  editingDate: string | null
}) {
  const byDate = new Map(row.days.map((day) => [day.date, day]))
  const converting = displayCurrency !== null && displayCurrency !== row.currency
  const rowRate = converting ? findRate(displayRates, row.currency, displayCurrency) : undefined

  return (
    <tr ref={measure} data-index={index}>
      <td className="calendar__listing">
        <div className={display.photo ? 'calendar__listing-head' : undefined}>
          {display.photo && (
            <ListingPhoto
              url={row.photo_url}
              name={row.property_name}
              className="calendar__photo"
              fallbackClassName="calendar__photo calendar__photo--initials"
            />
          )}
          <div className="calendar__listing-names">
            <div className="strong truncate">
              <UnitColorDot propertyId={row.property_id} listingId={row.listing_id} size={8} /> {row.property_name}
            </div>
            <div className="small faint truncate">{row.listing_name}</div>
          </div>
        </div>
        {/* Said plainly: these nights can be booked by hand but
            no guest can reach them. */}
        {row.listing_status !== 'published' && (
          <div className="small faint">not on sale · {row.listing_status}</div>
        )}
        {converting && (
          <div className="small faint" data-testid="calendar-row-currency">
            {rowRate?.known === true
              ? `${row.currency} shown in ${displayCurrency} ${rateBasis(rowRate)}`
              : `No ${row.currency}→${displayCurrency} rate yet: shown in ${row.currency}`}
          </div>
        )}
        {display.occupancy && (
          <>
            <div className="small faint">
              {row.summary.occupancy_rate}% occupied
            </div>
            <div className="occupancy" aria-hidden="true">
              <span style={{ width: `${Math.min(100, row.summary.occupancy_rate)}%` }} />
            </div>
          </>
        )}
      </td>

      {columns.map(({ key, weekend }, position) => {
        const day = byDate.get(key)
        const guestOn = (date: string | undefined) =>
          date === undefined
            ? undefined
            : (occupants.get(`${row.listing_id}|${date}`) ?? occupants.get(`property:${row.property_id}|${date}`))
        const guest = guestOn(key)
        // The name is written once per stay in view, on its first night, so
        // a week-long booking does not repeat it seven times.
        const firstOfStay = guest !== undefined && guestOn(columns[position - 1]?.key) !== guest

        const classes = ['calendar__day']
        // Before today: who stayed and what the night cost, read-only.
        const past = day?.past ?? key < today

        if (weekend && display.weekends) classes.push('calendar__day--weekend')
        if (key === today) classes.push('calendar__day--today')
        if (past) classes.push('calendar__day--past')

        if (day !== undefined) {
          if (day.sold_units > 0) classes.push('calendar__day--sold')
          else if (day.manually_blocked || day.blocked_units > 0) {
            classes.push('calendar__day--blocked')
          }

          if (day.closed_to_arrival) classes.push('calendar__day--closed')
        }

        const converted =
          displayCurrency !== null && typeof day?.rate === 'number' && day.rate > 0
            ? convertMinor(day.rate, row.currency, displayCurrency, displayRates)
            : null

        const label = day === undefined
          ? key
          : [
              key,
              day.available ? 'Available' : 'Not available',
              day.source_available === false ? 'Unavailable (booked or blocked)' : null,
              day.source_synced_at ? `Imported calendar refreshed: ${day.source_synced_at}` : null,
              guest !== undefined
                ? `Guest: ${guest.name}${guest.channel !== undefined ? ` · ${bookingChannelName(guest.channel, guest.channelName)}` : ''}`
                : null,
              day.total_units > 1
                ? `${day.remaining_units} of ${day.total_units} free`
                : null,
              day.minimum_nights !== null ? `Min ${day.minimum_nights} nights` : null,
              day.closed_to_arrival ? 'Closed to arrival' : null,
              past ? pastPriceLabel(day, row.currency) : priceLabel(day, row.currency),
              converted !== null ? approxLabel(converted) : null,
              past ? 'Past night: read-only' : null,
            ]
              .filter(Boolean)
              .join(' · ')

        return (
          <td
            key={key}
            data-date={key}
            className={classes.join(' ')}
            title={label}
          >
            {day !== undefined && day.total_units > 1
              ? day.remaining_units
              : day?.sold_units
                ? guest?.channel !== undefined && display.channel
                  ? (
                    <span className={`calendar__channel calendar__channel--${channelBadge(guest.channel).tone}`}>
                      {channelBadge(guest.channel).letter}
                    </span>
                  )
                  : '●'
                : day?.source_available === false ? '×' : ''}
            {display.guestName && firstOfStay && day?.sold_units ? (
              <span className="calendar__guest" data-testid="calendar-guest">
                {guest.name.split(/\s+/)[0]}
              </span>
            ) : null}
            {display.minStay && day !== undefined && day.minimum_nights !== null && day.minimum_nights > 1 && !past && (
              <span className="calendar__minstay" data-testid="calendar-min-stay">
                {day.minimum_nights}+
              </span>
            )}
            {!display.price ? null : day?.pending === 'clear' ? (
              <span className="calendar__price calendar__price--pending" title="Back to the pricing rules…">…</span>
            ) : typeof day?.rate === 'number' && day.rate_override !== null && day.pending === undefined && onEditManualPrice !== undefined && !past ? (
              // A manual price: the price itself opens its editor.
              <ManualPriceButton
                target={{
                  listingId: row.listing_id,
                  listingName: row.listing_name === row.property_name
                    ? row.listing_name
                    : `${row.property_name} — ${row.listing_name}`,
                  date: key,
                  amount: day.rate_override,
                  currency: row.currency,
                  floor: row.floor ?? null,
                  automatic: row.automatic_pricing === true,
                }}
                open={editingDate === key}
                className={[
                  'calendar__price',
                  'calendar__price--set',
                  'calendar__price-edit',
                  converted !== null ? 'calendar__price--approx' : '',
                ].filter(Boolean).join(' ')}
                onOpen={onEditManualPrice}
              >
                {converted !== null ? approxShort(converted) : shortPrice(day.rate)}
              </ManualPriceButton>
            ) : typeof day?.rate === 'number' && (
              <span
                className={[
                  'calendar__price',
                  day.rate_override !== null ? 'calendar__price--set' : '',
                  day.rate <= 0 ? 'calendar__price--none' : '',
                  converted !== null ? 'calendar__price--approx' : '',
                  day.pending === 'set' ? 'calendar__price--pending' : '',
                ].filter(Boolean).join(' ')}
              >
                {converted !== null ? approxShort(converted) : shortPrice(day.rate)}
              </span>
            )}
          </td>
        )
      })}
    </tr>
  )
})

/** Stands in for the listings scrolled out of view, so the grid keeps its height. */
function SpacerRow({ height, columns }: { height: number; columns: number }) {
  return (
    <tr className="virtual-spacer" aria-hidden="true">
      <td colSpan={columns} style={{ height }} />
    </tr>
  )
}

/** The style rule that lights up one date's column, header and nights. */
function columnRule(date: string): string {
  const cell = `[data-date="${date}"]`

  return (
    `.calendar tbody ${cell}:not(.calendar__day--sold) { background-color: var(--accent-subtle); }\n` +
    `.calendar thead ${cell}:not(.calendar__day--today) { background: var(--accent-soft); }`
  )
}

interface Occupant {
  name: string
  channel?: string
  channelName: string | null
}

/**
 * A night's price as the cell shows it: whole units, with pennies only when a
 * price has them, and no currency, which the row's tooltip carries.
 */
function shortPrice(minor: number): string {
  const units = minor / 100

  return Number.isInteger(units) ? String(units) : units.toFixed(2)
}

/**
 * The price line of a past night's tooltip: what it was sold at or set to,
 * where that was kept, and plainly not, where it was not.
 */
function pastPriceLabel(day: CalendarDay, currency: string): string {
  if (typeof day.rate !== 'number') return 'No price kept for this night'

  const amount = `${(day.rate / 100).toFixed(2)} ${currency}`

  if (day.rate_source === 'booked') return `Sold at ${amount}`
  if (day.rate_source === 'manual') return `Price ${amount}, set by hand`

  return `Price ${amount}`
}

/**
 * The price line of a night's tooltip. A night priced at nothing is said to be
 * one, because a channel refuses it and holds back the whole home's prices.
 */
function priceLabel(day: CalendarDay, currency: string): string | null {
  if (typeof day.rate !== 'number') return null
  if (day.rate <= 0) return 'No price: channels refuse this night'

  return `Price ${(day.rate / 100).toFixed(2)} ${currency}${day.rate_override !== null ? ', set by hand' : ''}`
}
