import { useEffect, useMemo, useState } from 'react'
import { createPortal } from 'react-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Copy, ExternalLink, X } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type {
  AdjustmentOverview,
  AdjustmentStatus,
  ReservationAdjustment,
  ReservationHistory,
} from '@/api/types'
import { Chip } from '@/components/Chip'
import { QueryState } from '@/components/QueryState'
import { Segmented } from '@/components/Segmented'
import { AlterationRequests } from '@/components/reservations/AlterationRequests'
import { signedDifference, stayText, workOutPrice, type PriceMode } from '@/lib/adjustment'
import { useAuth } from '@/lib/auth'
import { formatMoment } from '@/lib/datetime'
import { formatMoney } from '@/lib/format'
import { toast } from '@/lib/toast'

const MODES: { value: PriceMode; label: string }[] = [
  { value: 'kept_rate', label: 'Keep the booked rate' },
  { value: 'total', label: 'New total' },
  { value: 'nightly_rate', label: 'New nightly rate' },
]

const STATUS_COLOURS: Record<AdjustmentStatus, string> = {
  draft: 'slate',
  proposed: 'sky',
  guest_notified: 'indigo',
  accepted: 'emerald',
  declined: 'rose',
  cancelled: 'zinc',
}

/**
 * "Adjust reservation": the booked nightly rate and how it was worked out,
 * a new price as staff pick dates, guests or a price, the adjustments saved,
 * and the booking's history.
 *
 * Channex has no way for a host to place a change on Airbnb, so nothing here
 * does: "Request change on Airbnb" copies the numbers and opens the booking
 * on Airbnb, where the host sends the change request and Airbnb sends it to
 * the guest. The courteous message telling the guest it is coming goes only
 * once a person has read it, edited it if they like, and confirmed.
 */
export function AdjustReservation({ reservationId, onClose }: { reservationId: string; onClose: () => void }) {
  const { can } = useAuth()
  const queryClient = useQueryClient()
  const canEdit = can('reservations.update')
  const canMessage = canEdit && can('messages.send')

  const overview = useQuery({
    queryKey: ['reservation-adjustments', reservationId],
    queryFn: () => api.get<{ data: AdjustmentOverview }>(`reservations/${reservationId}/adjustments`),
  })

  const history = useQuery({
    queryKey: ['reservation-history', reservationId],
    queryFn: () => api.get<ReservationHistory>(`reservations/${reservationId}/revisions`),
  })

  const data = overview.data?.data

  // The form starts from the booking as it is, until somebody changes a field.
  const [checkInInput, setCheckIn] = useState<string | null>(null)
  const [checkOutInput, setCheckOut] = useState<string | null>(null)
  const [guestsInput, setGuests] = useState<string | null>(null)
  const checkIn = checkInInput ?? data?.reservation.check_in ?? ''
  const checkOut = checkOutInput ?? data?.reservation.check_out ?? ''
  const guests = guestsInput ?? (data === undefined ? '' : String(data.reservation.guests))
  const [mode, setMode] = useState<PriceMode>('kept_rate')
  const [amount, setAmount] = useState('')
  const [note, setNote] = useState('')
  const [telling, setTelling] = useState<{ adjustment: ReservationAdjustment; body: string } | null>(null)

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape' && telling === null) onClose()
    }
    window.addEventListener('keydown', onKey)

    return () => window.removeEventListener('keydown', onKey)
  }, [onClose, telling])

  const worked = useMemo(
    () => (data === undefined ? null : workOutPrice(data.booked, { checkIn, checkOut, mode, amount })),
    [data, checkIn, checkOut, mode, amount],
  )

  function refresh() {
    void queryClient.invalidateQueries({ queryKey: ['reservation-adjustments', reservationId] })
    void queryClient.invalidateQueries({ queryKey: ['reservation-history', reservationId] })
  }

  const save = useMutation({
    mutationFn: (status: 'draft' | 'proposed') =>
      api.post<{ data: ReservationAdjustment }>(`reservations/${reservationId}/adjustments`, {
        check_in: checkIn,
        check_out: checkOut,
        guests: guests === '' ? null : Number(guests),
        total: mode === 'total' ? amount : null,
        nightly_rate: mode === 'nightly_rate' ? amount : null,
        note: note === '' ? null : note,
        status,
      }),
    onSuccess: (_saved, status) => {
      toast(status === 'draft' ? 'Saved as a draft' : 'Saved as proposed', { body: 'Nothing was sent to the guest.' })
      setNote('')
      refresh()
    },
  })

  const setStatus = useMutation({
    mutationFn: ({ adjustment, status }: { adjustment: ReservationAdjustment; status: AdjustmentStatus }) =>
      api.patch<{ data: ReservationAdjustment }>(`reservations/${reservationId}/adjustments/${adjustment.id}`, { status }),
    onSuccess: refresh,
    onError: (error) => toast(error instanceof ApiError ? error.message : 'The adjustment could not be updated.', { tone: 'error' }),
  })

  const notify = useMutation({
    mutationFn: ({ adjustment, body }: { adjustment: ReservationAdjustment; body: string }) =>
      api.post<{ data: ReservationAdjustment }>(`reservations/${reservationId}/adjustments/${adjustment.id}/notify`, {
        body,
        confirm: true,
      }),
    onSuccess: () => {
      setTelling(null)
      toast('Message posted to the guest', { body: 'Send the change request on Airbnb if you have not yet.' })
      refresh()
    },
    onError: (error) => {
      toast(error instanceof ApiError ? error.message : 'The message could not be posted.', { tone: 'error' })
      refresh()
    },
  })

  async function copy(text: string): Promise<boolean> {
    try {
      await navigator.clipboard.writeText(text)
      return true
    } catch {
      // Refused outside a secure context; the numbers are on screen to copy by hand.
      return false
    }
  }

  async function copyNumbers(adjustment: ReservationAdjustment) {
    const copied = await copy(adjustment.copy_text)
    toast(copied ? 'Numbers copied' : 'Could not copy', {
      body: copied ? 'Paste them into the change request.' : 'Select the numbers on screen and copy them by hand.',
      tone: copied ? undefined : 'error',
    })
  }

  /**
   * One click: the booking opens on Airbnb, the numbers are on the
   * clipboard, and the message to the guest is put in front of the person to
   * read and confirm. Nothing is sent by the click itself.
   */
  async function requestOnAirbnb(adjustment: ReservationAdjustment) {
    if (data?.channel.airbnb_url) window.open(data.channel.airbnb_url, '_blank', 'noopener,noreferrer')
    const copied = await copy(adjustment.copy_text)

    if (data?.channel.can_message_guest && canMessage && adjustment.courtesy_message !== null) {
      notify.reset()
      setTelling({ adjustment, body: adjustment.courtesy_message })
    } else {
      toast(copied ? 'Numbers copied' : 'Could not copy the numbers', {
        body: 'Send the change request on Airbnb. Airbnb sends it to the guest.',
      })
    }
  }

  const priceInvalid = worked === null || !worked.ok

  return createPortal(
    <div className="dialog-backdrop" role="presentation" onClick={onClose}>
      <div
        className="dialog dialog--wide adjust"
        role="dialog"
        aria-modal="true"
        aria-label="Adjust reservation"
        onClick={(event) => event.stopPropagation()}
      >
        <header className="dialog__header row row--between">
          <div>
            <h2>Adjust reservation</h2>
            {data !== undefined && (
              <p className="small muted">
                {[data.reservation.reference, data.reservation.guest_name, stayText({
                  check_in: data.reservation.check_in,
                  check_out: data.reservation.check_out,
                  nights: data.booked.nights,
                  guests: data.reservation.guests,
                  total: null,
                  nightly_rate: null,
                })]
                  .filter(Boolean)
                  .join(' · ')}
              </p>
            )}
          </div>
          <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close">
            <X size={16} aria-hidden />
          </button>
        </header>

        <div className="dialog__body stack">
          <QueryState isLoading={overview.isLoading} error={overview.error}>
            {data !== undefined && (
              <>
                <div className={`notice ${data.channel.supported ? 'notice--info' : 'notice--warning'}`} role="note">
                  <div>
                    <div>{data.channel.notice}</div>
                    {data.channel.airbnb_url_missing !== null && <div className="small">{data.channel.airbnb_url_missing}</div>}
                    {data.channel.supported && !data.channel.can_message_guest && data.channel.message_unsupported_reason !== null && (
                      <div className="small">{data.channel.message_unsupported_reason}</div>
                    )}
                  </div>
                </div>

                <section className="adjust__section" aria-label="Booked rate">
                  <h3>Booked</h3>
                  <dl className="adjust__facts">
                    <dt>Nightly rate</dt>
                    <dd className="strong">{data.booked.nightly_rate === null ? 'Not known' : formatMoney(data.booked.nightly_rate)}</dd>
                    <dt>How it is worked out</dt>
                    <dd className="mono">{data.booked.formula}</dd>
                    <dt>Total</dt>
                    <dd>{formatMoney(data.booked.total)}</dd>
                    <dt>Airbnb payout</dt>
                    <dd>
                      {data.booked.payout === null ? (
                        <span className="faint">No payout is stored for this booking.</span>
                      ) : (
                        <>
                          {formatMoney(data.booked.payout)}
                          {data.booked.payout_basis !== null && <div className="small faint">{data.booked.payout_basis}</div>}
                        </>
                      )}
                    </dd>
                  </dl>
                </section>

                <AlterationRequests
                  reservationId={reservationId}
                  variant="full"
                  booking={{
                    check_in: data.reservation.check_in,
                    check_out: data.reservation.check_out,
                    guests: data.reservation.guests,
                    currency: data.booked.currency,
                  }}
                />

                {canEdit && data.reservation.can_adjust && (
                  <section className="adjust__section" aria-label="New dates, guests or price">
                    <h3>New dates, guests or price</h3>
                    <div className="adjust__form">
                      <div className="field">
                        <label className="field__label" htmlFor="adjust-check-in">Check in</label>
                        <input id="adjust-check-in" type="date" value={checkIn} onChange={(event) => setCheckIn(event.target.value)} />
                      </div>
                      <div className="field">
                        <label className="field__label" htmlFor="adjust-check-out">Check out</label>
                        <input id="adjust-check-out" type="date" value={checkOut} onChange={(event) => setCheckOut(event.target.value)} />
                      </div>
                      <div className="field">
                        <label className="field__label" htmlFor="adjust-guests">Guests</label>
                        <input id="adjust-guests" type="number" min={1} max={100} value={guests} onChange={(event) => setGuests(event.target.value)} />
                      </div>
                    </div>
                    <div className="field">
                      <span className="field__label">Price</span>
                      <Segmented label="Price" value={mode} options={MODES} onChange={setMode} />
                    </div>
                    {mode !== 'kept_rate' && (
                      <div className="field">
                        <label className="field__label" htmlFor="adjust-amount">
                          {mode === 'total' ? `New total (${data.booked.currency})` : `New nightly rate (${data.booked.currency})`}
                        </label>
                        <input
                          id="adjust-amount"
                          inputMode="decimal"
                          value={amount}
                          placeholder={mode === 'total' ? data.booked.total?.formatted : data.booked.nightly_rate?.formatted}
                          onChange={(event) => setAmount(event.target.value)}
                        />
                      </div>
                    )}

                    <div className="adjust__result" aria-live="polite" aria-label="New price">
                      {worked !== null && worked.ok ? (
                        <dl className="adjust__facts">
                          <dt>Nights</dt>
                          <dd>{worked.nights}</dd>
                          <dt>New total</dt>
                          <dd className="strong">{formatMoney(worked.total)}</dd>
                          <dt>Difference</dt>
                          <dd>{signedDifference(worked.difference, formatMoney)}</dd>
                          <dt>New nightly rate</dt>
                          <dd>{formatMoney(worked.nightlyRate)}</dd>
                          <dt>Working</dt>
                          <dd className="mono">{worked.formula}</dd>
                        </dl>
                      ) : (
                        <div className="small faint">{worked?.ok === false ? worked.error : ''}</div>
                      )}
                    </div>

                    <div className="field">
                      <label className="field__label" htmlFor="adjust-note">Note for the team</label>
                      <textarea id="adjust-note" rows={2} value={note} onChange={(event) => setNote(event.target.value)} />
                    </div>

                    {save.error !== null && (
                      <div className="notice notice--error" role="alert">
                        {save.error instanceof ApiError ? save.error.message : 'The adjustment could not be saved.'}
                      </div>
                    )}

                    <div className="row">
                      <button type="button" className="btn btn--primary" disabled={priceInvalid || save.isPending} onClick={() => save.mutate('proposed')}>
                        Save as proposed
                      </button>
                      <button type="button" className="btn" disabled={priceInvalid || save.isPending} onClick={() => save.mutate('draft')}>
                        Save as draft
                      </button>
                    </div>
                    <p className="small faint">Saving sends nothing. The server works the price out again and keeps its figures.</p>
                  </section>
                )}

                {canEdit && !data.reservation.can_adjust && (
                  <p className="small faint">This booking is cancelled or only an enquiry, so it cannot be adjusted.</p>
                )}

                <section className="adjust__section" aria-label="Adjustments">
                  <h3>Adjustments</h3>
                  {data.adjustments.length === 0 ? (
                    <p className="small faint">None yet.</p>
                  ) : (
                    <ul className="adjust__list">
                      {data.adjustments.map((adjustment) => (
                        <li key={adjustment.id} className="adjust__item" aria-label={`Adjustment: ${adjustment.status_label}`}>
                          <div className="row row--between wrap">
                            <Chip label={adjustment.status_label} colour={STATUS_COLOURS[adjustment.status]} />
                            <span className="small faint">
                              {adjustment.created_by ?? 'Somebody'} · {formatMoment(adjustment.created_at)}
                            </span>
                          </div>
                          <div className="small">
                            <span className="faint">From</span> {stayText(adjustment.before)}
                          </div>
                          <div className="small">
                            <span className="faint">To</span> <span className="strong">{stayText(adjustment.proposed)}</span>
                          </div>
                          <div className="small">
                            {signedDifference(adjustment.difference, formatMoney)} · nightly rate {formatMoney(adjustment.proposed.nightly_rate)}
                            {adjustment.formula !== null && <span className="mono faint"> · {adjustment.formula}</span>}
                          </div>
                          {adjustment.note !== null && <div className="small muted">{adjustment.note}</div>}
                          {adjustment.notified_at !== null && (
                            <div className="small faint">
                              Guest told {formatMoment(adjustment.notified_at)}
                              {adjustment.notified_by !== null && ` by ${adjustment.notified_by}`}
                            </div>
                          )}
                          {adjustment.last_error !== null && adjustment.is_open && (
                            <div className="notice notice--error small" role="alert">
                              The last message could not be posted: {adjustment.last_error}
                            </div>
                          )}

                          <div className="row wrap">
                            {adjustment.is_open && data.channel.supported && (
                              <button type="button" className="btn btn--sm btn--primary" onClick={() => void requestOnAirbnb(adjustment)}>
                                <ExternalLink size={14} aria-hidden /> Request change on Airbnb
                              </button>
                            )}
                            <button type="button" className="btn btn--sm" onClick={() => void copyNumbers(adjustment)}>
                              <Copy size={14} aria-hidden /> Copy numbers
                            </button>
                            {['draft', 'proposed'].includes(adjustment.status) && data.channel.can_message_guest && canMessage && adjustment.courtesy_message !== null && (
                              <button
                                type="button"
                                className="btn btn--sm"
                                onClick={() => {
                                  notify.reset()
                                  setTelling({ adjustment, body: adjustment.courtesy_message ?? '' })
                                }}
                              >
                                Tell the guest…
                              </button>
                            )}
                            {canEdit && adjustment.status === 'draft' && (
                              <button type="button" className="btn btn--sm btn--ghost" onClick={() => setStatus.mutate({ adjustment, status: 'proposed' })}>
                                Mark as proposed
                              </button>
                            )}
                            {canEdit && ['proposed', 'guest_notified'].includes(adjustment.status) && (
                              <>
                                <button type="button" className="btn btn--sm btn--ghost" onClick={() => setStatus.mutate({ adjustment, status: 'accepted' })}>
                                  Guest accepted
                                </button>
                                <button type="button" className="btn btn--sm btn--ghost" onClick={() => setStatus.mutate({ adjustment, status: 'declined' })}>
                                  Guest declined
                                </button>
                              </>
                            )}
                            {canEdit && adjustment.is_open && (
                              <button type="button" className="btn btn--sm btn--ghost" onClick={() => setStatus.mutate({ adjustment, status: 'cancelled' })}>
                                Withdraw
                              </button>
                            )}
                          </div>
                          <pre className="adjust__numbers small" aria-label="The numbers for Airbnb">{adjustment.copy_text}</pre>
                        </li>
                      ))}
                    </ul>
                  )}
                </section>

                <section className="adjust__section" aria-label="History">
                  <h3>History</h3>
                  {history.data?.meta.backfill.message != null && <p className="small faint">{history.data.meta.backfill.message}</p>}
                  <QueryState isLoading={history.isLoading} error={history.error}>
                    {(history.data?.data ?? []).length === 0 ? (
                      <p className="small faint">No earlier changes recorded.</p>
                    ) : (
                      <ol className="adjust__list">
                        {(history.data?.data ?? []).map((entry) => (
                          <li key={`${entry.type}-${entry.id}`} className="adjust__item">
                            <div className="row row--between wrap">
                              <span className="strong">{entry.label}</span>
                              <span className="small faint">{formatMoment(entry.changed_at)}</span>
                            </div>
                            {entry.changed_by !== null && <div className="small muted">{entry.changed_by}</div>}
                            {entry.old !== null && (
                              <div className="small">
                                <span className="faint">Was</span> {stayText(entry.old)}
                                {entry.old.nightly_rate !== null && ` · ${formatMoney(entry.old.nightly_rate)} a night`}
                              </div>
                            )}
                            <div className="small">
                              <span className="faint">{entry.old === null ? 'Booked as' : 'Became'}</span> {stayText(entry.new)}
                              {entry.new.nightly_rate !== null && ` · ${formatMoney(entry.new.nightly_rate)} a night`}
                            </div>
                            {entry.nightly_basis !== null && <div className="small faint">Rate used: {entry.nightly_basis}</div>}
                            {entry.payout !== null && <div className="small faint">Airbnb payout {formatMoney(entry.payout)}</div>}
                          </li>
                        ))}
                      </ol>
                    )}
                  </QueryState>
                </section>
              </>
            )}
          </QueryState>
        </div>
      </div>

      {telling !== null && (
        <div className="dialog-backdrop" role="presentation" onClick={(event) => { event.stopPropagation(); setTelling(null) }}>
          <div
            className="dialog"
            role="dialog"
            aria-modal="true"
            aria-label="Tell the guest a change request is coming"
            onClick={(event) => event.stopPropagation()}
          >
            <header className="dialog__header row row--between">
              <h2>Tell the guest a change request is coming</h2>
              <button type="button" className="btn btn--ghost btn--sm" onClick={() => setTelling(null)} aria-label="Close">
                <X size={16} aria-hidden />
              </button>
            </header>
            <div className="dialog__body stack">
              <p className="small">
                The numbers are on your clipboard and the booking is open on Airbnb: send the change request there.
                Airbnb sends the change request to the guest; Habitat cannot place it for you.
              </p>
              <div className="field">
                <label className="field__label" htmlFor="adjust-courtesy">Message to the guest</label>
                <textarea
                  id="adjust-courtesy"
                  rows={10}
                  value={telling.body}
                  onChange={(event) => setTelling({ ...telling, body: event.target.value })}
                />
                <span className="field__hint">Posted in the guest&apos;s Airbnb conversation through Channex, as you leave it.</span>
              </div>
              {notify.error !== null && (
                <div className="notice notice--error" role="alert">
                  {notify.error instanceof ApiError ? notify.error.message : 'The message could not be posted.'}
                </div>
              )}
              <div className="row">
                <button
                  type="button"
                  className="btn btn--primary"
                  disabled={notify.isPending || telling.body.trim() === ''}
                  onClick={() => notify.mutate(telling)}
                >
                  Send message to guest
                </button>
                <button type="button" className="btn" onClick={() => setTelling(null)}>
                  Not now
                </button>
              </div>
            </div>
          </div>
        </div>
      )}
    </div>,
    document.body,
  )
}
