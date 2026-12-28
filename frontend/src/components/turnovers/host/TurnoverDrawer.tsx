import { useEffect, useId, useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { CircleCheck, CircleMinus, CircleX, Circle, PackageOpen, RotateCcw, TriangleAlert, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import {
  clearIssue,
  refreshSchedule,
  requestReclean,
  resolveSupplyFlag,
  turnoverDetailQuery,
  type ChecklistRoom,
  type ChecklistStep,
  type TurnoverDetail,
} from '@/api/turnoverSchedule'
import { CHECK_COLOUR, KIND_LABEL } from '@/components/photo-checks/status'
import { QueryState } from '@/components/QueryState'
import { ConfirmDialog } from '@/components/turnovers/host/ConfirmDialog'
import { MediaGallery } from '@/components/turnovers/host/MediaGallery'
import { ReassignPicker } from '@/components/turnovers/host/ReassignPicker'
import {
  ChecklistProgress,
  CleanerAvatar,
  StateChip,
  TurnoverFlags,
  TurnoverTimes,
  WindowText,
} from '@/components/turnovers/host/TurnoverBits'
import { placeOf } from '@/components/turnovers/host/schedule'
import { formatClock, formatCountdown, formatDay, formatMoment, zoneLabel } from '@/lib/datetime'
import { toast } from '@/lib/toast'

const PROOF_LABELS: Record<ChecklistStep['proof'], string | null> = {
  none: null,
  photo: 'Photo',
  video: 'Video',
  any: 'Photo or video',
}

/**
 * One turnover, opened from the schedule: a side drawer on a desktop, a
 * bottom sheet on a phone. It keeps itself current while open.
 */
export function TurnoverDrawer({
  taskId,
  tightMinutes,
  onOpenTask,
  onClose,
}: {
  taskId: string
  tightMinutes: number
  onOpenTask: (taskId: string) => void
  onClose: () => void
}) {
  const id = useId()
  const closeButton = useRef<HTMLButtonElement>(null)
  const detail = useQuery(turnoverDetailQuery(taskId))
  const turnover = detail.data?.data

  useEffect(() => {
    closeButton.current?.focus()
  }, [taskId])

  useEffect(() => {
    const overflow = document.body.style.overflow
    document.body.style.overflow = 'hidden'

    return () => {
      document.body.style.overflow = overflow
    }
  }, [])

  return (
    <div className="drawer-backdrop th-drawer-backdrop" role="presentation" onClick={onClose}>
      <aside
        className="drawer th-drawer"
        role="dialog"
        aria-modal="true"
        aria-labelledby={`${id}-title`}
        onClick={(event) => event.stopPropagation()}
        onKeyDown={(event) => {
          // A confirm dialog open on top handles its own Escape.
          if (event.key === 'Escape' && !event.defaultPrevented) {
            event.stopPropagation()
            onClose()
          }
        }}
      >
        <header className="drawer__header row th-drawer__header">
          <div className="th-drawer__title">
            <h2 id={`${id}-title`}>{turnover === undefined ? 'Turnover' : placeOf(turnover)}</h2>
            {turnover !== undefined && (
              <p className="small muted">
                {turnover.day === null ? turnover.reference : `${formatDay(turnover.day)} · ${turnover.reference}`}
              </p>
            )}
          </div>
          {turnover !== undefined && <StateChip row={turnover} />}
          <button ref={closeButton} type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close">
            <X size={18} aria-hidden />
          </button>
        </header>

        <div className="drawer__body">
          <QueryState isLoading={detail.isLoading} error={detail.error} skeleton={<DrawerSkeleton />}>
            {turnover !== undefined && (
              <DrawerBody turnover={turnover} tightMinutes={tightMinutes} onOpenTask={onOpenTask} />
            )}
          </QueryState>
        </div>

        {turnover?.can.reclean === true && (
          <footer className="drawer__footer row th-drawer__footer">
            <RecleanButton turnover={turnover} onOpenTask={onOpenTask} />
          </footer>
        )}
      </aside>
    </div>
  )
}

function DrawerSkeleton() {
  return (
    <div className="skeleton-block th-drawer__skeleton" aria-busy="true">
      <span className="sr-only">Loading…</span>
      {[0.9, 0.6, 0.75, 0.5, 0.85].map((width, index) => (
        <span key={index} className="skeleton" style={{ width: `${width * 100}%`, height: 14 }} aria-hidden />
      ))}
    </div>
  )
}

function DrawerBody({
  turnover,
  tightMinutes,
  onOpenTask,
}: {
  turnover: TurnoverDetail
  tightMinutes: number
  onOpenTask: (taskId: string) => void
}) {
  const zone = turnover.timezone
  const timer = turnover.timer

  return (
    <>
      <section className="th-drawer__section" aria-label="Between guests">
        <div className="th-drawer__times">
          <TurnoverTimes row={turnover} />
          <WindowText row={turnover} />
        </div>
        <TurnoverFlags row={turnover} tightMinutes={tightMinutes} />
        <p className="small muted">
          Times in {zoneLabel(zone)}
          {turnover.next_check_in?.guest_first_name != null && ` · next guest ${turnover.next_check_in.guest_first_name}`}
        </p>
        {turnover.reclean !== null && (
          <button type="button" className="th-link" onClick={() => onOpenTask(turnover.reclean?.id ?? '')}>
            <RotateCcw size={13} aria-hidden /> Re-clean {turnover.reclean.reference} · {turnover.reclean.state_label}
          </button>
        )}
        {turnover.reclean_of !== null && (
          <button type="button" className="th-link" onClick={() => onOpenTask(turnover.reclean_of?.id ?? '')}>
            <RotateCcw size={13} aria-hidden /> A re-clean of {turnover.reclean_of.reference}
          </button>
        )}
      </section>

      {(turnover.issue_summary !== null || turnover.blocked_reason !== null) && <IssueBlock turnover={turnover} />}

      <section className="th-drawer__section" aria-labelledby={`cleaner-${turnover.id}`}>
        <h3 id={`cleaner-${turnover.id}`} className="th-drawer__heading">
          Cleaner
        </h3>
        <div className="row th-drawer__who">
          <CleanerAvatar row={turnover} />
          <span>{turnover.assignee?.name ?? turnover.team?.name ?? turnover.vendor?.name ?? 'Nobody yet'}</span>
        </div>
        {turnover.can.reassign && (
          <details className="th-drawer__reassign" open={turnover.assignee === null}>
            <summary className="btn btn--sm">{turnover.assignee === null ? 'Assign' : 'Reassign'}</summary>
            <ReassignPicker turnover={turnover} />
          </details>
        )}
      </section>

      <section className="th-drawer__section" aria-labelledby={`timer-${turnover.id}`}>
        <h3 id={`timer-${turnover.id}`} className="th-drawer__heading">
          Timer
        </h3>
        <dl className="th-timer">
          {timer.estimated_minutes !== null && (
            <>
              <dt>Expected to take</dt>
              <dd>{timer.estimated_minutes} min</dd>
            </>
          )}
          {timer.started_at !== null && (
            <>
              <dt>Started</dt>
              <dd>{formatClock(timer.started_at, { timeZone: zone })}</dd>
            </>
          )}
          {timer.completed_at !== null ? (
            <>
              <dt>Finished</dt>
              <dd>
                {formatClock(timer.completed_at, { timeZone: zone })}
                {timer.actual_minutes !== null && ` · took ${timer.actual_minutes} min`}
              </dd>
            </>
          ) : (
            timer.due_at !== null && (
              <>
                <dt>Due</dt>
                <dd>
                  {formatMoment(timer.due_at, { timeZone: zone })} · {formatCountdown(timer.due_at)}
                </dd>
              </>
            )
          )}
        </dl>
        {turnover.ready !== null && (
          <p className="small">
            Marked ready {formatMoment(turnover.ready.at, { timeZone: zone })}
            {turnover.ready.by_name !== null && ` by ${turnover.ready.by_name}`}
            {turnover.ready.note !== null && ` · “${turnover.ready.note}”`}
          </p>
        )}
      </section>

      <section className="th-drawer__section" aria-labelledby={`checklist-${turnover.id}`}>
        <h3 id={`checklist-${turnover.id}`} className="th-drawer__heading">
          Checklist <ChecklistProgress done={turnover.checklist.done} total={turnover.checklist.total} />
        </h3>
        {turnover.sections.length === 0 ? (
          <p className="small muted th-empty-line">This clean has no checklist.</p>
        ) : (
          turnover.sections.map((room) => <Room key={room.name} room={room} />)
        )}
      </section>

      {turnover.photo_checks.length > 0 && (
        <section className="th-drawer__section" aria-labelledby={`photo-checks-${turnover.id}`}>
          <h3 id={`photo-checks-${turnover.id}`} className="th-drawer__heading">
            Photo checks
          </h3>
          <ul className="pc-history">
            {turnover.photo_checks.map((check) => (
              <li key={check.id}>
                <Link to={`/turnovers/photo-checks?check=${check.id}`}>{KIND_LABEL[check.kind]}</Link>
                <span className={`chip chip--${CHECK_COLOUR[check.status]}`}>{check.status_label}</span>
              </li>
            ))}
          </ul>
        </section>
      )}

      <section className="th-drawer__section" aria-labelledby={`media-${turnover.id}`}>
        <h3 id={`media-${turnover.id}`} className="th-drawer__heading">
          Photos and videos
        </h3>
        <MediaGallery turnover={turnover} />
      </section>

      <SuppliesSection turnover={turnover} />

      <section className="th-drawer__section" aria-labelledby={`reports-${turnover.id}`}>
        <h3 id={`reports-${turnover.id}`} className="th-drawer__heading">
          Reports
        </h3>
        {turnover.cleaner_reports.length > 0 && (
          <ul className="th-reports" aria-label="Sent by the cleaner">
            {turnover.cleaner_reports.map((report) => (
              <li key={report.id} className={`th-report th-report--${report.kind}`}>
                <p className="th-report__body">
                  <span className="chip chip--amber th-report__kind">{report.kind_label}</span>
                  {report.severity !== null && <span className="small muted"> {report.severity}</span>}{' '}
                  <strong>{report.summary}</strong>
                </p>
                {report.details !== null && report.details !== '' && <p className="small">{report.details}</p>}
                <p className="small muted">
                  {report.by ?? 'The cleaner'}
                  {report.created_at !== null && ` · ${formatMoment(report.created_at, { timeZone: zone })}`}
                  {report.media_ids.length > 0 &&
                    ` · ${report.media_ids.length} ${report.media_ids.length === 1 ? 'photo or video' : 'photos or videos'} above`}
                </p>
              </li>
            ))}
          </ul>
        )}
        {turnover.reports.length === 0 && turnover.cleaner_reports.length === 0 ? (
          <p className="small muted th-empty-line">No reports yet.</p>
        ) : turnover.reports.length === 0 ? null : (
          <ul className="th-reports">
            {turnover.reports.map((report) => (
              <li key={report.id} className="th-report">
                <p className="th-report__body">{report.body}</p>
                <p className="small muted">
                  {report.author ?? 'Somebody'}
                  {report.created_at !== null && ` · ${formatMoment(report.created_at, { timeZone: zone })}`}
                </p>
              </li>
            ))}
          </ul>
        )}
      </section>
    </>
  )
}

function Room({ room }: { room: ChecklistRoom }) {
  return (
    <details className="th-room" open={room.done < room.total}>
      <summary className="th-room__summary">
        <span className="th-room__name">{room.name}</span>
        <ChecklistProgress done={room.done} total={room.total} />
      </summary>
      <ul className="th-room__items">
        {room.items.map((item) => (
          <li key={item.id} className={`th-step th-step--${item.status}`}>
            <StepIcon status={item.status} />
            <span className="th-step__label">{item.label}</span>
            {PROOF_LABELS[item.proof] !== null && (
              <span className="th-step__proof small muted">
                {PROOF_LABELS[item.proof]}
                {item.media_count > 0 && ` · ${item.media_count}`}
              </span>
            )}
          </li>
        ))}
      </ul>
    </details>
  )
}

function StepIcon({ status }: { status: ChecklistStep['status'] }) {
  if (status === 'passed') return <CircleCheck size={16} className="th-step__icon" aria-label="Done" />
  if (status === 'failed') return <CircleX size={16} className="th-step__icon" aria-label="Problem" />
  if (status === 'skipped') return <CircleMinus size={16} className="th-step__icon" aria-label="Skipped" />

  return <Circle size={16} className="th-step__icon" aria-label="Not done yet" />
}

/** Supplies the cleaner said are running low, each marked restocked once done. */
function SuppliesSection({ turnover }: { turnover: TurnoverDetail }) {
  const queryClient = useQueryClient()
  const resolve = useMutation({
    mutationFn: (flagId: string) => resolveSupplyFlag(flagId),
    onSuccess: () => {
      toast('Marked restocked')
      void queryClient.invalidateQueries({ queryKey: turnoverDetailQuery(turnover.id).queryKey })
      void refreshSchedule(queryClient)
    },
    onError: (error) => toast('It was not marked restocked', { tone: 'error', body: error instanceof ApiError ? error.message : undefined }),
  })

  if (turnover.supply_flags.length === 0) return null

  return (
    <section className="th-drawer__section" aria-labelledby={`supplies-${turnover.id}`}>
      <h3 id={`supplies-${turnover.id}`} className="th-drawer__heading">
        <PackageOpen size={15} aria-hidden /> Low supplies
        {turnover.supplies_open > 0 && <span className="chip chip--amber">{turnover.supplies_open} to restock</span>}
      </h3>
      <ul className="th-supplies">
        {turnover.supply_flags.map((flag) => (
          <li key={flag.id} className={flag.resolved_at === null ? 'th-supply' : 'th-supply th-supply--done'}>
            <div>
              <strong>{flag.label}</strong>
              {flag.note !== null && flag.note !== '' && <span className="small"> — {flag.note}</span>}
              <p className="small muted">
                {flag.resolved_at === null
                  ? `${flag.by ?? 'The cleaner'}${flag.created_at !== null ? ` · ${formatMoment(flag.created_at, { timeZone: turnover.timezone })}` : ''}`
                  : `Restocked ${formatMoment(flag.resolved_at, { timeZone: turnover.timezone })}`}
              </p>
            </div>
            {flag.resolved_at === null && turnover.can.resolve_supplies && (
              <button
                type="button"
                className="btn btn--sm"
                disabled={resolve.isPending && resolve.variables === flag.id}
                onClick={() => resolve.mutate(flag.id)}
              >
                Mark restocked
              </button>
            )}
          </li>
        ))}
      </ul>
    </section>
  )
}

function IssueBlock({ turnover }: { turnover: TurnoverDetail }) {
  const queryClient = useQueryClient()
  const [confirming, setConfirming] = useState(false)
  const [note, setNote] = useState('')

  const clear = useMutation({
    mutationFn: () => clearIssue(turnover.id, note),
    onSuccess: () => {
      setConfirming(false)
      setNote('')
      toast('Issue cleared', { body: 'It stays in the record of this clean.' })
      void refreshSchedule(queryClient)
    },
    onError: (error) => toast('The issue was not cleared', { tone: 'error', body: error instanceof ApiError ? error.message : undefined }),
  })

  return (
    <section className="th-drawer__section th-issue" role="note" aria-label="Issue">
      <p className="th-issue__title">
        <TriangleAlert size={16} aria-hidden /> {turnover.issue_summary ?? 'Blocked'}
      </p>
      {turnover.blocked_reason !== null && turnover.blocked_reason !== turnover.issue_summary && (
        <p className="small">{turnover.blocked_reason}</p>
      )}
      {turnover.issue_flagged_at !== null && (
        <p className="small muted">Flagged {formatMoment(turnover.issue_flagged_at, { timeZone: turnover.timezone })}</p>
      )}
      {turnover.can.clear_issue && (
        <button type="button" className="btn btn--sm" onClick={() => setConfirming(true)}>
          Clear issue
        </button>
      )}
      {confirming && (
        <ConfirmDialog
          title="Clear this issue?"
          confirmLabel="Clear issue"
          busy={clear.isPending}
          onConfirm={() => clear.mutate()}
          onCancel={() => setConfirming(false)}
        >
          <p>“{turnover.issue_summary}” is marked resolved. It is kept in this clean’s record.</p>
          <label className="field">
            <span className="field__label">What was done (optional)</span>
            <textarea rows={3} maxLength={1000} value={note} onChange={(event) => setNote(event.target.value)} />
          </label>
        </ConfirmDialog>
      )}
    </section>
  )
}

function RecleanButton({ turnover, onOpenTask }: { turnover: TurnoverDetail; onOpenTask: (taskId: string) => void }) {
  const queryClient = useQueryClient()
  const [confirming, setConfirming] = useState(false)
  const [reason, setReason] = useState('')

  const reclean = useMutation({
    mutationFn: () => requestReclean(turnover.id, reason),
    onSuccess: (result) => {
      setConfirming(false)
      setReason('')
      toast(result.created ? 'Sent back for a re-clean' : 'A re-clean was already on its way', {
        body: result.reclean.assignee === null ? 'Nobody is on it yet.' : `${result.reclean.assignee.name} has been told.`,
      })
      void refreshSchedule(queryClient)
      onOpenTask(result.reclean.id)
    },
    onError: (error) => toast('No re-clean was created', { tone: 'error', body: error instanceof ApiError ? error.message : undefined }),
  })

  const arrival = turnover.next_check_in?.at ?? null

  return (
    <>
      <button type="button" className="btn btn--danger" onClick={() => setConfirming(true)}>
        <RotateCcw size={15} aria-hidden /> Mark needs re-clean
      </button>
      {confirming && (
        <ConfirmDialog
          title="Send this turnover back for a re-clean?"
          confirmLabel="Send back"
          danger
          busy={reclean.isPending}
          onConfirm={() => reclean.mutate()}
          onCancel={() => setConfirming(false)}
        >
          <p>
            A new clean is created for {placeOf(turnover)}
            {arrival !== null && `, due before the next check-in at ${formatClock(arrival, { timeZone: turnover.timezone })}`}, with
            the same checklist. {turnover.assignee !== null ? `${turnover.assignee.name} is told.` : 'Nobody is on it yet.'}
          </p>
          <label className="field">
            <span className="field__label">What needs doing again</span>
            <textarea
              rows={3}
              maxLength={500}
              value={reason}
              onChange={(event) => setReason(event.target.value)}
              placeholder="Hair in the bathroom sink, bed linen creased"
            />
          </label>
        </ConfirmDialog>
      )}
    </>
  )
}
