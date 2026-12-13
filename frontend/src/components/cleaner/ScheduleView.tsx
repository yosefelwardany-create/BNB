import type { CleanerTurnover } from '@/api/cleaner'
import { CleanerCard } from '@/components/cleaner/CleanerCard'
import { byDay, dayHeading } from '@/components/cleaner/portal'
import { addCalendarDays } from '@/lib/format'

/**
 * The next fourteen days, a heading per day that has work.
 */
export function ScheduleView({
  turnovers,
  today,
  days = 14,
  showZone,
  onOpen,
}: {
  turnovers: CleanerTurnover[]
  today: string
  days?: number
  showZone: boolean
  onOpen: (turnover: CleanerTurnover) => void
}) {
  const last = addCalendarDays(today, days)
  const groups = byDay(turnovers.filter((turnover) => turnover.date >= today && turnover.date <= last))

  if (groups.length === 0) {
    return <p className="cleaner-empty">Nothing given to you in the next {days} days.</p>
  }

  return (
    <div className="cleaner-days">
      {groups.map(([date, list]) => (
        <section key={date} className="cleaner-day" aria-label={dayHeading(date, today)}>
          <h2 className="cleaner-day__heading">
            {dayHeading(date, today)} <span className="muted small">· {list.length}</span>
          </h2>
          <div className="cleaner-cards">
            {list.map((turnover) => (
              <CleanerCard key={turnover.id} turnover={turnover} showZone={showZone} onOpen={onOpen} />
            ))}
          </div>
        </section>
      ))}
    </div>
  )
}
