import { memo, useCallback, useId, useLayoutEffect, useRef, useState, type CSSProperties, type RefObject } from 'react'
import { CalendarDays, Home, MessageCircle, Moon, Users } from 'lucide-react'
import type { AgentHubEntry, Reservation } from '@/api/types'
import { AgentAvatar } from '@/components/AgentAvatar'
import { Chip } from '@/components/Chip'
import { BookingReference, BookingRequests, Owed, StayActions } from '@/components/reservations/ReservationParts'
import { channelBadge } from '@/lib/channelBadge'
import { channelLabel } from '@/lib/channelLabel'
import { formatDateRange, formatMoney } from '@/lib/format'
import { useWindowRows } from '@/lib/virtual'

/**
 * Bookings as cards: the place's photo, who is coming and when, the status
 * and the money, with the property's agent a click away.
 *
 * A page is at most a few dozen bookings, but the API can be asked for more
 * and a test asks for hundreds, so the cards are drawn a row at a time as they
 * come into view, like the table's rows. A row holds as many cards as fit
 * across: one on a phone, two or three on a wider screen.
 */

export interface CardHandlers {
  canUpdate: boolean
  canView: boolean
  onChangeDates: (reservation: Reservation) => void
  onAdjust: (id: string) => void
  /** Opens the chat with the property's agent about this booking. */
  onAsk: (reservation: Reservation, agent: AgentHubEntry) => void
}

/** How many cards fit across, from the width the grid actually has. */
function useColumns(grid: RefObject<HTMLElement | null>): number {
  const [columns, setColumns] = useState(1)

  useLayoutEffect(() => {
    const element = grid.current
    if (element === null) return

    const measure = () => {
      const width = element.getBoundingClientRect().width
      const next = width >= 1060 ? 3 : width >= 640 ? 2 : 1
      setColumns((current) => (current === next ? current : next))
    }

    measure()
    if (typeof ResizeObserver === 'undefined') return

    const observer = new ResizeObserver(measure)
    observer.observe(element)

    return () => observer.disconnect()
  }, [grid])

  return columns
}

export function ReservationCards({
  reservations,
  agents,
  ...handlers
}: CardHandlers & {
  reservations: Reservation[]
  /** The agent of each property, for those who may ask one; empty otherwise. */
  agents: Map<string, AgentHubEntry>
}) {
  const grid = useRef<HTMLDivElement>(null)
  const columns = useColumns(grid)
  const rows = useWindowRows(grid, {
    count: Math.ceil(reservations.length / columns),
    estimate: 420,
    // Keyed by the first booking in the row and the number across, so a
    // measured height is never reused for a row that now holds other cards.
    getKey: useCallback(
      (index: number) => `${columns}:${reservations[index * columns]?.id ?? index}`,
      [reservations, columns],
    ),
  })

  return (
    <div ref={grid} className="res-grid" style={{ '--res-columns': columns } as CSSProperties}>
      {rows.before > 0 && <div className="virtual-spacer" aria-hidden="true" style={{ height: rows.before }} />}
      {rows.rows.map((row) => (
        <div key={row.key} ref={rows.measure} data-index={row.index} className="res-grid__row">
          {reservations.slice(row.index * columns, (row.index + 1) * columns).map((reservation) => (
            <ReservationCard
              key={reservation.id}
              reservation={reservation}
              agent={agents.get(reservation.property_id)}
              {...handlers}
            />
          ))}
        </div>
      ))}
      {rows.after > 0 && <div className="virtual-spacer" aria-hidden="true" style={{ height: rows.after }} />}
    </div>
  )
}

/**
 * One booking. Drawn again only when the booking, its agent, or what the
 * person may do with it changes.
 */
const ReservationCard = memo(function ReservationCard({
  reservation,
  agent,
  canUpdate,
  canView,
  onChangeDates,
  onAdjust,
  onAsk,
}: CardHandlers & { reservation: Reservation; agent: AgentHubEntry | undefined }) {
  const heading = useId()
  const guest = reservation.guest?.display_name ?? '—'
  const place = reservation.property?.display_name ?? reservation.property?.name ?? null
  const channel = reservation.booking_channel ?? reservation.hostex?.channel_type ?? reservation.source
  const badge = channelBadge(channel)
  const nights = reservation.stay.nights
  const guests = reservation.guests.total
  const ask = useCallback(() => {
    if (agent !== undefined) onAsk(reservation, agent)
  }, [agent, onAsk, reservation])

  return (
    <article className="card res-card" aria-labelledby={heading}>
      <div className="res-card__top">
        <CoverPhoto url={reservation.cover_photo_url ?? null} place={place} seed={reservation.property_id} />
        <span className="res-card__status">
          <Chip label={reservation.status_label} colour={reservation.status_colour} />
        </span>
      </div>

      <div className="res-card__body">
        <div className="res-card__who">
          <h3 id={heading} className="res-card__guest">{guest}</h3>
          {place !== null && <div className="res-card__place small muted">{place}</div>}
        </div>

        <div className="res-card__dates">
          <CalendarDays size={16} aria-hidden />
          <span>{formatDateRange(reservation.stay.check_in_date, reservation.stay.check_out_date)}</span>
        </div>

        <ul className="res-card__facts small muted">
          <li>
            <Moon size={14} aria-hidden /> {nights} {nights === 1 ? 'night' : 'nights'}
          </li>
          <li>
            <Users size={14} aria-hidden /> {guests == null ? 'Guests not given' : `${guests} ${guests === 1 ? 'guest' : 'guests'}`}
          </li>
          <li>
            <span className={`calendar__channel calendar__channel--${badge.tone}`} aria-hidden="true">
              {badge.letter}
            </span>
            {channelLabel(channel)}
          </li>
        </ul>

        <dl className="res-card__money">
          <div>
            <dt className="small faint">Total</dt>
            <dd>
              <span className="res-card__amount">{formatMoney(reservation.financials.grand_total)}</span>
              {reservation.hostex && <span className="small faint"> Stay rate · includes commission</span>}
            </dd>
          </div>
          <div>
            <dt className="small faint">Owed</dt>
            <dd>
              <Owed reservation={reservation} />
            </dd>
          </div>
        </dl>

        <BookingRequests reservation={reservation} canAnswer={canUpdate} />

        <div className="res-card__reference">
          <BookingReference reservation={reservation} />
        </div>

        <div className="res-card__foot">
          {agent !== undefined && <AgentChip agent={agent} guest={guest} onAsk={ask} />}
          <div className="res-card__actions">
            <StayActions
              reservation={reservation}
              canUpdate={canUpdate}
              canView={canView}
              onChangeDates={onChangeDates}
              onAdjust={onAdjust}
            />
          </div>
        </div>
      </div>
    </article>
  )
})

/**
 * The property's cover photo, or a placeholder drawn from its name when it has
 * none or the picture fails to load: never a broken-image glyph.
 */
function CoverPhoto({ url, place, seed }: { url: string | null; place: string | null; seed: string }) {
  const [failed, setFailed] = useState<string | null>(null)

  if (url !== null && url !== '' && failed !== url) {
    return (
      <div className="res-card__media">
        <img
          src={url}
          alt={place === null ? 'Property photo' : `Photo of ${place}`}
          loading="lazy"
          referrerPolicy="no-referrer"
          onError={() => setFailed(url)}
        />
      </div>
    )
  }

  // A steady angle per property, so placeholders are told apart at a glance.
  // String(): a booking stored before properties were tracked may carry none.
  const angle = ([...String(seed)].reduce((sum, char) => sum + char.charCodeAt(0), 0) % 9) * 20

  return (
    <div className="res-card__media res-card__media--placeholder" style={{ '--seed': `${angle}deg` } as CSSProperties}>
      <span className="res-card__initial" aria-hidden="true">
        {place === null ? <Home size={22} /> : place.slice(0, 1).toUpperCase()}
      </span>
    </div>
  )
}

/**
 * The property's agent, as a face and a name.
 *
 * Pointing at it or tabbing to it says what it does; pressing it opens the
 * chat about this booking. On a touch screen there is no pointing, so the
 * press opens the chat straight away.
 */
function AgentChip({ agent, guest, onAsk }: { agent: AgentHubEntry; guest: string; onAsk: () => void }) {
  const [hinting, setHinting] = useState(false)
  const hint = useId()
  const named = agent.name ?? 'the agent'

  return (
    <span className="res-agent" onMouseEnter={() => setHinting(true)} onMouseLeave={() => setHinting(false)}>
      <button
        type="button"
        className="res-agent__button"
        aria-haspopup="dialog"
        aria-label={`Ask ${named} about ${guest}’s booking`}
        aria-describedby={hinting ? hint : undefined}
        onFocus={() => setHinting(true)}
        onBlur={() => setHinting(false)}
        onKeyDown={(event) => {
          if (event.key === 'Escape') setHinting(false)
        }}
        onClick={() => {
          setHinting(false)
          onAsk()
        }}
      >
        <AgentAvatar avatar={agent.avatar} url={agent.avatar_url} initial={agent.initial} size={28} />
        <span className="res-agent__name">{agent.name ?? 'Agent'}</span>
        <MessageCircle size={14} aria-hidden className="res-agent__icon" />
      </button>

      {hinting && (
        <span role="tooltip" id={hint} className="res-agent__hint">
          <strong>Ask {named} about this booking</strong>
          <span className="small faint">A private chat. Nothing is sent to the guest.</span>
        </span>
      )}
    </span>
  )
}

/** The cards' shape while the first page loads. */
export function ReservationCardsSkeleton({ cards = 6 }: { cards?: number }) {
  return (
    <div className="skeleton-block res-skeleton" aria-busy="true">
      <span className="sr-only">Loading…</span>
      <div className="res-skeleton__grid" aria-hidden="true">
        {Array.from({ length: cards }, (_, index) => (
          <div key={index} className="res-skeleton__card">
            <span className="skeleton res-skeleton__photo" />
            <span className="skeleton" style={{ width: `${55 + (index % 3) * 12}%`, height: 16 }} />
            <span className="skeleton" style={{ width: '70%' }} />
            <span className="skeleton" style={{ width: '45%', height: 10, opacity: 0.7 }} />
          </div>
        ))}
      </div>
    </div>
  )
}
