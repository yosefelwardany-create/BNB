import { Camera, RotateCcw } from 'lucide-react'
import type { ScheduleRow } from '@/api/turnoverSchedule'
import { Chip } from '@/components/Chip'
import { formatClock, zoneAbbreviation } from '@/lib/datetime'
import { formatWindow } from '@/components/turnovers/host/schedule'

/**
 * The small pieces every view of the schedule shares, so a turnover reads
 * the same in the month grid, the week and the agenda.
 */

export function StateChip({ row }: { row: Pick<ScheduleRow, 'state_label' | 'state_colour'> }) {
  return <Chip label={row.state_label} colour={row.state_colour} />
}

/** The cleaner on it, as initials; a dashed ring when nobody is. */
export function CleanerAvatar({ row, size = 'md' }: { row: ScheduleRow; size?: 'sm' | 'md' }) {
  const who = row.assignee?.name ?? row.team?.name ?? row.vendor?.name ?? null
  const letters = row.assignee?.initials ?? (who === null ? '' : who.slice(0, 2).toUpperCase())

  if (who === null) {
    return (
      <span className={`th-avatar th-avatar--${size} th-avatar--empty`} title="Nobody assigned">
        <span className="sr-only">Nobody assigned</span>
      </span>
    )
  }

  return (
    <span className={`th-avatar th-avatar--${size}`} title={who} aria-label={who} role="img">
      {letters}
    </span>
  )
}

/** "11/14" with a bar; the bar is decoration, the text is the reading. */
export function ChecklistProgress({ done, total }: { done: number; total: number }) {
  if (total === 0) return <span className="th-progress th-progress--none small muted">No checklist</span>
  const share = Math.round((done / total) * 100)

  return (
    <span className="th-progress" title={`${done} of ${total} steps done`}>
      <span className="th-progress__bar" aria-hidden>
        <span className="th-progress__fill" style={{ width: `${share}%` }} />
      </span>
      <span className="th-progress__text">
        {done}/{total}
        <span className="sr-only"> steps done</span>
      </span>
    </span>
  )
}

export function MediaCount({ count }: { count: number }) {
  if (count === 0) return null

  return (
    <span className="th-media-count" title={`${count} photo${count === 1 ? '' : 's'} or video${count === 1 ? '' : 's'}`}>
      <Camera size={13} aria-hidden />
      {count}
      <span className="sr-only"> photos or videos</span>
    </span>
  )
}

/** Same-day, tight, late checkout, early check-in, re-clean. */
export function TurnoverFlags({ row, tightMinutes }: { row: ScheduleRow; tightMinutes?: number }) {
  const tightHours = Math.round((tightMinutes ?? 240) / 60)

  return (
    <span className="th-flags">
      {row.same_day && <span className="th-flag th-flag--same-day">Same-day</span>}
      {row.tight && (
        <span className="th-flag th-flag--tight" title={`Less than ${tightHours} h between guests`}>
          Tight
        </span>
      )}
      {row.checkout?.late === true && <span className="th-flag th-flag--late">Late checkout</span>}
      {row.next_check_in?.early === true && <span className="th-flag th-flag--early">Early check-in</span>}
      {row.is_reclean && (
        <span className="th-flag th-flag--reclean">
          <RotateCcw size={11} aria-hidden /> Re-clean
        </span>
      )}
    </span>
  )
}

/** "11:00 → 15:00" on the property's clock, with its zone when asked. */
export function TurnoverTimes({ row, showZone = false }: { row: ScheduleRow; showZone?: boolean }) {
  const zone = row.timezone
  const out = row.checkout?.at ?? row.timer.scheduled_start
  const into = row.next_check_in?.at ?? null

  return (
    <span className="th-times">
      <span title="Checkout">{formatClock(out, { timeZone: zone })}</span>
      <span aria-hidden> → </span>
      <span className="sr-only"> to </span>
      <span title="Next check-in">{into === null ? 'no arrival' : formatClock(into, { timeZone: zone })}</span>
      {showZone && <span className="th-times__zone"> {zoneAbbreviation(zone, out === null ? undefined : new Date(out))}</span>}
    </span>
  )
}

export function WindowText({ row }: { row: ScheduleRow }) {
  return <span className={`th-window${row.tight ? ' th-window--tight' : ''}`}>{formatWindow(row.window_minutes)}</span>
}
