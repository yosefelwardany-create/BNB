import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { damageQuery, type FindingStatus } from '@/api/photoChecks'
import { CheckPhoto } from '@/components/photo-checks/CheckPhoto'
import { FindingActions } from '@/components/photo-checks/FindingActions'
import { KIND_LABEL } from '@/components/photo-checks/status'
import { QueryState } from '@/components/QueryState'
import { Segmented } from '@/components/Segmented'
import { formatMoment } from '@/lib/datetime'

const FILTERS: { value: FindingStatus; label: string }[] = [
  { value: 'open', label: 'Open' },
  { value: 'resolved', label: 'Dealt with' },
  { value: 'dismissed', label: 'Not a problem' },
]

/** Possible damage across every apartment, each beside how it looked before. */
export function DamageList() {
  const [status, setStatus] = useState<FindingStatus>('open')
  const query = useQuery(damageQuery(status))
  const damage = query.data?.data ?? []

  return (
    <div className="stack pc-damage">
      <Segmented label="Which damage" options={FILTERS} value={status} onChange={setStatus} />
      <QueryState
        isLoading={query.isLoading}
        error={query.error}
        isEmpty={damage.length === 0}
        emptyTitle={status === 'open' ? 'No open damage' : 'Nothing here'}
        emptyBody={status === 'open' ? 'Damage found by a photo check after checkout or after cleaning appears here.' : undefined}
      >
        <ul className="pc-angles">
          {damage.map((item) => {
            const place = item.unit === null ? item.property.name : `${item.property.name}, ${item.unit.name}`
            const before = item.shot.compared_with

            return (
              <li key={item.id} className="pc-angle">
                <div className="pc-angle__title">
                  <h3>
                    {place}: {item.note}
                  </h3>
                  <span className="chip chip--orange">{item.severity}</span>
                </div>
                <p className="small muted">
                  {item.angle}
                  {item.location !== null && `, ${item.location}`} · <Link to={`/turnovers/photo-checks?check=${item.check_id}`}>{KIND_LABEL[item.check_kind]}</Link>
                  {item.found_at !== null && ` · ${formatMoment(item.found_at)}`}
                  {item.reservation !== null && (
                    <>
                      {' · '}
                      <Link to={item.reservation.reference === null ? '/reservations' : `/reservations?search=${encodeURIComponent(item.reservation.reference)}`}>{item.reservation.reference ?? 'The booking'}</Link>
                    </>
                  )}
                </p>
                <div className="pc-pair">
                  <figure>
                    <CheckPhoto picture={before} alt={`${item.angle}, before`} />
                    <figcaption className="small muted">{before?.is_standard === false ? 'Before the guest' : 'The standard'}</figcaption>
                  </figure>
                  <figure>
                    <CheckPhoto picture={item.shot.photo} alt={`${item.angle}, now`} />
                    <figcaption className="small muted">Now</figcaption>
                  </figure>
                </div>
                <FindingActions finding={item} reservationId={item.reservation?.id ?? null} />
              </li>
            )
          })}
        </ul>
      </QueryState>
    </div>
  )
}
