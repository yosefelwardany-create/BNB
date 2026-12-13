import { useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight } from 'lucide-react'
import { cleanerTurnoversQuery, type CleanerTurnover } from '@/api/cleaner'
import { QueryState } from '@/components/QueryState'
import { CleanerCard } from '@/components/cleaner/CleanerCard'
import { dayHeading } from '@/components/cleaner/portal'
import { formatDay, formatMonth, weekdayNames } from '@/lib/datetime'
import { addCalendarDays } from '@/lib/format'
import { addMonths, monthOf, monthWeeks, WEEK_STARTS_ON } from '@/pages/calendar/reach'

/**
 * A month at a glance: a dot for each day with work. Tap a day to list it.
 */
export function CalendarView({
  viewAs,
  today,
  showZone,
  onOpen,
}: {
  viewAs: string | null
  today: string
  showZone: boolean
  onOpen: (turnover: CleanerTurnover) => void
}) {
  const [month, setMonth] = useState(() => monthOf(today))
  const [chosen, setChosen] = useState<string>(today)
  const to = addCalendarDays(addMonths(month, 1), -1)
  const list = useQuery(cleanerTurnoversQuery(viewAs, { from: month, to }))
  const turnovers = useMemo(() => list.data?.data ?? [], [list.data])
  const weeks = monthWeeks(month, WEEK_STARTS_ON)
  const weekdays = weekdayNames(WEEK_STARTS_ON)

  const counts = useMemo(() => {
    const map = new Map<string, number>()
    for (const turnover of turnovers) map.set(turnover.date, (map.get(turnover.date) ?? 0) + 1)
    return map
  }, [turnovers])

  const onDay = turnovers.filter((turnover) => turnover.date === chosen)

  function move(by: number) {
    const next = addMonths(month, by)
    setMonth(next)
    setChosen(monthOf(today) === next ? today : next)
  }

  return (
    <div className="cleaner-calendar">
      <div className="cleaner-calendar__bar">
        <button type="button" className="btn btn--ghost btn--sm" aria-label="Previous month" onClick={() => move(-1)}>
          <ChevronLeft size={18} aria-hidden />
        </button>
        <h2 className="cleaner-calendar__month">{formatMonth(month)}</h2>
        <button type="button" className="btn btn--ghost btn--sm" aria-label="Next month" onClick={() => move(1)}>
          <ChevronRight size={18} aria-hidden />
        </button>
      </div>

      <table className="cleaner-month" aria-label={formatMonth(month)}>
        <thead>
          <tr>
            {weekdays.map((name) => (
              <th key={name} scope="col">
                {name}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {weeks.map((week, index) => (
            <tr key={index}>
              {week.map((date, position) => {
                if (date === null) return <td key={`blank-${position}`} />
                const count = counts.get(date) ?? 0
                const classes = [
                  'cleaner-month__day',
                  date === today ? 'cleaner-month__day--today' : '',
                  date === chosen ? 'cleaner-month__day--chosen' : '',
                  count > 0 ? 'cleaner-month__day--busy' : '',
                ]
                  .filter(Boolean)
                  .join(' ')

                return (
                  <td key={date}>
                    <button
                      type="button"
                      className={classes}
                      aria-pressed={date === chosen}
                      aria-label={`${formatDay(date)}: ${count === 0 ? 'nothing' : `${count} ${count === 1 ? 'turnover' : 'turnovers'}`}`}
                      onClick={() => setChosen(date)}
                    >
                      <span>{Number(date.slice(8))}</span>
                      {count > 0 && <span className="cleaner-month__dot">{count}</span>}
                    </button>
                  </td>
                )
              })}
            </tr>
          ))}
        </tbody>
      </table>

      <QueryState isLoading={list.isLoading} error={list.error}>
        <section className="cleaner-day" aria-label={dayHeading(chosen, today)}>
          <h2 className="cleaner-day__heading">{dayHeading(chosen, today)}</h2>
          {onDay.length === 0 ? (
            <p className="cleaner-empty">Nothing on this day.</p>
          ) : (
            <div className="cleaner-cards">
              {onDay.map((turnover) => (
                <CleanerCard key={turnover.id} turnover={turnover} showZone={showZone} onOpen={onOpen} />
              ))}
            </div>
          )}
        </section>
      </QueryState>
    </div>
  )
}
