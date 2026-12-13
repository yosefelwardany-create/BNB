import { ArrowRight, Camera, ShoppingBasket, TriangleAlert } from 'lucide-react'
import type { CleanerTurnover } from '@/api/cleaner'
import { Chip } from '@/components/Chip'
import { formatClock, formatDayShort, zoneAbbreviation } from '@/lib/datetime'

/**
 * One turnover as a card: where, out and in, how tight, how far along.
 * The whole card is one big tap target that opens the turnover.
 */
export function CleanerCard({
  turnover,
  showZone,
  onOpen,
}: {
  turnover: CleanerTurnover
  showZone: boolean
  onOpen: (turnover: CleanerTurnover) => void
}) {
  const zone = turnover.timezone
  const clock = (at: string | null | undefined) => (at ? formatClock(at, { timeZone: zone }) : '—')
  const place = turnover.unit === null ? turnover.property.name : `${turnover.property.name} · ${turnover.unit.name}`
  const { done, total } = turnover.checklist
  const arrival = turnover.next_check_in

  return (
    <article className="cleaner-card" data-testid="cleaner-card" id={`cleaner-turnover-${turnover.id}`}>
      <button type="button" className="cleaner-card__open" onClick={() => onOpen(turnover)}>
        <span className="cleaner-card__top">
          <span className="cleaner-card__place">{place}</span>
          <Chip label={turnover.state_label} colour={turnover.state_colour} />
        </span>

        <span className="cleaner-card__times">
          <span>
            <span className="cleaner-card__label">Out</span> {clock(turnover.checkout?.at ?? turnover.window.from)}
          </span>
          <ArrowRight size={14} aria-hidden />
          <span>
            <span className="cleaner-card__label">In</span>{' '}
            {arrival === null ? 'no arrival' : arrival.same_day ? clock(arrival.at) : `${formatDayShort(arrival.date)} ${clock(arrival.at)}`}
          </span>
          {showZone && <span className="cleaner-card__zone">{zoneAbbreviation(zone)}</span>}
        </span>

        <span className="cleaner-card__badges">
          {arrival?.same_day === true && <span className="cleaner-badge cleaner-badge--amber">Same-day</span>}
          {turnover.window.tight && (
            <span className="cleaner-badge cleaner-badge--rose">
              Tight{turnover.window.minutes !== null && `: ${turnover.window.minutes} min`}
            </span>
          )}
          {turnover.checkout?.late === true && <span className="cleaner-badge">Late checkout</span>}
          {arrival?.early === true && <span className="cleaner-badge">Early check-in</span>}
          {turnover.issue !== null && (
            <span className="cleaner-badge cleaner-badge--rose">
              <TriangleAlert size={12} aria-hidden /> Issue
            </span>
          )}
        </span>

        <span className="cleaner-card__foot">
          {total > 0 ? (
            <span className="cleaner-card__progress" aria-label={`Checklist ${done} of ${total} done`}>
              <span className="cleaner-progress" aria-hidden>
                <span className="cleaner-progress__bar" style={{ width: `${Math.round((done / total) * 100)}%` }} />
              </span>
              <span className="cleaner-card__count">
                {done}/{total}
              </span>
            </span>
          ) : (
            <span className="small muted">No checklist</span>
          )}
          {turnover.counts.media > 0 && (
            <span className="cleaner-card__meta" aria-label={`${turnover.counts.media} photos or videos`}>
              <Camera size={13} aria-hidden /> {turnover.counts.media}
            </span>
          )}
          {turnover.counts.open_supply_flags > 0 && (
            <span className="cleaner-card__meta" aria-label={`${turnover.counts.open_supply_flags} supplies low`}>
              <ShoppingBasket size={13} aria-hidden /> {turnover.counts.open_supply_flags}
            </span>
          )}
        </span>
      </button>
    </article>
  )
}
