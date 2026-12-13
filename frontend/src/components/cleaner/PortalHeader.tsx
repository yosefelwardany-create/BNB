import { CloudOff, Check, LoaderCircle } from 'lucide-react'
import { formatDay, zoneLabel } from '@/lib/datetime'
import { syncWords, type SyncState } from '@/components/cleaner/autosave'
import { greeting } from '@/components/cleaner/portal'

/**
 * The top of the portal: who, what day, and whether every tap is saved.
 */
export function PortalHeader({
  firstName,
  today,
  timezone,
  now,
  sync,
  preview,
}: {
  firstName: string | null
  today: string | null
  timezone: string | null
  now: Date
  sync: SyncState
  preview: boolean
}) {
  const Icon = sync === 'offline' ? CloudOff : sync === 'saving' ? LoaderCircle : Check

  return (
    <header className="cleaner-header">
      <div className="cleaner-header__who">
        <h1 className="cleaner-header__hello">
          {greeting(now, timezone ?? 'UTC')}
          {firstName !== null && firstName !== '' && `, ${firstName}`}
        </h1>
        <p className="cleaner-header__date small muted">
          {today === null ? 'Loading…' : formatDay(today)}
          {timezone !== null && <> · times in {zoneLabel(timezone, now)}</>}
        </p>
      </div>
      {!preview && (
        <p className={`cleaner-sync cleaner-sync--${sync}`} role="status" aria-live="polite">
          <Icon size={14} aria-hidden className={sync === 'saving' ? 'cleaner-sync__spin' : undefined} />
          <span>{syncWords(sync)}</span>
        </p>
      )}
    </header>
  )
}
