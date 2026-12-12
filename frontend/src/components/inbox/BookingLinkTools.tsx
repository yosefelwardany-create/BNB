import { useCallback, useEffect, useLayoutEffect, useRef, useState, type CSSProperties } from 'react'
import { createPortal } from 'react-dom'
import { Copy, CornerDownLeft, Link2, Pencil } from 'lucide-react'
import type { AirbnbBookingLink, ConversationStay } from '@/api/inboxTools'
import { AirbnbLinkEditor } from '@/components/AirbnbLinkEditor'
import { copyText } from '@/lib/clipboard'
import { formatDateRange } from '@/lib/format'
import { toast } from '@/lib/toast'
import { NewBadge } from '@/components/NewBadge'

/**
 * "Booking link" in the composer's tools: this conversation's listing's
 * Airbnb booking link, to copy or to put in the reply. Where the link is a
 * listing page and the conversation has dates, it can open on the guest's
 * dates and party. Nothing is sent: "Insert into reply" puts it in the
 * composer, where the person sends it or not.
 *
 * The link comes with the thread, so copying happens inside the click (Safari
 * allows nothing else). A listing without one says so, with the field to add
 * it for whoever may change the property.
 */
export function BookingLinkTools({
  stay,
  loading,
  onInsert,
}: {
  stay: ConversationStay | undefined
  loading: boolean
  onInsert: (text: string) => void
}) {
  const [open, setOpen] = useState(false)
  const button = useRef<HTMLButtonElement>(null)
  const panel = useRef<HTMLDivElement>(null)
  const [place, setPlace] = useState<CSSProperties | null>(null)

  const close = useCallback((refocus: boolean) => {
    setOpen(false)
    setPlace(null)
    if (refocus) button.current?.focus()
  }, [])

  // Above the button, inside the window: the composer scrolls and would cut
  // a panel drawn inside it.
  useLayoutEffect(() => {
    if (!open) return
    const measure = () => {
      const rect = button.current?.getBoundingClientRect()
      if (rect === undefined) return
      const width = Math.min(380, window.innerWidth - 16)
      setPlace({
        width,
        left: Math.max(8, Math.min(rect.left, window.innerWidth - width - 8)),
        bottom: Math.max(8, window.innerHeight - rect.top + 6),
      })
    }
    measure()
    window.addEventListener('resize', measure)
    return () => window.removeEventListener('resize', measure)
  }, [open])

  // Drawn at the end of the page, so the focus is taken to it.
  const placed = place !== null
  useEffect(() => {
    if (open && placed) panel.current?.querySelector<HTMLElement>('button, input, a[href]')?.focus()
  }, [open, placed])

  useEffect(() => {
    if (!open) return
    const onDown = (event: MouseEvent) => {
      const target = event.target as Node | null
      if (panel.current?.contains(target) || button.current?.contains(target)) return
      close(false)
    }
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') close(true)
    }
    document.addEventListener('mousedown', onDown)
    document.addEventListener('keydown', onKey)
    return () => {
      document.removeEventListener('mousedown', onDown)
      document.removeEventListener('keydown', onKey)
    }
  }, [open, close])

  return (
    <>
      <button
        ref={button}
        type="button"
        className={open ? 'btn btn--sm' : 'btn btn--sm btn--ghost'}
        aria-expanded={open}
        aria-controls={open ? 'booking-link-tools' : undefined}
        onClick={() => (open ? close(false) : setOpen(true))}
        title="Copy this listing's Airbnb booking link"
      >
        <Link2 size={14} aria-hidden /> <span className="composer-tool__text">Booking link</span>
        <NewBadge feature="inbox-booking-link" />
      </button>
      {open &&
        createPortal(
          <div ref={panel} className="booking-link-tools" style={place ?? { visibility: 'hidden' }}>
            <BookingLinkPanel
              stay={stay}
              loading={loading}
              onInsert={(text) => {
                onInsert(text)
                close(false)
              }}
            />
          </div>,
          document.body,
        )}
    </>
  )
}

function BookingLinkPanel({
  stay,
  loading,
  onInsert,
}: {
  stay: ConversationStay | undefined
  loading: boolean
  onInsert: (text: string) => void
}) {
  const link = stay?.booking_link ?? null
  const dates = stay?.stay ?? null
  const [withDates, setWithDates] = useState(true)
  const [editing, setEditing] = useState(false)
  const datedUrl = link?.with_dates_url ?? null
  const url = link?.url == null ? null : withDates && datedUrl !== null ? datedUrl : link.url

  return (
    <div id="booking-link-tools" className="booking-link-tools__panel" role="group" aria-label="Booking link">
      {loading && stay === undefined ? (
        <p className="small faint">Looking up the listing…</p>
      ) : stay?.listing == null ? (
        <p className="small muted">
          This conversation is not on one listing yet. Choose its room, and its booking link is here.
        </p>
      ) : editing ? (
        <AirbnbLinkEditor
          listingId={stay.listing.id}
          initial={link?.custom_url ?? null}
          autoFocus
          onDone={() => setEditing(false)}
        />
      ) : link?.url == null ? (
        <div className="stack-sm">
          <p className="small">
            <strong>No Airbnb link yet — add one</strong>
            <span className="faint"> for {stay.listing.title}.</span>
          </p>
          {link?.can_edit === true ? (
            <button type="button" className="btn btn--sm" onClick={() => setEditing(true)}>
              <Pencil size={14} aria-hidden /> Add the Airbnb link
            </button>
          ) : (
            <p className="small faint">Someone who manages this property can add it on the property’s listings.</p>
          )}
        </div>
      ) : (
        <div className="stack-sm">
          <div className="booking-link-tools__link">
            <span className="small strong truncate">{stay.listing.title}</span>
            <LinkSource link={link} />
            {link.can_edit === true && (
              <button type="button" className="btn btn--ghost btn--sm" onClick={() => setEditing(true)}>
                <Pencil size={13} aria-hidden /> Edit
              </button>
            )}
          </div>
          <code className="booking-link-tools__url small" title={url ?? undefined}>
            {url}
          </code>
          {datedUrl !== null && dates !== null && (
            <label className="row small">
              <input
                type="checkbox"
                role="switch"
                className="switch switch--sm"
                checked={withDates}
                onChange={(event) => setWithDates(event.target.checked)}
              />
              With the guest’s dates ({formatDateRange(dates.check_in, dates.check_out)}, {dates.adults}{' '}
              {dates.adults === 1 ? 'adult' : 'adults'})
            </label>
          )}
          <div className="row wrap">
            <button
              type="button"
              className="btn btn--sm btn--primary"
              onClick={() => {
                if (url === null) return
                void copyText(url).then((copied) =>
                  copied
                    ? toast('Copied', { body: 'The booking link is on your clipboard.' })
                    : toast('Could not copy', { body: 'Select the link above and copy it by hand.', tone: 'error' }),
                )
              }}
            >
              <Copy size={14} aria-hidden /> Copy link
            </button>
            <button type="button" className="btn btn--sm" onClick={() => url !== null && onInsert(url)}>
              <CornerDownLeft size={14} aria-hidden /> Insert into reply
            </button>
          </div>
        </div>
      )}
    </div>
  )
}

/** Where the link came from: saved by somebody, or worked out from Airbnb's listing id. */
export function LinkSource({ link }: { link: AirbnbBookingLink }) {
  if (link.source === 'derived') {
    return (
      <span
        className="chip chip--sky"
        title={`Worked out from the Airbnb listing id ${link.airbnb_listing_id ?? ''}${link.derived_from === 'booking' ? ' on its bookings' : ' the connection knows'}. Save the listing’s own link to replace it.`}
      >
        derived
      </span>
    )
  }

  if (link.source === 'custom') return <span className="chip chip--slate">saved</span>

  return null
}
