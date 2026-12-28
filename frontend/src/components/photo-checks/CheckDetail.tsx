import { useId, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { RefreshCw, ShieldCheck } from 'lucide-react'
import { ApiError } from '@/api/client'
import {
  approveCheck,
  OPEN_CHECK,
  photoCheckQuery,
  photoChecksKey,
  recheckShot,
  type CheckAngle,
  type CheckKind,
  type PhotoCheck,
  type Shot,
} from '@/api/photoChecks'
import { CheckPhoto } from '@/components/photo-checks/CheckPhoto'
import { FindingActions } from '@/components/photo-checks/FindingActions'
import { CHECK_COLOUR, FINDING_LABEL, KIND_LABEL, SHOT_COLOUR, shotLabel } from '@/components/photo-checks/status'
import { QueryState } from '@/components/QueryState'
import { ConfirmDialog } from '@/components/turnovers/host/ConfirmDialog'
import { formatMoment } from '@/lib/datetime'
import { toast } from '@/lib/toast'

/** One photo check: every angle, the photo it is judged against beside it. */
export function CheckDetail({ id }: { id: string }) {
  const query = useQuery(photoCheckQuery(id))
  const check = query.data?.data

  return (
    <QueryState isLoading={query.isLoading} error={query.error}>
      {check !== undefined && <Body check={check} mayManage={query.data?.meta.may_manage === true} />}
    </QueryState>
  )
}

function Body({ check, mayManage }: { check: PhotoCheck; mayManage: boolean }) {
  const [approving, setApproving] = useState(false)
  const open = OPEN_CHECK.includes(check.status)
  const taskOpen = check.task !== null && check.task.status !== 'completed' && check.task.status !== 'cancelled'

  return (
    <div className="pc-check">
      <header className="pc-check__header">
        <div>
          <h2>{check.unit === null ? check.property.name : `${check.property.name}, ${check.unit.name}`}</h2>
          <p className="small muted">
            {KIND_LABEL[check.kind]}
            {check.task !== null && ` · ${check.task.reference} · ${check.task.assignee ?? 'nobody assigned'}`}
            {check.started_by !== null && ` · checked by ${check.started_by}`}
            {check.started_at !== null && ` · ${formatMoment(check.started_at)}`}
            {check.rounds > 0 && ` · sent back ${check.rounds} ${check.rounds === 1 ? 'time' : 'times'}`}
          </p>
        </div>
        <span className={`chip chip--${CHECK_COLOUR[check.status]}`}>{check.status_label}</span>
      </header>

      {check.status === 'approved' && (
        <p className="notice notice--info small">
          Approved by {check.approved_by ?? 'a manager'}: {check.approval_reason}
        </p>
      )}
      {check.status === 'needs_review' && (
        <p className="notice notice--warning small">
          The AI could not check every photo. Compare them yourself, then approve the clean or check them again.
        </p>
      )}
      {!open && taskOpen && check.kind === 'cleaning' && (check.task?.checklist_open.length ?? 0) > 0 && (
        <p className="notice notice--info small">The photos are fine, but the clean is still open: {check.task?.checklist_open.join(' ')}</p>
      )}

      <ul className="pc-angles">
        {check.angles.map((angle) => (
          <Angle key={angle.id} angle={angle} kind={check.kind} mayManage={mayManage} reservationId={check.task?.reservation_id ?? null} />
        ))}
      </ul>

      {open && mayManage && check.kind === 'cleaning' && taskOpen && (
        <footer className="pc-check__footer">
          <button type="button" className="btn" onClick={() => setApproving(true)}>
            <ShieldCheck size={15} aria-hidden /> Approve by hand
          </button>
        </footer>
      )}
      {approving && <ApproveDialog check={check} onClose={() => setApproving(false)} />}
    </div>
  )
}

function Angle({ angle, kind, mayManage, reservationId }: { angle: CheckAngle; kind: CheckKind; mayManage: boolean; reservationId: string | null }) {
  const label = `${angle.room}: ${angle.name}`
  const status = angle.shot?.status ?? 'open'

  return (
    <li className="pc-angle">
      <div className="pc-angle__title">
        <h3>{label}</h3>
        <span className={`chip chip--${SHOT_COLOUR[status]}`}>{shotLabel(status, kind)}</span>
      </div>
      <ShotPair shot={angle.shot} fallback={angle} label={label} mayManage={mayManage} reservationId={reservationId} />
      {angle.earlier.length > 0 && (
        <details className="pc-angle__earlier">
          <summary className="small">Earlier photos of this angle ({angle.earlier.length})</summary>
          {angle.earlier.map((shot) => (
            <ShotPair key={shot.id} shot={shot} fallback={angle} label={`${label}, earlier`} mayManage={false} reservationId={reservationId} />
          ))}
        </details>
      )}
    </li>
  )
}

function ShotPair({
  shot,
  fallback,
  label,
  mayManage,
  reservationId,
}: {
  shot: Shot | null
  fallback: CheckAngle
  label: string
  mayManage: boolean
  reservationId: string | null
}) {
  const queryClient = useQueryClient()
  const recheck = useMutation({
    mutationFn: recheckShot,
    onSuccess: () => queryClient.invalidateQueries({ queryKey: photoChecksKey }),
    onError: (error) => toast('It could not be checked again', { tone: 'error', body: error instanceof ApiError ? error.message : undefined }),
  })
  const before = shot?.compared_with ?? null

  return (
    <>
      <div className="pc-pair">
        <figure>
          <CheckPhoto picture={before ?? fallback.reference} alt={`${label}, ${before === null || before.is_standard ? 'the standard' : 'before the guest'}`} />
          <figcaption className="small muted">
            {before === null || before.is_standard ? 'The standard' : `Before the guest${before.taken_at === null ? '' : ` · ${formatMoment(before.taken_at)}`}`}
          </figcaption>
        </figure>
        <figure>
          <CheckPhoto picture={shot?.photo ?? null} alt={`${label}, now`} />
          <figcaption className="small muted">
            Now{shot?.taken_at != null && ` · ${formatMoment(shot.taken_at)}`}
            {shot?.taken_by != null && ` · ${shot.taken_by}`}
          </figcaption>
        </figure>
      </div>
      {shot?.reason != null && <p className="small">{shot.reason}</p>}
      {shot?.can_recheck === true && (
        <button type="button" className="btn btn--sm" disabled={recheck.isPending} onClick={() => recheck.mutate(shot.id)}>
          <RefreshCw size={14} aria-hidden /> Check again
        </button>
      )}
      {shot !== null && shot.findings.length > 0 && (
        <ul className="pc-findings">
          {shot.findings.map((finding) => (
            <li key={finding.id} className={finding.status === 'open' ? undefined : 'pc-findings__closed'}>
              <p>
                <span className={`chip chip--${finding.kind === 'damage' ? 'orange' : 'rose'}`}>{FINDING_LABEL[finding.kind]}</span>{' '}
                <strong>{finding.note}</strong>
                {finding.location !== null && <span className="muted"> ({finding.location})</span>}
              </p>
              {finding.fix !== null && <p className="small">To do: {finding.fix}</p>}
              {mayManage && <FindingActions finding={finding} reservationId={reservationId} />}
            </li>
          ))}
        </ul>
      )}
    </>
  )
}

function ApproveDialog({ check, onClose }: { check: PhotoCheck; onClose: () => void }) {
  const id = useId()
  const queryClient = useQueryClient()
  const [reason, setReason] = useState('')
  const approve = useMutation({
    mutationFn: () => approveCheck(check.id, reason.trim()),
    onSuccess: (result) => {
      onClose()
      toast('Approved', { body: result.data.task?.status === 'completed' ? 'The clean is closed.' : 'The clean closes once its checklist is done.' })
      void queryClient.invalidateQueries({ queryKey: photoChecksKey })
      void queryClient.invalidateQueries({ queryKey: ['turnover-schedule'] })
    },
    onError: (error) => toast('It was not approved', { tone: 'error', body: error instanceof ApiError ? error.message : undefined }),
  })

  return (
    <ConfirmDialog
      title="Approve this clean by hand?"
      confirmLabel="Approve"
      busy={approve.isPending}
      disabled={reason.trim().length < 3}
      onConfirm={() => approve.mutate()}
      onCancel={onClose}
    >
      <p>The clean closes without passing its photo check. Your name and reason stay on record.</p>
      <label className="field__label" htmlFor={`${id}-reason`}>
        Why
      </label>
      <textarea id={`${id}-reason`} rows={3} maxLength={500} value={reason} onChange={(event) => setReason(event.target.value)} />
    </ConfirmDialog>
  )
}
