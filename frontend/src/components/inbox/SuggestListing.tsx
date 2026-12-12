import { useEffect, useId, useState } from 'react'
import { createPortal } from 'react-dom'
import { useQuery } from '@tanstack/react-query'
import { Copy, CornerDownLeft, House, Search, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import { alternativesQuery, type AlternativeListing, type AlternativesSearch, type ConversationStay } from '@/api/inboxTools'
import { copyText } from '@/lib/clipboard'
import { formatDateRange, formatMoney } from '@/lib/format'
import { toast } from '@/lib/toast'
import { NewBadge } from '@/components/NewBadge'

/**
 * Another listing for a guest whose dates are taken.
 *
 * {@link SuggestListingNotice} says so in the thread's "To act on" block when
 * the listing asked about cannot be booked for the guest's dates;
 * {@link SuggestListingButton} is in the composer's tools at any time. Both
 * open the same dialog: the account's other listings that can be booked for
 * the dates (which the person may change), each with its photo, price and
 * booking link, and a suggestion to put in the reply. Nothing is sent from
 * here: "Insert suggestion" fills the composer, and the person sends it.
 */
export function SuggestListingNotice({
  stay,
  onOpen,
}: {
  stay: ConversationStay
  onOpen: () => void
}) {
  const reason = stay.requested.reasons[0] ?? null

  return (
    <div className="notice notice--warning suggest-listing__notice" role="status">
      <House size={16} aria-hidden />
      <div>
        <strong>
          {stay.listing?.title ?? 'The listing asked about'} is not available
          {stay.stay !== null ? ` for ${formatDateRange(stay.stay.check_in, stay.stay.check_out)}` : ''}.
        </strong>
        {reason !== null && <div className="small">{reason}</div>}
      </div>
      <button type="button" className="btn btn--sm btn--primary" onClick={onOpen}>
        <Search size={14} aria-hidden /> Suggest another listing
      </button>
    </div>
  )
}

export function SuggestListingButton({ onOpen }: { onOpen: () => void }) {
  return (
    <button type="button" className="btn btn--sm btn--ghost" onClick={onOpen} title="Suggest another available listing">
      <House size={14} aria-hidden /> <span className="composer-tool__text">Suggest listing</span>
      <NewBadge feature="inbox-suggest-listing" />
    </button>
  )
}

export function SuggestListingDialog({
  conversationId,
  stay,
  onInsert,
  onClose,
}: {
  conversationId: string
  stay: ConversationStay | undefined
  /** Fills the composer; absent for someone who cannot write to the guest. */
  onInsert: ((text: string) => void) | null
  onClose: () => void
}) {
  const id = useId()
  const defaults = stay?.stay ?? null
  const [checkIn, setCheckIn] = useState(defaults?.check_in ?? '')
  const [checkOut, setCheckOut] = useState(defaults?.check_out ?? '')
  const [guests, setGuests] = useState(String(defaults?.guests ?? 2))
  const [search, setSearch] = useState<AlternativesSearch | null>(
    defaults !== null ? { check_in: defaults.check_in, check_out: defaults.check_out, guests: defaults.guests } : null,
  )
  const [withPrice, setWithPrice] = useState(true)

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') onClose()
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [onClose])

  const results = useQuery({ ...alternativesQuery(conversationId, search ?? {}), enabled: search !== null })
  const data = results.data?.data
  const guestsNumber = Number(guests)
  const formProblem =
    checkIn === '' || checkOut === ''
      ? 'Choose the dates.'
      : checkOut <= checkIn
        ? 'Check-out must be after check-in.'
        : !Number.isInteger(guestsNumber) || guestsNumber < 1 || guestsNumber > 50
          ? 'Guests: a whole number from 1 to 50.'
          : null

  const text = (alternative: AlternativeListing) =>
    withPrice ? alternative.suggestion.text : alternative.suggestion.text_without_price

  return createPortal(
    <div className="dialog-backdrop" role="presentation" onClick={onClose}>
      <div
        className="dialog suggest-listing"
        role="dialog"
        aria-modal="true"
        aria-label="Suggest another listing"
        onClick={(event) => event.stopPropagation()}
      >
        <header className="dialog__header row row--between">
          <div>
            <h2>Suggest another listing</h2>
            <p className="small faint">Listings that can be booked for these dates. Nothing is sent to the guest from here.</p>
          </div>
          <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close">
            <X size={16} aria-hidden />
          </button>
        </header>

        <div className="dialog__body stack">
          <form
            className="suggest-listing__search"
            onSubmit={(event) => {
              event.preventDefault()
              if (formProblem === null) setSearch({ check_in: checkIn, check_out: checkOut, guests: guestsNumber })
            }}
          >
            <label className="field">
              <span className="field__label">Check-in</span>
              <input id={`${id}-in`} type="date" value={checkIn} onChange={(event) => setCheckIn(event.target.value)} />
            </label>
            <label className="field">
              <span className="field__label">Check-out</span>
              <input id={`${id}-out`} type="date" value={checkOut} onChange={(event) => setCheckOut(event.target.value)} />
            </label>
            <label className="field suggest-listing__guests">
              <span className="field__label">Guests</span>
              <input type="number" min={1} max={50} inputMode="numeric" value={guests} onChange={(event) => setGuests(event.target.value)} />
            </label>
            <button type="submit" className="btn btn--sm" disabled={formProblem !== null || results.isFetching}>
              <Search size={14} aria-hidden /> {results.isFetching ? 'Looking…' : 'Find listings'}
            </button>
          </form>
          {formProblem !== null && (checkIn !== '' || checkOut !== '') && <div className="small faint">{formProblem}</div>}

          {search === null ? (
            <p className="small muted">This conversation has no dates yet. Choose the guest’s dates to see what is free.</p>
          ) : results.isLoading ? (
            <p className="small faint">Checking availability and prices…</p>
          ) : results.error !== null ? (
            <div className="notice notice--error" role="alert">
              {results.error instanceof ApiError ? results.error.message : 'Other listings could not be looked up.'}
            </div>
          ) : data !== undefined ? (
            <>
              <div className="row row--between wrap">
                <span className="small faint">
                  {formatDateRange(data.check_in, data.check_out)} · {data.nights} {data.nights === 1 ? 'night' : 'nights'} ·{' '}
                  {data.guests} {data.guests === 1 ? 'guest' : 'guests'}
                  {data.requested.available === true && ' · the listing asked about is free for these dates'}
                </span>
                <label className="row small">
                  <input
                    type="checkbox"
                    role="switch"
                    className="switch switch--sm"
                    checked={withPrice}
                    onChange={(event) => setWithPrice(event.target.checked)}
                  />
                  Mention the price
                </label>
              </div>

              {data.alternatives.length === 0 ? (
                <p className="small muted">
                  No other listing you can see is free for these dates with room for {data.guests}.
                  {data.more_possible && ' Only the likeliest listings were checked; try other dates or fewer guests.'}
                </p>
              ) : (
                <ul className="suggest-listing__results" aria-label="Listings free for these dates">
                  {data.alternatives.map((alternative) => (
                    <li key={alternative.listing.id} className="suggest-listing__card">
                      {alternative.photo_url !== null ? (
                        <img className="suggest-listing__photo" src={alternative.photo_url} alt="" loading="lazy" />
                      ) : (
                        <div className="suggest-listing__photo suggest-listing__photo--none" aria-hidden>
                          <House size={20} />
                        </div>
                      )}
                      <div className="suggest-listing__main">
                        <div className="strong">{alternative.listing.title}</div>
                        <div className="small faint">
                          {[alternative.property.name !== alternative.listing.title ? alternative.property.name : null, alternative.property.city, `sleeps ${alternative.listing.max_occupancy}`]
                            .filter(Boolean)
                            .join(' · ')}
                        </div>
                        <div className="small">
                          <strong>{formatMoney(alternative.total)}</strong> for {alternative.nights}{' '}
                          {alternative.nights === 1 ? 'night' : 'nights'} · {formatMoney(alternative.nightly)} a night
                        </div>
                        {alternative.booking_link.url === null ? (
                          <div className="small faint">No Airbnb link yet — the suggestion offers to send one.</div>
                        ) : (
                          <a
                            className="small suggest-listing__link"
                            href={alternative.booking_link.with_dates_url ?? alternative.booking_link.url}
                            target="_blank"
                            rel="noreferrer noopener"
                          >
                            {alternative.booking_link.source === 'derived' ? 'Airbnb listing (derived link)' : 'Airbnb listing'}
                          </a>
                        )}
                      </div>
                      <div className="suggest-listing__actions">
                        {onInsert !== null && (
                          <button
                            type="button"
                            className="btn btn--sm btn--primary"
                            onClick={() => {
                              onInsert(text(alternative))
                              onClose()
                            }}
                          >
                            <CornerDownLeft size={14} aria-hidden /> Insert suggestion
                          </button>
                        )}
                        <button
                          type="button"
                          className="btn btn--sm"
                          onClick={() =>
                            void copyText(text(alternative)).then((copied) =>
                              copied
                                ? toast('Copied', { body: 'The suggestion is on your clipboard.' })
                                : toast('Could not copy', { body: 'Insert it into the reply instead.', tone: 'error' }),
                            )
                          }
                        >
                          <Copy size={14} aria-hidden /> Copy
                        </button>
                      </div>
                    </li>
                  ))}
                </ul>
              )}
              <p className="small faint">{data.price_note}</p>
            </>
          ) : null}
        </div>
      </div>
    </div>,
    document.body,
  )
}
