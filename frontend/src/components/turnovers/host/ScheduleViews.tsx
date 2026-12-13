import type { ScheduleRow } from '@/api/turnoverSchedule'
import { formatDay, formatDayShort, weekdayNames } from '@/lib/datetime'
import {
  ChecklistProgress,
  CleanerAvatar,
  MediaCount,
  StateChip,
  TurnoverFlags,
  TurnoverTimes,
  WindowText,
} from '@/components/turnovers/host/TurnoverBits'
import { describe, eachDay, placeOf } from '@/components/turnovers/host/schedule'

/**
 * The three ways to read the schedule. Each draws the same rows; each
 * turnover is a button that opens its drawer.
 */

type Open = (row: ScheduleRow) => void

function byDay(rows: ScheduleRow[]): Map<string, ScheduleRow[]> {
  const days = new Map<string, ScheduleRow[]>()
  for (const row of rows) {
    if (row.day === null) continue
    const list = days.get(row.day) ?? []
    list.push(row)
    days.set(row.day, list)
  }

  return days
}

/** In time order on the day: checkout first, then when the work starts. */
function inOrder(rows: ScheduleRow[]): ScheduleRow[] {
  const key = (row: ScheduleRow) => row.checkout?.at ?? row.timer.scheduled_start ?? ''

  return [...rows].sort((a, b) => key(a).localeCompare(key(b)))
}

const SHOWN_PER_DAY = 3

/** Month: whole weeks, Monday first; a chip per turnover in the state's colour. */
export function MonthView({
  from,
  to,
  month,
  today,
  rows,
  onOpen,
  onShowDay,
}: {
  from: string
  to: string
  /** "2026-12": days outside it are drawn faded. */
  month: string
  today: string
  rows: ScheduleRow[]
  onOpen: Open
  onShowDay: (day: string) => void
}) {
  const days = eachDay(from, to)
  const grouped = byDay(rows)
  const names = weekdayNames(1)

  return (
    <div className="th-month">
      <div className="th-month__head" aria-hidden>
        {names.map((name) => (
          <span key={name} className="th-month__weekday">
            {name}
          </span>
        ))}
      </div>
      <ol className="th-month__grid" aria-label="Turnovers by day">
        {days.map((day) => {
          const list = inOrder(grouped.get(day) ?? [])
          const extra = list.length - SHOWN_PER_DAY
          const outside = !day.startsWith(month)

          return (
            <li
              key={day}
              aria-label={`${formatDay(day)}: ${list.length} ${list.length === 1 ? 'turnover' : 'turnovers'}`}
              className={`th-month__day${outside ? ' th-month__day--outside' : ''}${day === today ? ' th-month__day--today' : ''}`}
            >
              <span className="th-month__date" aria-hidden>
                {Number(day.slice(8))}
              </span>
              <div className="th-month__chips">
                {list.slice(0, SHOWN_PER_DAY).map((row) => (
                  <button
                    key={row.id}
                    type="button"
                    className={`th-mchip th-mchip--${row.state_colour}`}
                    onClick={() => onOpen(row)}
                    aria-label={describe(row)}
                    title={describe(row)}
                  >
                    <span className="th-mchip__dot" aria-hidden />
                    <span className="th-mchip__name">{row.property.name}</span>
                    {row.same_day && (
                      <span className="th-mchip__badge" title="Same-day">
                        SD
                      </span>
                    )}
                    <span className="th-mchip__who">{row.assignee?.initials ?? '—'}</span>
                  </button>
                ))}
                {extra > 0 && (
                  <button type="button" className="th-month__more" onClick={() => onShowDay(day)}>
                    +{extra} more
                  </button>
                )}
              </div>
            </li>
          )
        })}
      </ol>
    </div>
  )
}

/** Week: seven columns, each a day of cards in time order. */
export function WeekView({
  from,
  to,
  today,
  rows,
  showZone,
  onOpen,
}: {
  from: string
  to: string
  today: string
  rows: ScheduleRow[]
  showZone: boolean
  onOpen: Open
}) {
  const days = eachDay(from, to)
  const grouped = byDay(rows)

  return (
    <div className="th-week">
      {days.map((day) => {
        const list = inOrder(grouped.get(day) ?? [])

        return (
          <section key={day} className={`th-week__day${day === today ? ' th-week__day--today' : ''}`} aria-label={formatDay(day)}>
            <h3 className="th-week__heading">
              {formatDayShort(day)}
              {list.length > 0 && <span className="th-week__count">{list.length}</span>}
            </h3>
            {list.length === 0 ? (
              <p className="th-week__empty small muted">No turnovers</p>
            ) : (
              <ul className="th-week__list">
                {list.map((row) => (
                  <li key={row.id}>
                    <button type="button" className="th-card" onClick={() => onOpen(row)} aria-label={describe(row)}>
                      <span className="th-card__top">
                        <TurnoverTimes row={row} showZone={showZone} />
                        <CleanerAvatar row={row} size="sm" />
                      </span>
                      <span className="th-card__place">{placeOf(row)}</span>
                      <TurnoverFlags row={row} />
                      <span className="th-card__bottom">
                        <StateChip row={row} />
                        <ChecklistProgress done={row.checklist.done} total={row.checklist.total} />
                      </span>
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </section>
        )
      })}
    </div>
  )
}

/** Agenda: each day's turnovers as rows with everything a host scans for. */
export function AgendaView({
  rows,
  today,
  showZone,
  tightMinutes,
  onOpen,
}: {
  rows: ScheduleRow[]
  today: string
  showZone: boolean
  tightMinutes: number
  onOpen: Open
}) {
  const grouped = [...byDay(rows).entries()].sort(([a], [b]) => a.localeCompare(b))

  return (
    <div className="th-agenda">
      {grouped.map(([day, list]) => (
        <section key={day} className="th-agenda__day" aria-label={formatDay(day)}>
          <h3 className="th-agenda__heading">
            {formatDay(day)}
            {day === today && <span className="th-agenda__today">Today</span>}
            <span className="th-agenda__count small muted">
              {list.length} {list.length === 1 ? 'turnover' : 'turnovers'}
            </span>
          </h3>
          <ul className="th-agenda__list">
            {inOrder(list).map((row) => (
              <li key={row.id}>
                <button type="button" className="th-row" onClick={() => onOpen(row)} aria-label={describe(row)}>
                  <span className="th-row__when">
                    <TurnoverTimes row={row} showZone={showZone} />
                    <WindowText row={row} />
                  </span>
                  <span className="th-row__what">
                    <span className="th-row__place">{placeOf(row)}</span>
                    <TurnoverFlags row={row} tightMinutes={tightMinutes} />
                    {row.issue_summary !== null && <span className="th-row__issue small">{row.issue_summary}</span>}
                  </span>
                  <span className="th-row__who">
                    <CleanerAvatar row={row} />
                    <span className="th-row__name small">{row.assignee?.name ?? row.team?.name ?? row.vendor?.name ?? 'Nobody yet'}</span>
                  </span>
                  <span className="th-row__state">
                    <StateChip row={row} />
                    <span className="th-row__meters">
                      <ChecklistProgress done={row.checklist.done} total={row.checklist.total} />
                      <MediaCount count={row.media_count} />
                    </span>
                  </span>
                </button>
              </li>
            ))}
          </ul>
        </section>
      ))}
    </div>
  )
}
