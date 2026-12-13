import { useCallback, useEffect, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import {
  EMPTY_DRAFT,
  turnoversQuery,
  type MarkReadyResponse,
  type ReadyDraft,
  type Turnover,
  type TurnoverDay,
  type TurnoverSelection,
} from '@/api/turnovers'
import { QueryState } from '@/components/QueryState'
import { Segmented } from '@/components/Segmented'
import { MarkReadySheet } from '@/components/turnovers/MarkReadySheet'
import { TurnoverCard } from '@/components/turnovers/TurnoverCard'
import { forgetPreview } from '@/components/turnovers/draft'
import { formatDay, zoneLabel } from '@/lib/datetime'
import { toast } from '@/lib/toast'

const DAYS: { value: TurnoverDay; label: string }[] = [
  { value: 'yesterday', label: 'Yesterday' },
  { value: 'today', label: 'Today' },
  { value: 'tomorrow', label: 'Tomorrow' },
]

const TITLES: Record<TurnoverDay, string> = {
  yesterday: "Yesterday's turnovers",
  today: "Today's turnovers",
  tomorrow: "Tomorrow's turnovers",
}

/**
 * Today's turnovers: the cleaner's morning on a phone.
 *
 * One column of cards, one per departure, each with the next arrival, the
 * time in between, what changed, what to know, and "Mark unit ready". Built
 * for a 360–430px screen held in one hand; on a desktop it is the same
 * column, centred.
 *
 * "Today" is each property's own day, so a portfolio across time zones shows
 * each place's today at once. A notification links here with a named date
 * (`?date=`) and the clean it is about (`?task=`), which is drawn out.
 */
export function TodayTurnovers() {
  const queryClient = useQueryClient()
  const [params, setParams] = useSearchParams()

  const named = params.get('date')
  const date = named !== null && /^\d{4}-\d{2}-\d{2}$/.test(named) ? named : null
  const asked = params.get('day')
  const day: TurnoverDay = asked === 'yesterday' || asked === 'tomorrow' ? asked : 'today'
  const focusTask = params.get('task')
  const selection: TurnoverSelection = date !== null ? { date } : { day }

  const turnovers = useQuery(turnoversQuery(selection))
  const data = turnovers.data
  const cards = data?.data ?? []
  const meta = data?.meta

  // Kept per clean, here rather than in the sheet: closing it, or a failed
  // upload, keeps every photo chosen.
  const [drafts, setDrafts] = useState<Record<string, ReadyDraft>>({})
  const [openTaskId, setOpenTaskId] = useState<string | null>(null)
  const open = cards.find((card) => card.task !== null && card.task.id === openTaskId) ?? null

  const updateDraft = useCallback(
    (taskId: string) => (change: (current: ReadyDraft) => ReadyDraft) =>
      setDrafts((all) => ({ ...all, [taskId]: change(all[taskId] ?? EMPTY_DRAFT) })),
    [],
  )

  const closeSheet = useCallback(() => setOpenTaskId(null), [])

  function done(taskId: string, result: MarkReadyResponse) {
    drafts[taskId]?.photos.forEach(forgetPreview)
    setDrafts((all) => {
      const rest = { ...all }
      delete rest[taskId]
      return rest
    })
    setOpenTaskId(null)
    toast(result.already_ready ? 'This unit was already marked ready' : 'Unit marked ready', {
      body: result.already_ready ? 'Nothing was sent twice.' : 'The team has been told in Habitat.',
    })
    void queryClient.invalidateQueries({ queryKey: ['turnovers'] })
    void queryClient.invalidateQueries({ queryKey: ['task-board'] })
  }

  // From a notification: bring the clean it is about into view.
  useEffect(() => {
    if (focusTask === null || cards.length === 0) return
    document.getElementById(`turnover-task-${focusTask}`)?.scrollIntoView({ block: 'center', behavior: 'smooth' })
  }, [focusTask, cards.length])

  function chooseDay(next: TurnoverDay) {
    setParams(next === 'today' ? {} : { day: next }, { replace: true })
  }

  const singleZone = meta !== undefined && meta.timezones.length === 1 ? meta.timezones[0] : null
  const readyCount = cards.filter((card) => card.task?.ready != null).length
  const sameDay = cards.filter((card) => card.next_arrival?.same_day === true).length

  return (
    <div className="turnovers-page">
      <div className="page-header turnovers-page__header">
        <div>
          <h1>{date !== null ? 'Turnovers' : TITLES[day]}</h1>
          <div className="page-header__subtitle">
            {meta === undefined ? (
              'Loading…'
            ) : (
              <>
                {meta.dates.length <= 1
                  ? formatDay(meta.dates[0] ?? date)
                  : `${meta.dates.map((each) => formatDay(each)).join(' / ')} · each property's own day`}
                {singleZone !== undefined && singleZone !== null && <> · times in {zoneLabel(singleZone)}</>}
              </>
            )}
          </div>
        </div>
      </div>

      <div className="turnovers-page__controls">
        {date === null ? (
          <Segmented label="Which day" value={day} options={DAYS} onChange={chooseDay} />
        ) : (
          <p className="turnovers-page__named small">
            Showing {formatDay(date)}.{' '}
            <button type="button" className="btn btn--ghost btn--sm" onClick={() => chooseDay('today')}>
              Back to today
            </button>
          </p>
        )}
        {cards.length > 0 && (
          <p className="small muted turnovers-page__summary" aria-live="polite">
            {cards.length} {cards.length === 1 ? 'turnover' : 'turnovers'} · {readyCount} ready
            {sameDay > 0 && ` · ${sameDay} same-day`}
          </p>
        )}
      </div>

      <QueryState
        isLoading={turnovers.isLoading}
        error={turnovers.error}
        isEmpty={cards.length === 0}
        emptyTitle="No turnovers"
        emptyBody={
          meta?.sees_all === false
            ? 'No clean on this day has been given to you.'
            : 'Nobody checks out on this day.'
        }
      >
        <div className="turnovers">
          {cards.map((card) => (
            <TurnoverCard
              key={card.id}
              turnover={card}
              showZone={singleZone === null}
              highlighted={card.task !== null && card.task.id === focusTask}
              onMarkReady={(turnover: Turnover) => setOpenTaskId(turnover.task?.id ?? null)}
            />
          ))}
        </div>
      </QueryState>

      {open !== null && open.task !== null && (
        <MarkReadySheet
          key={open.task.id}
          turnover={open}
          task={open.task}
          draft={drafts[open.task.id] ?? EMPTY_DRAFT}
          onDraftChange={updateDraft(open.task.id)}
          photosNotice={meta?.photos_notice ?? null}
          onClose={closeSheet}
          onDone={(result) => done(open.task?.id ?? result.data.id, result)}
        />
      )}
    </div>
  )
}
