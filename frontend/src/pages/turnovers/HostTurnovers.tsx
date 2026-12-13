import { useId, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { ChevronLeft, ChevronRight } from 'lucide-react'
import { cleanerOptionsQuery, scheduleQuery, SCHEDULE_POLL_MS, type ScheduleFilters as Filters, type ScheduleRow } from '@/api/turnoverSchedule'
import { GridSkeleton, ListSkeleton, QueryState } from '@/components/QueryState'
import { Segmented } from '@/components/Segmented'
import { ScheduleFilters } from '@/components/turnovers/host/ScheduleFilters'
import { AgendaView, MonthView, WeekView } from '@/components/turnovers/host/ScheduleViews'
import { TurnoverDrawer } from '@/components/turnovers/host/TurnoverDrawer'
import { ViewAsCleaner } from '@/components/turnovers/host/ViewAsCleaner'
import {
  MAX_DAYS,
  VIEWS,
  addMonths,
  daysBetween,
  isDay,
  rangeFor,
  readView,
  startOfWeek,
  storeView,
  type ScheduleView,
} from '@/components/turnovers/host/schedule'
import { useAuth } from '@/lib/auth'
import { formatClock, formatDay, formatDayShort, formatMonth, zoneLabel } from '@/lib/datetime'
import { addCalendarDays, dateInTimezone } from '@/lib/format'
import { usePropertyOptions } from '@/lib/options'
import { TurnoversTabs } from '@/pages/turnovers/TurnoversTabs'

type Choice = Pick<Filters, 'property_ids' | 'cleaner_ids' | 'states' | 'only'>

const NO_FILTERS: Choice = { property_ids: [], cleaner_ids: [], states: [], only: null }

/**
 * The host's command view: every turnover in a month, a week or an agenda,
 * filtered by property, cleaner, state and the three quick looks, each one
 * opening into a drawer with its checklist, media, issue and what to do.
 *
 * Each turnover sits on its property's own calendar day and its times are
 * written on that property's clock. The schedule is asked again every 20
 * seconds while the page is in view: near-real-time, not live.
 *
 * A notification links here with `?date=` (the day to show) and `?task=`
 * (the turnover to open).
 */
export function HostTurnovers() {
  const { session } = useAuth()
  const userId = session?.user.id
  const organizationZone = session?.organization?.timezone ?? 'UTC'
  const today = dateInTimezone(new Date(), organizationZone)
  const [params, setParams] = useSearchParams()
  const named = params.get('date')
  const openTask = params.get('task')

  const [view, setView] = useState<ScheduleView>(() => readView(userId) ?? 'week')
  const [anchor, setAnchor] = useState(() => (isDay(named) ? named : today))
  const [agenda, setAgenda] = useState(() => {
    const from = startOfWeek(isDay(named) ? named : today)
    return { from, to: addCalendarDays(from, 6) }
  })
  const [choice, setChoice] = useState<Choice>(NO_FILTERS)

  const range = rangeFor(view, anchor, agenda)
  const rangeProblem =
    !isDay(range.from) || !isDay(range.to)
      ? 'Choose both dates.'
      : range.to < range.from
        ? 'The end comes before the start.'
        : daysBetween(range.from, range.to) + 1 > MAX_DAYS
          ? `Choose up to ${MAX_DAYS} days at a time.`
          : null

  const filters: Filters = { from: range.from, to: range.to, ...choice }
  const schedule = useQuery({ ...scheduleQuery(filters), enabled: rangeProblem === null })
  const cleaners = useQuery(cleanerOptionsQuery())
  const { options: properties } = usePropertyOptions()

  const rows = schedule.data?.data ?? []
  const meta = schedule.data?.meta
  const zones = meta?.timezones ?? []
  const showZone = zones.length > 1
  const filtered = choice.property_ids.length > 0 || choice.cleaner_ids.length > 0 || choice.states.length > 0 || choice.only !== null

  function chooseView(next: ScheduleView) {
    setView(next)
    storeView(userId, next)
    if (next === 'agenda') {
      const from = startOfWeek(anchor)
      setAgenda({ from, to: addCalendarDays(from, 6) })
    }
  }

  function step(by: -1 | 1) {
    if (view === 'month') setAnchor((day) => addMonths(day, by))
    else if (view === 'week') setAnchor((day) => addCalendarDays(day, 7 * by))
    else {
      const length = Math.max(1, daysBetween(agenda.from, agenda.to) + 1)
      setAgenda((current) => ({ from: addCalendarDays(current.from, length * by), to: addCalendarDays(current.to, length * by) }))
    }
  }

  function goToday() {
    setAnchor(today)
    if (view === 'agenda') {
      const from = startOfWeek(today)
      setAgenda({ from, to: addCalendarDays(from, 6) })
    }
  }

  function showDay(day: string) {
    setAnchor(day)
    setAgenda({ from: day, to: day })
    setView('agenda')
    storeView(userId, 'agenda')
  }

  function open(taskId: string | null) {
    const next = new URLSearchParams(params)
    if (taskId === null) next.delete('task')
    else next.set('task', taskId)
    setParams(next, { replace: true })
  }

  const onOpen = (row: ScheduleRow) => open(row.id)

  const rangeLabel =
    view === 'month'
      ? formatMonth(anchor)
      : view === 'week'
        ? `${formatDayShort(range.from)} – ${formatDay(range.to)}`
        : null

  return (
    <>
      <TurnoversTabs />
      <div className="th-page">
        <div className="page-header th-page__header">
          <div>
            <h1>Turnovers</h1>
            <div className="page-header__subtitle">
              {zones.length === 1 ? `Times in ${zoneLabel(zones[0])}` : "Each turnover on its property's own day and clock"}
              <span className="th-page__live" title={`Asked again every ${SCHEDULE_POLL_MS / 1000} seconds while this page is open`}>
                {' · '}near-real-time, refreshes every {SCHEDULE_POLL_MS / 1000} s
                {meta !== undefined && ` · updated ${formatClock(meta.polled_at, { timeZone: organizationZone })}`}
              </span>
            </div>
          </div>
          <ViewAsCleaner />
        </div>

        <div className="th-toolbar">
          <Segmented label="View" value={view} options={VIEWS} onChange={chooseView} />
          <div className="th-range" role="group" aria-label="Dates shown">
            <button type="button" className="btn btn--sm btn--ghost" onClick={() => step(-1)} aria-label="Earlier">
              <ChevronLeft size={16} aria-hidden />
            </button>
            {rangeLabel !== null ? (
              <span className="th-range__label" aria-live="polite">
                {rangeLabel}
              </span>
            ) : (
              <AgendaRange value={agenda} onChange={setAgenda} />
            )}
            <button type="button" className="btn btn--sm btn--ghost" onClick={() => step(1)} aria-label="Later">
              <ChevronRight size={16} aria-hidden />
            </button>
            <button type="button" className="btn btn--sm" onClick={goToday}>
              Today
            </button>
          </div>
        </div>

        <ScheduleFilters
          properties={properties}
          cleaners={(cleaners.data?.data ?? []).filter((cleaner) => cleaner.active)}
          value={choice}
          counts={meta?.counts}
          onChange={setChoice}
        />

        {rangeProblem !== null ? (
          <p className="notice notice--warning" role="alert">
            {rangeProblem}
          </p>
        ) : (
          <QueryState
            isLoading={schedule.isLoading}
            error={schedule.error}
            isEmpty={view === 'agenda' && rows.length === 0}
            emptyTitle={filtered ? 'No turnovers match these filters' : 'No turnovers in these dates'}
            emptyBody={filtered ? 'Clear a filter to see more.' : 'Nobody checks out in this range.'}
            skeleton={view === 'month' ? <GridSkeleton rows={5} columns={7} /> : <ListSkeleton rows={5} />}
          >
            {meta?.truncated === true && (
              <p className="notice notice--warning small">There are more turnovers than one page shows. Narrow the dates or filters.</p>
            )}
            {view === 'month' && (
              <MonthView
                from={range.from}
                to={range.to}
                month={anchor.slice(0, 7)}
                today={today}
                rows={rows}
                onOpen={onOpen}
                onShowDay={showDay}
              />
            )}
            {view === 'week' && (
              <WeekView from={range.from} to={range.to} today={today} rows={rows} showZone={showZone} onOpen={onOpen} />
            )}
            {view === 'agenda' && (
              <AgendaView rows={rows} today={today} showZone={showZone} tightMinutes={meta?.tight_minutes ?? 240} onOpen={onOpen} />
            )}
          </QueryState>
        )}
      </div>

      {openTask !== null && (
        <TurnoverDrawer
          key={openTask}
          taskId={openTask}
          tightMinutes={meta?.tight_minutes ?? 240}
          onOpenTask={(taskId) => open(taskId)}
          onClose={() => open(null)}
        />
      )}
    </>
  )
}

function AgendaRange({ value, onChange }: { value: { from: string; to: string }; onChange: (next: { from: string; to: string }) => void }) {
  const id = useId()

  return (
    <span className="th-range__dates">
      <label className="sr-only" htmlFor={`${id}-from`}>
        From
      </label>
      <input id={`${id}-from`} type="date" value={value.from} onChange={(event) => onChange({ ...value, from: event.target.value })} />
      <span aria-hidden>–</span>
      <label className="sr-only" htmlFor={`${id}-to`}>
        To
      </label>
      <input id={`${id}-to`} type="date" value={value.to} min={value.from} onChange={(event) => onChange({ ...value, to: event.target.value })} />
    </span>
  )
}
