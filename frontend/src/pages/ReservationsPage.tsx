import { memo, useCallback, useMemo, useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { HostexReservationDetails } from '@/components/HostexDetails'
import { channelLabel } from '@/lib/channelLabel'
import { Plus } from 'lucide-react'
import { Link } from 'react-router-dom'
import { api } from '@/api/client'
import { reservationsQuery } from '@/api/queries'
import type { Reservation } from '@/api/types'
import { Chip } from '@/components/Chip'
import { AdjustReservation } from '@/components/reservations/AdjustReservation'
import { QueryState, TableSkeleton } from '@/components/QueryState'
import { RecordDialog } from '@/components/RecordDialog'
import { useRecordDialog } from '@/lib/useRecordDialog'
import type { FieldSpec, RecordValues } from '@/components/RecordDialog'
import { Segmented } from '@/components/Segmented'
import { formatDateRange, formatDateTime, formatMoney } from '@/lib/format'
import { useAuth } from '@/lib/auth'
import { useListingOptions } from '@/lib/options'
import { useDebouncedValue } from '@/lib/useDebouncedValue'
import { useWindowRows } from '@/lib/virtual'

const STATUSES = [
  { value: '', label: 'All statuses' },
  { value: 'inquiry,pre_approved,quote', label: 'Enquiries' },
  { value: 'tentative', label: 'Held' },
  { value: 'confirmed', label: 'Confirmed' },
  { value: 'checked_in', label: 'In house' },
  { value: 'checked_out', label: 'Departed' },
  { value: 'cancelled,no_show', label: 'Cancelled' },
]

/** A stay no longer to be moved: gone, never came, or already left. */
const STAYS_OVER = ['cancelled', 'no_show', 'checked_out']

const NONE: Reservation[] = []
const COLUMNS = 9

export function ReservationsPage() {
  const { can } = useAuth()
  const queryClient = useQueryClient()

  const { options: listings } = useListingOptions()
  const dialog = useRecordDialog<never>()

  const fields: FieldSpec[] = useMemo(
    () => [
      {
        name: 'listing_id',
        label: 'Listing',
        type: 'select',
        options: listings,
        required: true,
        hint: 'A booking is against a listing rather than a property. Every property has one, named after it, and a property let more than one way has several.',
        emptyHint: (
          <>
            There is nothing here to book yet. Add a property on{' '}
            <Link to="/properties">Properties</Link> — it gets a listing of its own, which
            then appears in this picker.
          </>
        ),
      },
      { name: 'check_in', label: 'Check in', type: 'date', required: true },
      { name: 'check_out', label: 'Check out', type: 'date', required: true },
      { name: 'adults', label: 'Adults', type: 'number' },
      { name: 'children', label: 'Children', type: 'number' },
      { name: 'guest_first_name', label: 'Guest first name', type: 'text', required: true },
      { name: 'guest_last_name', label: 'Guest last name', type: 'text' },
      { name: 'guest_email', label: 'Guest email', type: 'email' },
      { name: 'guest_phone', label: 'Guest phone', type: 'tel' },
      {
        name: 'source',
        label: 'Booked through',
        type: 'select',
        options: [
          { value: 'direct', label: 'Direct' },
          { value: 'airbnb', label: 'Airbnb' },
          { value: 'booking_com', label: 'Booking.com' },
          { value: 'vrbo', label: 'Vrbo' },
          { value: 'other', label: 'Somewhere else' },
        ],
      },
      /*
       * Recording business that already exists, which is how anybody arriving
       * from another system starts: months of past stays, and guests in the
       * building today. The availability engine refuses an arrival in the past
       * because that rule protects a *sale* — and writing down what already
       * happened is not one. Ticking this waives the lead-time rules and nothing
       * else: a clash with another booking is still refused.
       */
      {
        name: 'records_existing_stay',
        label: 'This stay has already started',
        type: 'checkbox',
        hint: 'Tick to record a booking that is under way or finished. Dates already sold are still refused.',
      },
      /*
       * The status the booking is in, which was not askable at all.
       *
       * Two things it unlocks, both reported from a real migration. A stay that
       * finished is recorded as departed rather than as a confirmed booking that
       * will never arrive; and a booking the guest cancelled can be written down
       * *without* holding the nights, which is how a cancelled stay and the one
       * that replaced it both end up on the record instead of the second being
       * refused as a clash.
       */
      {
        name: 'status',
        label: 'Status',
        type: 'select',
        options: [
          { value: 'confirmed', label: 'Confirmed' },
          { value: 'checked_in', label: 'In house' },
          { value: 'checked_out', label: 'Departed' },
          { value: 'tentative', label: 'Held' },
          { value: 'inquiry', label: 'Enquiry' },
          { value: 'pre_approved', label: 'Pre-approved' },
          { value: 'quote', label: 'Quote' },
          { value: 'cancelled', label: 'Cancelled' },
          { value: 'no_show', label: 'No show' },
        ],
        hint: 'Confirmed unless you say otherwise. Cancelled, no-show, enquiry, pre-approved and quote hold no nights, so they never clash with another booking.',
      },
      {
        name: 'external_confirmation_code',
        label: 'Channel’s confirmation code',
        type: 'text',
        placeholder: 'HMX5F8DWAE',
        hint: 'What Airbnb or Booking.com calls this reservation. Searchable, and what a payout query is settled with.',
      },
      {
        name: 'booked_at',
        label: 'Booked on',
        type: 'date',
        hint: 'When the guest actually booked. Left empty this is today, which makes lead-time figures wrong for anything entered after the fact.',
      },
      {
        name: 'guest_notes',
        label: 'What the guest said',
        type: 'textarea',
        hint: 'Their own words — requests, arrival time. Kept apart from your notes because a guest may be shown this and never the internal ones.',
      },
      {
        name: 'internal_notes',
        label: 'Internal notes',
        type: 'textarea',
        hint: 'Yours. Payout amounts, what the channel collected, anything the guest must not read.',
      },
    ],
    [listings],
  )

  const create = useMutation({
    mutationFn: (values: RecordValues) =>
      api.post('reservations', {
        listing_id: values.listing_id,
        check_in: values.check_in,
        check_out: values.check_out,
        adults: values.adults ?? 1,
        children: values.children,
        source: values.source,
        status: values.status,
        external_confirmation_code: values.external_confirmation_code,
        guest_notes: values.guest_notes,
        internal_notes: values.internal_notes,
        records_existing_stay: values.records_existing_stay === true,
        booked_at: values.booked_at,
        // The API takes the guest nested, so the flat form is folded back here
        // rather than asking a person to think about the shape of a payload.
        guest: {
          first_name: values.guest_first_name,
          last_name: values.guest_last_name,
          email: values.guest_email,
          phone: values.guest_phone,
        },
      }),
    onSuccess: () => {
      dialog.close()
      void queryClient.invalidateQueries({ queryKey: ['reservations'] })
    },
  })

  // Moving a stay: new dates, re-checked against the calendar and re-priced
  // by the server, and sent on to every connected channel.
  const datesDialog = useRecordDialog<Reservation>()
  const dateFields = useMemo<FieldSpec[]>(
    () => [
      { name: 'check_in', label: 'Check in', type: 'date', required: true },
      { name: 'check_out', label: 'Check out', type: 'date', required: true },
    ],
    [],
  )
  const moveStay = useMutation({
    mutationFn: ({ reservation, values }: { reservation: Reservation; values: RecordValues }) =>
      // Both dates, always: the dialog sends only what was changed, and a
      // check-out on its own would be checked against no check-in.
      api.patch(`reservations/${reservation.id}`, {
        check_in: values.check_in ?? reservation.stay.check_in_date,
        check_out: values.check_out ?? reservation.stay.check_out_date,
      }),
    onSuccess: () => {
      datesDialog.close()
      void queryClient.invalidateQueries({ queryKey: ['reservations'] })
      void queryClient.invalidateQueries({ queryKey: ['calendar'] })
    },
  })

  // "Adjust reservation": the booked rate, a new price, and what to send.
  const [adjusting, setAdjusting] = useState<string | null>(null)

  const [search, setSearch] = useState('')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)

  // Asked for once typing pauses, not once per keystroke.
  const term = useDebouncedValue(search.trim())
  const query = useQuery(reservationsQuery({ search: term, status, page }))

  const reservations = query.data?.data ?? NONE
  const meta = query.data?.meta

  // Handed to every row, so they stay the same functions while typing in the
  // search box: a row redraws when its booking changes, not on a keystroke.
  const { edit: editDates } = datesDialog
  const resetMove = moveStay.reset
  const changeDates = useCallback(
    (reservation: Reservation) => {
      resetMove()
      editDates(reservation)
    },
    [resetMove, editDates],
  )

  const tableBody = useRef<HTMLTableSectionElement>(null)
  const table = useWindowRows(tableBody, {
    count: reservations.length,
    estimate: 88,
    getKey: useCallback((index: number) => reservations[index]?.id ?? index, [reservations]),
  })

  return (
    <>
      <div className="page-header">
        <div>
          <h1>Reservations</h1>
          <div className="page-header__subtitle">
            {meta ? `${meta.total} booking(s)` : 'Loading…'}
          </div>
        </div>

        {can('reservations.create') && (
          <button type="button" className="btn btn--primary" onClick={dialog.create}>
            <Plus size={16} aria-hidden /> New booking
          </button>
        )}
      </div>

      {dialog.isOpen && (
        <RecordDialog
          title="New booking"
          description="A booking taken somewhere this platform is not connected to. The dates are checked against the calendar, so a clash is refused rather than double-sold."
          fields={fields}
          submitLabel="Create booking"
          pending={create.isPending}
          error={create.error}
          onSubmit={(values) => create.mutate(values)}
          onClose={dialog.close}
        />
      )}

      {datesDialog.isOpen && datesDialog.editing && (
        <RecordDialog
          title="Change dates"
          description="Move the stay or change its length. The new dates are checked against the calendar and the stay is re-priced; channels are told the nights it left and the nights it now takes."
          fields={dateFields}
          initial={{ check_in: datesDialog.editing.stay.check_in_date, check_out: datesDialog.editing.stay.check_out_date }}
          submitLabel="Save new dates"
          pending={moveStay.isPending}
          error={moveStay.error}
          onSubmit={(values) => datesDialog.editing && moveStay.mutate({ reservation: datesDialog.editing, values })}
          onClose={datesDialog.close}
        />
      )}

      {adjusting !== null && <AdjustReservation reservationId={adjusting} onClose={() => setAdjusting(null)} />}

      <div className="filters">
        <div className="field">
          <label className="field__label" htmlFor="search">
            Search
          </label>
          <input
            id="search"
            type="search"
            placeholder="Code, guest name or email"
            value={search}
            onChange={(event) => {
              setSearch(event.target.value)
              setPage(1)
            }}
          />
        </div>

        <div className="field">
          <span className="field__label">Status</span>
          <Segmented
            label="Status"
            value={status}
            onChange={(next) => {
              setStatus(next)
              setPage(1)
            }}
            options={STATUSES}
          />
        </div>
      </div>

      <div className="card">
        <QueryState
          isLoading={query.isLoading}
          error={query.error}
          isEmpty={reservations.length === 0}
          skeleton={<TableSkeleton rows={8} columns={COLUMNS} />}
          emptyTitle="No reservations match"
          emptyBody="Try widening the filters."
        >
          <div className="table-wrap">
            <table className="data data--virtual">
              <thead>
                <tr>
                  <th>Reference</th>
                  <th>Guest</th>
                  <th>Stay</th>
                  <th className="numeric">Nights</th>
                  <th className="numeric">Guests</th>
                  <th>Source</th>
                  <th>Status</th>
                  <th className="numeric">Total</th>
                  <th className="numeric">Owed</th>
                </tr>
              </thead>
              <tbody ref={tableBody}>
                {table.before > 0 && <SpacerRow height={table.before} />}
                {table.rows.map((row) => {
                  const reservation = reservations[row.index]
                  if (reservation === undefined) return null

                  return (
                    <ReservationRow
                      key={row.key}
                      index={row.index}
                      measure={table.measure}
                      reservation={reservation}
                      canUpdate={can('reservations.update')}
                      canView={can('reservations.view')}
                      onChangeDates={changeDates}
                      onAdjust={setAdjusting}
                    />
                  )
                })}
                {table.after > 0 && <SpacerRow height={table.after} />}
              </tbody>
            </table>
          </div>
        </QueryState>

        {meta !== undefined && meta.last_page > 1 && (
          <div className="card__footer row row--between">
            <span className="small muted">
              Page {meta.current_page} of {meta.last_page}
            </span>
            <div className="row">
              <button
                type="button"
                className="btn btn--sm"
                disabled={meta.current_page <= 1}
                onClick={() => setPage((current) => current - 1)}
              >
                Previous
              </button>
              <button
                type="button"
                className="btn btn--sm"
                disabled={meta.current_page >= meta.last_page}
                onClick={() => setPage((current) => current + 1)}
              >
                Next
              </button>
            </div>
          </div>
        )}
      </div>
    </>
  )
}

/**
 * One booking's row. Drawn again only when the booking itself, or what the
 * person may do with it, changes.
 */
const ReservationRow = memo(function ReservationRow({
  index,
  measure,
  reservation,
  canUpdate,
  canView,
  onChangeDates,
  onAdjust,
}: {
  index: number
  measure: (element: Element | null) => void
  reservation: Reservation
  canUpdate: boolean
  canView: boolean
  onChangeDates: (reservation: Reservation) => void
  onAdjust: (id: string) => void
}) {
  return (
    <tr ref={measure} data-index={index}>
      <td><div className="mono">{reservation.display_reference ?? reservation.external_confirmation_code ?? reservation.confirmation_code}</div><div className="small faint">{reservation.reference_label ?? 'Internal reference'}</div>{reservation.hostex && <HostexReservationDetails source={reservation.hostex} />}</td>
      <td className="truncate" style={{ maxWidth: 180 }}>
        {reservation.guest?.display_name ?? '—'}
      </td>
      <td className="nowrap">
        {formatDateRange(reservation.stay.check_in_date, reservation.stay.check_out_date)}
        {canUpdate && !STAYS_OVER.includes(reservation.status ?? '') && (
          <div>
            <button
              type="button"
              className="btn btn--ghost btn--sm"
              aria-label={`Change dates for ${reservation.guest?.display_name ?? reservation.confirmation_code}`}
              onClick={() => onChangeDates(reservation)}
            >
              Change dates
            </button>
          </div>
        )}
        {canView && (
          <div>
            <button
              type="button"
              className="btn btn--ghost btn--sm"
              aria-label={`Adjust reservation for ${reservation.guest?.display_name ?? reservation.confirmation_code}`}
              onClick={() => onAdjust(reservation.id)}
            >
              Adjust reservation
            </button>
          </div>
        )}
      </td>
      <td className="numeric">{reservation.stay.nights}</td>
      <td className="numeric">{reservation.guests.total ?? 'Unavailable'}</td>
      <td className="small muted">{channelLabel(reservation.booking_channel ?? reservation.hostex?.channel_type ?? reservation.source)}</td>
      <td>
        <Chip label={reservation.status_label} colour={reservation.status_colour} />
        {reservation.website_request?.status === 'requested' && reservation.status === 'tentative' && (
          <WebsiteRequest reservation={reservation} canAnswer={canUpdate} />
        )}
        {reservation.website_request?.refund_on_store && (
          <RefundOnStore refund={reservation.website_request.refund_on_store} />
        )}
      </td>
      <td className="numeric">{formatMoney(reservation.financials.grand_total)}{reservation.hostex && <div className="small faint">Stay rate · includes commission</div>}</td>
      <td className="numeric">
        {reservation.financials.balance_due == null ? <span className="faint">Unavailable</span> : reservation.financials.balance_due.amount > 0 ? (
          <span className="strong">{formatMoney(reservation.financials.balance_due)}</span>
        ) : (
          <span className="faint">Paid</span>
        )}
      </td>
    </tr>
  )
})

/** Stands in for the rows scrolled out of view, so the table keeps its height. */
function SpacerRow({ height }: { height: number }) {
  return (
    <tr className="virtual-spacer" aria-hidden="true">
      <td colSpan={COLUMNS} style={{ height }} />
    </tr>
  )
}

/**
 * A booking paid on the client's own Shopify store, since cancelled: only
 * the store can give the money back, so staff are told what to refund there.
 */
function RefundOnStore({ refund }: { refund: NonNullable<NonNullable<Reservation['website_request']>['refund_on_store']> }) {
  return (
    <div className="small" style={{ marginTop: 6 }}>
      <div className="strong">Refund on Shopify: {formatMoney(refund.amount)} due under the cancellation policy</div>
      {refund.order_url ? (
        <a href={refund.order_url} target="_blank" rel="noreferrer" aria-label={`Open order ${refund.order_name} in Shopify`}>
          Order {refund.order_name}
        </a>
      ) : (
        <div className="faint">Order {refund.order_name}</div>
      )}
    </div>
  )
}

/**
 * A request to book from a booking website, waiting for the host. Accepting
 * takes the money the guest's card was authorised for; declining lets it go
 * and reopens the nights, so it is asked twice.
 */
function WebsiteRequest({ reservation, canAnswer }: { reservation: Reservation; canAnswer: boolean }) {
  const queryClient = useQueryClient()
  const [declining, setDeclining] = useState(false)
  const [reason, setReason] = useState('')
  const guest = reservation.guest?.display_name ?? reservation.confirmation_code

  const answer = useMutation({
    mutationFn: (decision: 'accept' | 'decline') =>
      api.post(
        `reservations/${reservation.id}/website-request/${decision}`,
        decision === 'decline' && reason.trim() !== '' ? { reason: reason.trim() } : {},
      ),
    onSuccess: () => {
      setDeclining(false)
      void queryClient.invalidateQueries({ queryKey: ['reservations'] })
    },
  })

  return (
    <div className="small" style={{ marginTop: 6 }}>
      <div className="strong">Website request</div>
      {reservation.website_request?.answer_by && (
        <div className="faint">Answer by {formatDateTime(reservation.website_request.answer_by)}</div>
      )}

      {canAnswer && !declining && (
        <div className="row" style={{ marginTop: 6 }}>
          <button
            type="button"
            className="btn btn--sm btn--primary"
            aria-label={`Accept request from ${guest}`}
            disabled={answer.isPending}
            onClick={() => answer.mutate('accept')}
          >
            Accept
          </button>
          <button
            type="button"
            className="btn btn--sm"
            aria-label={`Decline request from ${guest}`}
            disabled={answer.isPending}
            onClick={() => setDeclining(true)}
          >
            Decline
          </button>
        </div>
      )}

      {canAnswer && declining && (
        <div style={{ marginTop: 6 }}>
          <label className="field__label" htmlFor={`decline-${reservation.id}`}>
            Reason for the guest (optional)
          </label>
          <input
            id={`decline-${reservation.id}`}
            value={reason}
            maxLength={255}
            onChange={(event) => setReason(event.target.value)}
          />
          <div className="row" style={{ marginTop: 6 }}>
            <button
              type="button"
              className="btn btn--sm btn--danger"
              disabled={answer.isPending}
              onClick={() => answer.mutate('decline')}
            >
              Yes, decline
            </button>
            <button type="button" className="btn btn--sm" onClick={() => setDeclining(false)}>
              Keep it
            </button>
          </div>
        </div>
      )}

      {answer.isError && (
        <div className="small" role="alert" style={{ color: 'var(--rose)' }}>
          {answer.error instanceof Error ? answer.error.message : 'That did not go through.'}
        </div>
      )}
    </div>
  )
}
