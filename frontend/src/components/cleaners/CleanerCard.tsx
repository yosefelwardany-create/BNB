import { Mail, Phone } from 'lucide-react'
import { PAY_UNIT_LABELS, STATUS_LABELS, type Cleaner } from '@/api/cleaners'
import { Chip } from '@/components/Chip'
import { formatDay } from '@/lib/datetime'
import { formatMoney } from '@/lib/format'

export type CleanerAction = 'edit' | 'deactivate' | 'reactivate' | 'renew' | 'withdraw'

/**
 * One cleaner: who they are, how to reach them, where they clean and what is
 * coming up. The actions offered are the ones this host may take.
 */
export function CleanerCard({
  cleaner,
  can,
  onAction,
}: {
  cleaner: Cleaner
  can: { create: boolean; update: boolean; deactivate: boolean }
  onAction: (action: CleanerAction, cleaner: Cleaner) => void
}) {
  const status = STATUS_LABELS[cleaner.status]
  const primary = cleaner.properties.filter((property) => property.rank === 'primary')
  const backup = cleaner.properties.filter((property) => property.rank === 'backup')
  const headingId = `cleaner-${cleaner.id}`
  const invited = cleaner.status === 'invited'

  return (
    <article className={`cleaner-card${cleaner.status === 'deactivated' ? ' cleaner-card--off' : ''}`} aria-labelledby={headingId}>
      <header className="cleaner-card__head">
        <span className="cleaner-card__avatar" aria-hidden>
          {cleaner.initials}
        </span>
        <div className="cleaner-card__who">
          <h3 id={headingId} className="cleaner-card__name">
            {cleaner.name}
          </h3>
          <div className="cleaner-card__contact small">
            {cleaner.email !== null && (
              <a href={`mailto:${cleaner.email}`} className="cleaner-card__link">
                <Mail size={13} aria-hidden />
                <span className="truncate">{cleaner.email}</span>
              </a>
            )}
            {cleaner.phone !== null && (
              <a href={`tel:${cleaner.phone.replace(/\s+/g, '')}`} className="cleaner-card__link">
                <Phone size={13} aria-hidden />
                <span>{cleaner.phone}</span>
              </a>
            )}
          </div>
        </div>
        <Chip label={status.label} colour={status.colour} />
      </header>

      <dl className="cleaner-card__facts">
        <div>
          <dt>Primary at</dt>
          <dd>{primary.length === 0 ? <span className="faint">None</span> : primary.map((property) => property.name).join(', ')}</dd>
        </div>
        <div>
          <dt>Backup at</dt>
          <dd>{backup.length === 0 ? <span className="faint">None</span> : backup.map((property) => property.name).join(', ')}</dd>
        </div>
        <div>
          <dt>Upcoming</dt>
          <dd>
            {invited ? (
              <span className="faint">After they accept</span>
            ) : (
              `${cleaner.upcoming_turnovers} ${cleaner.upcoming_turnovers === 1 ? 'turnover' : 'turnovers'}`
            )}
          </dd>
        </div>
        {cleaner.pay_rate !== null && (
          <div>
            <dt>Pay</dt>
            <dd>
              {formatMoney(cleaner.pay_rate)} {PAY_UNIT_LABELS[cleaner.pay_rate.unit]}
            </dd>
          </div>
        )}
      </dl>

      {cleaner.notes !== null && <p className="cleaner-card__notes small muted">{cleaner.notes}</p>}

      {invited && cleaner.invitation_expires_at !== null && (
        <p className="small faint">Invitation link works until {formatDay(cleaner.invitation_expires_at)}.</p>
      )}

      <footer className="cleaner-card__actions">
        {can.update && (
          <button type="button" className="btn btn--sm" onClick={() => onAction('edit', cleaner)}>
            Edit
          </button>
        )}
        {invited && can.create && (
          <>
            <button type="button" className="btn btn--sm" onClick={() => onAction('renew', cleaner)}>
              New invitation link
            </button>
            <button type="button" className="btn btn--ghost btn--sm" onClick={() => onAction('withdraw', cleaner)}>
              Withdraw
            </button>
          </>
        )}
        {!invited && can.deactivate && (
          <button
            type="button"
            className="btn btn--ghost btn--sm"
            onClick={() => onAction(cleaner.status === 'active' ? 'deactivate' : 'reactivate', cleaner)}
          >
            {cleaner.status === 'active' ? 'Switch off' : 'Switch back on'}
          </button>
        )}
      </footer>
    </article>
  )
}
