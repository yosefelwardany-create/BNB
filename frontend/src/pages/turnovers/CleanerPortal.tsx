import { useCallback, useEffect, useState } from 'react'
import { useIsMutating, useQuery } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { CalendarDays, ListChecks, Sun } from 'lucide-react'
import { cleanerTurnoversQuery, SAMPLE, type CleanerTurnover } from '@/api/cleaner'
import { EMPTY_DRAFT, type ReadyDraft } from '@/api/turnovers'
import { QueryState } from '@/components/QueryState'
import { Segmented } from '@/components/Segmented'
import { CalendarView } from '@/components/cleaner/CalendarView'
import { CleanerCard } from '@/components/cleaner/CleanerCard'
import { PortalHeader } from '@/components/cleaner/PortalHeader'
import { PreviewBanner } from '@/components/cleaner/PreviewBanner'
import { ScheduleView } from '@/components/cleaner/ScheduleView'
import { TurnoverSheet } from '@/components/cleaner/TurnoverSheet'
import { usePortalChecklist } from '@/components/cleaner/usePortalChecklist'
import { forgetPreview } from '@/components/turnovers/draft'
import { useAuth } from '@/lib/auth'
import { useMinute, useToday } from '@/lib/useNow'

type View = 'today' | 'schedule' | 'calendar'

const VIEWS: { value: View; label: string; icon: typeof Sun }[] = [
  { value: 'today', label: 'Today', icon: Sun },
  { value: 'schedule', label: 'Schedule', icon: ListChecks },
  { value: 'calendar', label: 'Calendar', icon: CalendarDays },
]

/**
 * The cleaner portal: a cleaner's own turnovers on a phone.
 *
 * Today's cleans as cards, the next two weeks, and a month; a turnover opens
 * full screen with the way in, the times, the checklist and its proof, and
 * the one button that moves the clean along. Built for a 360–430px screen
 * held in one hand; on a desktop the same column, centred.
 *
 * `viewAs` is set only for a host previewing a cleaner's view: a user id, or
 * `sample` for a made-up cleaner. The server answers as that cleaner would be
 * answered and refuses every change; here every button that would change
 * something is off and says why. In the sample, the checklist still ticks on
 * this screen, to show how it feels.
 */
export function CleanerPortal({ viewAs }: { viewAs: string | null }) {
  const { session } = useAuth()
  const [params, setParams] = useSearchParams()
  const [view, setView] = useState<View>('today')
  const [openId, setOpenId] = useState<string | null>(() => params.get('task'))
  const [drafts, setDrafts] = useState<Record<string, ReadyDraft>>({})
  const list = useQuery(cleanerTurnoversQuery(viewAs))
  const checklist = usePortalChecklist()
  const mutating = useIsMutating()
  const now = useMinute()

  const meta = list.data?.meta
  const turnovers = list.data?.data ?? []
  const timezone = meta?.timezone ?? session?.organization?.timezone ?? 'UTC'
  const localToday = useToday(timezone)
  const today = meta?.today ?? localToday
  const preview = viewAs !== null
  const sample = viewAs === SAMPLE
  const zones = new Set(turnovers.map((turnover) => turnover.timezone))
  const showZone = zones.size > 1 || (zones.size === 1 && !zones.has(timezone))

  const sync = checklist.sync === 'offline' ? 'offline' : checklist.sync === 'saving' || mutating > 0 ? 'saving' : 'saved'

  // A tapped notification changes the address while the portal is already on
  // screen (it is a cleaner's only page), so follow the link each time it
  // names a turnover, not only on the first render.
  const linked = params.get('task')
  const [followed, setFollowed] = useState(linked)
  if (linked !== followed) {
    setFollowed(linked)
    if (linked !== null) setOpenId(linked)
  }

  const open = useCallback((turnover: CleanerTurnover) => setOpenId(turnover.id), [])
  const close = useCallback(() => {
    setOpenId(null)
    // Forget the link once its sheet is closed, so the same notice opens it again.
    setParams(
      (current) => {
        if (!current.has('task')) return current
        const next = new URLSearchParams(current)
        next.delete('task')
        return next
      },
      { replace: true },
    )
  }, [setParams])

  // From a link to one clean: bring its card into view as well.
  useEffect(() => {
    if (openId === null) return
    document.getElementById(`cleaner-turnover-${openId}`)?.scrollIntoView?.({ block: 'center' })
  }, [openId])

  const todays = turnovers.filter((turnover) => turnover.date === today)
  const leftOver = turnovers.filter(
    (turnover) => turnover.date < today && turnover.ready === null && turnover.state !== 'cancelled' && turnover.state !== 'ready',
  )

  const updateDraft = useCallback(
    (id: string) => (change: (current: ReadyDraft) => ReadyDraft) =>
      setDrafts((all) => ({ ...all, [id]: change(all[id] ?? EMPTY_DRAFT) })),
    [],
  )

  function draftDone(id: string) {
    drafts[id]?.photos.forEach(forgetPreview)
    setDrafts((all) => {
      const rest = { ...all }
      delete rest[id]
      return rest
    })
  }

  return (
    <div className={`cleaner-portal${preview ? ' cleaner-portal--preview' : ''}`}>
      {preview && <PreviewBanner preview={meta?.preview} sample={sample} />}

      <PortalHeader
        firstName={meta?.cleaner.first_name ?? (preview ? null : (session?.user.first_name ?? null))}
        today={meta === undefined ? null : today}
        timezone={meta?.timezone ?? null}
        now={now}
        sync={sync}
        preview={preview}
      />

      <div className="cleaner-portal__views">
        <Segmented label="View" value={view} options={VIEWS} onChange={setView} />
      </div>

      {view === 'calendar' ? (
        <CalendarView viewAs={viewAs} today={today} showZone={showZone} onOpen={open} />
      ) : (
        <QueryState isLoading={list.isLoading} error={list.error}>
          {view === 'today' ? (
            <div className="cleaner-days">
              {leftOver.length > 0 && (
                <section className="cleaner-day" aria-label="Still open from before today">
                  <h2 className="cleaner-day__heading">Still open from before today</h2>
                  <div className="cleaner-cards">
                    {leftOver.map((turnover) => (
                      <CleanerCard key={turnover.id} turnover={turnover} showZone={showZone} onOpen={open} />
                    ))}
                  </div>
                </section>
              )}
              <section className="cleaner-day" aria-label="Today">
                {todays.length > 0 && (
                  <p className="cleaner-day__summary small muted" aria-live="polite">
                    {todays.length} {todays.length === 1 ? 'turnover' : 'turnovers'} today ·{' '}
                    {todays.filter((turnover) => turnover.ready !== null).length} ready
                    {todays.some((turnover) => turnover.next_check_in?.same_day) &&
                      ` · ${todays.filter((turnover) => turnover.next_check_in?.same_day).length} same-day`}
                  </p>
                )}
                {todays.length === 0 ? (
                  <p className="cleaner-empty">No turnover given to you today.</p>
                ) : (
                  <div className="cleaner-cards">
                    {todays.map((turnover) => (
                      <CleanerCard key={turnover.id} turnover={turnover} showZone={showZone} onOpen={open} />
                    ))}
                  </div>
                )}
              </section>
            </div>
          ) : (
            <ScheduleView turnovers={turnovers} today={today} showZone={showZone} onOpen={open} />
          )}
        </QueryState>
      )}

      {openId !== null && (
        <TurnoverSheet
          key={openId}
          id={openId}
          viewAs={viewAs}
          meta={meta}
          checklist={checklist}
          draft={drafts[openId] ?? EMPTY_DRAFT}
          onDraftChange={updateDraft(openId)}
          onDraftDone={() => draftDone(openId)}
          onClose={close}
        />
      )}
    </div>
  )
}
