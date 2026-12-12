import { useEffect, useId, useLayoutEffect, useRef } from 'react'
import { createPortal } from 'react-dom'
import { Link } from 'react-router-dom'
import { ExternalLink, X } from 'lucide-react'
import { moneyFromMinor } from '@/api/currencies'
import { bookingChannelName } from '@/lib/channelBadge'
import { formatDateRange, formatMoney, initials } from '@/lib/format'
import { useAuth } from '@/lib/auth'
import { stayName, type CalendarStay } from './stays'

const STATUS: Record<string, string> = {
  tentative: 'Held',
  confirmed: 'Confirmed',
  checked_in: 'In house',
  checked_out: 'Departed',
}

/**
 * A stay, opened from its bar: who, when, from where, and what is owed, with
 * the way through to the reservation itself. Read-only; changing a booking
 * happens on Reservations, where its actions are.
 */
export function StayCard({
  stay,
  anchor,
  today,
  onClose,
}: {
  stay: CalendarStay
  anchor: HTMLElement | null
  today: string
  onClose: () => void
}) {
  const id = useId()
  const panel = useRef<HTMLDivElement>(null)
  const close = useRef<HTMLButtonElement>(null)
  const { can } = useAuth()
  const name = stayName(stay)

  useLayoutEffect(() => {
    const place = () => {
      const element = panel.current
      if (element === null || anchor === null) return

      const box = anchor.getBoundingClientRect()
      const margin = 8
      const width = element.offsetWidth
      const height = element.offsetHeight
      const left = Math.min(Math.max(margin, box.left), window.innerWidth - width - margin)
      const below = box.bottom + 6
      const above = box.top - height - 6
      const top = below + height + margin > window.innerHeight && above > margin ? above : below

      element.style.setProperty('--stay-card-top', `${Math.max(margin, top)}px`)
      element.style.setProperty('--stay-card-left', `${Math.max(margin, left)}px`)
    }

    place()
    window.addEventListener('resize', place)
    window.addEventListener('scroll', place, true)

    return () => {
      window.removeEventListener('resize', place)
      window.removeEventListener('scroll', place, true)
    }
  })

  useEffect(() => {
    close.current?.focus()

    return () => {
      if (anchor?.isConnected) anchor.focus()
    }
  }, [anchor])

  useEffect(() => {
    const away = (event: PointerEvent) => {
      const at = event.target as Node | null
      if (at === null || panel.current?.contains(at) || anchor?.contains(at)) return
      onClose()
    }
    const escape = (event: KeyboardEvent) => {
      if (event.key === 'Escape') onClose()
    }

    document.addEventListener('pointerdown', away)
    document.addEventListener('keydown', escape)

    return () => {
      document.removeEventListener('pointerdown', away)
      document.removeEventListener('keydown', escape)
    }
  }, [anchor, onClose])

  const over = stay.check_out_date <= today

  return createPortal(
    <div ref={panel} className="cal-stay-card" role="dialog" aria-modal="false" aria-labelledby={`${id}-name`}>
      <header className="cal-stay-card__header">
        <span className="cal-stay__avatar cal-stay-card__avatar" aria-hidden="true">
          {initials(name)}
        </span>
        <div className="cal-stay-card__heading">
          <h2 id={`${id}-name`} className="cal-stay-card__name">
            {name}
          </h2>
          <p className="cal-stay-card__meta">
            {STATUS[stay.status] ?? stay.status.replace(/_/g, ' ')}
            {stay.channel !== undefined && ` · ${bookingChannelName(stay.channel, stay.channel_name ?? null)}`}
          </p>
        </div>
        <button ref={close} type="button" className="btn btn--ghost btn--sm" aria-label="Close" onClick={onClose}>
          <X size={14} aria-hidden />
        </button>
      </header>

      <dl className="cal-stay-card__facts">
        <div>
          <dt>Stay</dt>
          <dd>
            {formatDateRange(stay.check_in_date, stay.check_out_date)} · {stay.nights} night{stay.nights === 1 ? '' : 's'}
          </dd>
        </div>
        {stay.guests !== null && (
          <div>
            <dt>Guests</dt>
            <dd>{stay.guests}</dd>
          </div>
        )}
        <div>
          <dt>Reference</dt>
          <dd>{stay.display_reference ?? stay.confirmation_code}</dd>
        </div>
        {stay.balance_due !== null && stay.balance_due > 0 && stay.currency !== null && (
          <div>
            <dt>Still owed</dt>
            <dd>{formatMoney(moneyFromMinor(stay.balance_due, stay.currency))}</dd>
          </div>
        )}
      </dl>

      {over && <p className="cal-stay-card__note">This stay is over. Its nights are kept here as they were, read-only.</p>}

      {can('reservations.view') && (
        <Link className="btn btn--sm" to={`/reservations?search=${encodeURIComponent(stay.confirmation_code)}`}>
          <ExternalLink size={14} aria-hidden /> Open the reservation
        </Link>
      )}
    </div>,
    document.body,
  )
}
