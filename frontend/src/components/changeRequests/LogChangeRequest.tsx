import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Plus } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import { NewBadge } from '@/components/NewBadge'
import { CHANGE_KINDS, type ChangeKind, type ChangeRequest } from '@/api/changeRequests'
import { toast } from '@/lib/toast'

const DATE_KINDS: ChangeKind[] = ['extension', 'shorter_stay', 'date_change']

/**
 * "Log a change request": what a guest asked for in the thread, written down
 * so it can be decided like any other — an early check-in or a late
 * check-out on a direct booking, one more guest on a Hostex one.
 *
 * Logging changes nothing and sends nothing. The request waits on the card
 * for somebody to accept (where Habitat can change the booking) or mark as
 * handled (where only the channel can).
 */
export function LogChangeRequest({
  reservationId,
  conversationId,
  booking,
}: {
  reservationId: string
  conversationId?: string | null
  /** The booking as it is, to start the dates from. */
  booking?: { check_in: string; check_out: string; guests: number; currency: string } | null
}) {
  const queryClient = useQueryClient()
  const [open, setOpen] = useState(false)
  const [kind, setKind] = useState<ChangeKind>('late_check_out')
  const [checkIn, setCheckIn] = useState(booking?.check_in ?? '')
  const [checkOut, setCheckOut] = useState(booking?.check_out ?? '')
  const [inTime, setInTime] = useState('')
  const [outTime, setOutTime] = useState('')
  const [guests, setGuests] = useState('')
  const [total, setTotal] = useState('')
  const [note, setNote] = useState('')

  const dates = DATE_KINDS.includes(kind)

  const log = useMutation({
    mutationFn: () =>
      api.post<{ data: ChangeRequest }>(`reservations/${reservationId}/alteration-requests`, {
        kind,
        check_in: dates && checkIn !== '' ? checkIn : null,
        check_out: dates && checkOut !== '' ? checkOut : null,
        check_in_time: kind === 'early_check_in' && inTime !== '' ? inTime : null,
        check_out_time: kind === 'late_check_out' && outTime !== '' ? outTime : null,
        guests: guests.trim() !== '' ? Number(guests) : null,
        total: total.trim() !== '' ? total.trim() : null,
        guest_note: note.trim() !== '' ? note.trim() : null,
        conversation_id: conversationId ?? null,
      }),
    onSuccess: () => {
      toast('Change request logged', { body: 'Nothing was changed or sent. Accept or decline it on the card.' })
      setOpen(false)
      setNote('')
      setTotal('')
      setGuests('')
      void queryClient.invalidateQueries({ queryKey: ['alteration-requests', reservationId] })
    },
  })

  if (!open) {
    return (
      <button type="button" className="btn btn--sm" onClick={() => { log.reset(); setOpen(true) }}>
        <Plus size={14} aria-hidden /> Log a change request
        <NewBadge feature="change-requests" />
      </button>
    )
  }

  const currency = booking?.currency ?? ''

  return (
    <form
      className="change-log stack"
      aria-label="Log a change request"
      onSubmit={(event) => {
        event.preventDefault()
        log.mutate()
      }}
    >
      <p className="small faint">
        Write down what the guest asked for. Logging changes nothing and sends nothing; the request then waits to be accepted or declined.
      </p>
      <div className="change-log__grid">
        <div className="field">
          <label className="field__label" htmlFor="change-kind">What they asked for</label>
          <select id="change-kind" value={kind} onChange={(event) => setKind(event.target.value as ChangeKind)}>
            {CHANGE_KINDS.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>
        </div>

        {dates && (
          <>
            <div className="field">
              <label className="field__label" htmlFor="change-check-in">Check in</label>
              <input id="change-check-in" type="date" required value={checkIn} onChange={(event) => setCheckIn(event.target.value)} />
            </div>
            <div className="field">
              <label className="field__label" htmlFor="change-check-out">Check out</label>
              <input id="change-check-out" type="date" required value={checkOut} onChange={(event) => setCheckOut(event.target.value)} />
            </div>
          </>
        )}

        {kind === 'early_check_in' && (
          <div className="field">
            <label className="field__label" htmlFor="change-in-time">Arrival time asked for</label>
            <input id="change-in-time" type="time" required value={inTime} onChange={(event) => setInTime(event.target.value)} />
          </div>
        )}

        {kind === 'late_check_out' && (
          <div className="field">
            <label className="field__label" htmlFor="change-out-time">Departure time asked for</label>
            <input id="change-out-time" type="time" required value={outTime} onChange={(event) => setOutTime(event.target.value)} />
          </div>
        )}

        <div className="field">
          <label className="field__label" htmlFor="change-guests">
            Guests{kind === 'guest_count' ? '' : ' (if it changes)'}
          </label>
          <input
            id="change-guests"
            type="number"
            min={1}
            max={100}
            required={kind === 'guest_count'}
            placeholder={booking != null ? String(booking.guests) : undefined}
            value={guests}
            onChange={(event) => setGuests(event.target.value)}
          />
        </div>

        <div className="field">
          <label className="field__label" htmlFor="change-total">
            New total{currency !== '' ? ` (${currency})` : ''}{kind === 'price' ? '' : ' (if agreed)'}
          </label>
          <input
            id="change-total"
            inputMode="decimal"
            required={kind === 'price'}
            value={total}
            onChange={(event) => setTotal(event.target.value)}
          />
        </div>
      </div>
      <p className="small faint">
        Times are on the property’s clock. Without a new total, a change of nights is estimated at the booked nightly rate and said to be an estimate.
      </p>

      <div className="field">
        <label className="field__label" htmlFor="change-note">The guest’s note</label>
        <textarea id="change-note" rows={2} maxLength={2000} value={note} onChange={(event) => setNote(event.target.value)} />
      </div>

      {log.error !== null && (
        <div className="notice notice--error small" role="alert">
          {log.error instanceof ApiError ? log.error.message : 'The change request could not be logged.'}
        </div>
      )}

      <div className="row">
        <button type="submit" className="btn btn--sm btn--primary" disabled={log.isPending}>
          Log change request
        </button>
        <button type="button" className="btn btn--sm" onClick={() => setOpen(false)}>
          Cancel
        </button>
      </div>
    </form>
  )
}
