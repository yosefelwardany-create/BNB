import { useId, useState } from 'react'
import { createPortal } from 'react-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { CalendarClock, ChevronDown, ExternalLink, X } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { ChangeConflicts, ChangeRequest, ChangeStay, TurnoverTask } from '@/api/changeRequests'
import type { Money } from '@/api/types'
import { Chip } from '@/components/Chip'
import { formatMoment, zoneLabel } from '@/lib/datetime'
import { formatMoney } from '@/lib/format'
import { toast } from '@/lib/toast'
import { dayAndTime, deltaText, minutesText, requestedStayText, signedCount, summaryLine } from './summaryText'

type Decision = 'accept' | 'decline' | 'handled'

/**
 * A request to change a booking, as one card: in the thread, in the bell's
 * drawer and on the booking.
 *
 * Folded, it is one line ("Extension · +2 nights · adds €240.00 · new payout
 * €1,180.00") with Accept, Decline and Details; opened, the stay before and
 * after, the money before and after and whose figures they are, the guest's
 * note, what it runs into (another booking, a block, a short turnover) and
 * the cleaning it moves.
 *
 * How it is answered is the server's to say ({@link ChangeRequest.decision}):
 * on Airbnb through Channex, here for a booking Habitat owns, or by hand on a
 * channel Habitat cannot change, where the card says so and offers "Mark as
 * handled" instead of an Accept that would do nothing. Every answer asks
 * first; nothing is answered automatically. An Airbnb acceptance is shown as
 * waiting for Airbnb's updated booking until it arrives.
 */
export function ChangeRequestCard({
  request,
  reservationId,
  canAnswer,
  folded: startFolded = true,
  onAnswered,
}: {
  request: ChangeRequest
  reservationId: string
  /** May change bookings and message guests. */
  canAnswer: boolean
  folded?: boolean
  /** Called with the request as it is after an answer went through. */
  onAnswered?: (request: ChangeRequest) => void
}) {
  const queryClient = useQueryClient()
  const detailsId = useId()
  const [open, setOpen] = useState(!startFolded)
  const [confirming, setConfirming] = useState<Decision | null>(null)

  const { summary, decision, conflicts } = request
  const pending = request.is_pending && !request.is_history
  const blocking = conflicts?.blocking ?? []
  const warnings = conflicts?.warnings ?? []
  const acceptBlocked = decision.route === 'habitat' && blocking.length > 0
  const line = summaryLine(summary)
  const answerable = pending && canAnswer

  const answer = useMutation({
    mutationFn: (choice: Decision) =>
      api.post<{ data: ChangeRequest }>(`reservations/${reservationId}/alteration-requests/${request.id}/resolve`, {
        decision: choice,
        confirm: true,
      }),
    onSuccess: (result, choice) => {
      setConfirming(null)
      toast(
        choice === 'accept'
          ? result.data.outcome.state === 'applied'
            ? 'Change applied'
            : 'Accepted on Airbnb'
          : choice === 'decline'
            ? 'Change request declined'
            : 'Marked as handled',
        { body: result.data.outcome.text },
      )
      onAnswered?.(result.data)
    },
    onSettled: () => {
      void queryClient.invalidateQueries({ queryKey: ['alteration-requests', reservationId] })
      void queryClient.invalidateQueries({ queryKey: ['reservation-adjustments', reservationId] })
      void queryClient.invalidateQueries({ queryKey: ['reservation-history', reservationId] })
    },
  })

  function ask(choice: Decision) {
    answer.reset()
    setConfirming(choice)
  }

  const tone = !pending ? 'done' : blocking.length > 0 ? 'blocked' : warnings.length > 0 ? 'warning' : 'pending'

  return (
    <section className={`change-card change-card--${tone}`} role="region" aria-label="Guest's change request">
      <div className="change-card__row">
        <CalendarClock size={15} aria-hidden className="change-card__icon" />
        <span className="change-card__line" title={line}>
          {line}
        </span>
        {pending && blocking.length > 0 && <Chip label="Collides" colour="rose" />}
        {pending && blocking.length === 0 && warnings.length > 0 && <Chip label="Tight turnover" colour="amber" />}
        {pending && decision.route === 'manual' && <Chip label={`Change it on ${decision.channel}`} colour="slate" />}
        {!pending && (
          <Chip
            label={request.outcome.state === 'waiting_for_channel' ? `Waiting for ${decisionChannel(request)}` : request.status_label}
            colour={statusColour(request)}
          />
        )}

        <div className="change-card__actions">
          {answerable && decision.can_accept && (
            <button
              type="button"
              className="btn btn--sm btn--primary"
              disabled={acceptBlocked}
              title={acceptBlocked ? `Not available: ${blocking[0]?.message ?? ''}` : (decision.accept_label ?? undefined)}
              onClick={() => ask('accept')}
            >
              Accept
            </button>
          )}
          {answerable && decision.can_mark_handled && (
            <button type="button" className="btn btn--sm btn--primary" onClick={() => ask('handled')}>
              Mark as handled
            </button>
          )}
          {answerable && decision.can_decline && (
            <button type="button" className="btn btn--sm btn--danger" onClick={() => ask('decline')}>
              Decline
            </button>
          )}
          <button
            type="button"
            className="btn btn--sm btn--ghost change-card__toggle"
            aria-expanded={open}
            aria-controls={detailsId}
            onClick={() => setOpen((current) => !current)}
          >
            Details <ChevronDown size={14} aria-hidden className={open ? 'change-card__chevron--open' : undefined} />
          </button>
        </div>
      </div>

      {!pending && !open && <p className="change-card__outcome small faint">{request.outcome.text}</p>}

      {open && (
        <div className="change-card__details" id={detailsId}>
          <p className="small faint">
            {request.origin === 'staff'
              ? `Logged${request.created_by !== null ? ` by ${request.created_by}` : ''} ${formatMoment(request.received_at)}`
              : `The guest asked on Airbnb ${formatMoment(request.received_at)}`}
            {request.is_history && ' · from before go-live, kept as history'}
          </p>

          <Comparison request={request} />

          {summary.guest_note !== null && summary.guest_note !== '' && (
            <figure className="change-card__note">
              <figcaption className="small faint">The guest’s note</figcaption>
              <blockquote>{summary.guest_note}</blockquote>
            </figure>
          )}

          {pending && conflicts !== null && <Conflicts conflicts={conflicts} route={decision.route} />}

          {pending && decision.unsupported !== null && <p className="change-card__unsupported">{decision.unsupported}</p>}
          {pending && decision.explanation !== '' && <p className="small faint">{decision.explanation}</p>}
          {decision.airbnb_url !== null && (
            <a className="btn btn--sm btn--ghost" href={decision.airbnb_url} target="_blank" rel="noreferrer noopener">
              Open the booking on Airbnb <ExternalLink size={13} aria-hidden />
            </a>
          )}
          {pending && !canAnswer && (decision.can_accept || decision.can_decline || decision.can_mark_handled) && (
            <p className="small faint">Answering takes the permissions to change bookings and to message guests.</p>
          )}

          {pending && request.last_error !== null && (
            <div className="notice notice--error small" role="alert">
              {decision.route === 'channex'
                ? `Channex did not take the last answer, so the request is still waiting: ${request.last_error}`
                : `The last answer did not go through, so the request is still waiting: ${request.last_error}`}
            </div>
          )}

          {!pending && <Outcome request={request} />}
        </div>
      )}

      {confirming !== null &&
        createPortal(
          <Confirm
            request={request}
            choice={confirming}
            busy={answer.isPending}
            error={answer.error}
            onConfirm={() => answer.mutate(confirming)}
            onClose={() => setConfirming(null)}
          />,
          document.body,
        )}
    </section>
  )
}

/** Whose updated booking an accepted request waits for. */
function decisionChannel(request: ChangeRequest): string {
  return request.origin === 'channex' ? 'Airbnb' : 'the channel'
}

function statusColour(request: ChangeRequest): string {
  switch (request.outcome.state) {
    case 'applied':
      return 'emerald'
    case 'waiting_for_channel':
      return 'sky'
    case 'declined':
      return 'slate'
    case 'handled':
      return 'zinc'
    default:
      return request.is_pending ? 'amber' : 'slate'
  }
}

function changed(before: string, after: string): { before: string; after: string | null } {
  return { before, after: before === after ? null : after }
}

function moneyRow(current: Money | null, requested: Money | null, delta: string | null) {
  const before = current !== null ? formatMoney(current) : 'not known'
  const after = requested !== null ? formatMoney(requested) : 'not known'

  return { ...changed(before, after), note: delta }
}

/** Before and after, side by side; what did not change is said once. */
function Comparison({ request }: { request: ChangeRequest }) {
  const { summary } = request
  const now: ChangeStay = summary.current
  const asked: ChangeStay = summary.requested

  const rows: { label: string; before: string; after: string | null; note?: string | null }[] = [
    { label: 'Check-in', ...changed(dayAndTime(now.check_in, now.check_in_time), dayAndTime(asked.check_in, asked.check_in_time)) },
    { label: 'Check-out', ...changed(dayAndTime(now.check_out, now.check_out_time), dayAndTime(asked.check_out, asked.check_out_time)) },
    {
      label: 'Nights',
      ...changed(String(now.nights ?? '—'), String(asked.nights ?? '—')),
      note: summary.nights_change ? signedCount(summary.nights_change, 'night') : null,
    },
    {
      label: 'Guests',
      ...changed(String(now.guests ?? '—'), String(asked.guests ?? '—')),
      note: summary.guests_change ? signedCount(summary.guests_change, 'guest') : null,
    },
    { label: 'Total', ...moneyRow(summary.total.current, summary.total.requested, deltaText(summary.total)) },
  ]

  if (summary.payout.current !== null || summary.payout.requested !== null) {
    rows.push({ label: 'Payout', ...moneyRow(summary.payout.current, summary.payout.requested, deltaText(summary.payout)) })
  }

  return (
    <>
      <dl className="change-card__compare">
        {rows.map((row) => (
          <div key={row.label} className="change-card__compare-row">
            <dt>{row.label}</dt>
            <dd>
              {row.after === null ? (
                <span>{row.before}</span>
              ) : (
                <>
                  <span className="change-card__before">{row.before}</span>
                  <span aria-hidden> → </span>
                  <span className="sr-only"> becomes </span>
                  <strong>{row.after}</strong>
                </>
              )}
              {row.note != null && <span className="change-card__delta"> · {row.note}</span>}
            </dd>
          </div>
        ))}
      </dl>
      <p className="small faint">
        Times on the property’s clock, {zoneLabel(summary.timezone)}. Amounts in {summary.currency}.
      </p>
      {summary.total.basis !== null && <p className="small faint">Total: {summary.total.basis}</p>}
      {summary.payout.basis !== null && <p className="small faint">Payout: {summary.payout.basis}</p>}
    </>
  )
}

function Conflicts({ conflicts, route }: { conflicts: ChangeConflicts; route: ChangeRequest['decision']['route'] }) {
  const tz = conflicts.timezone

  return (
    <div className="change-card__conflicts">
      {conflicts.blocking.length > 0 && (
        <div className="notice notice--error small">
          <strong>
            {route === 'habitat'
              ? 'This change cannot be applied: it collides here.'
              : route === 'channex'
                ? 'Airbnb checks its own calendar, but here this change collides:'
                : 'Here, this change collides:'}
          </strong>
          <ul>
            {conflicts.blocking.map((conflict, index) => (
              <li key={`${conflict.type}-${index}`}>{conflict.message}</li>
            ))}
          </ul>
        </div>
      )}
      {conflicts.warnings.length > 0 && (
        <div className="notice notice--warning small">
          <ul>
            {conflicts.warnings.map((warning, index) => (
              <li key={`${warning.type}-${index}`}>
                {warning.message}
                {warning.gap_minutes !== undefined && warning.needed_minutes !== undefined && (
                  <span>
                    {' '}
                    ({minutesText(warning.gap_minutes)} between guests; the clean needs {minutesText(warning.needed_minutes)}
                    {warning.too_short ? ' — too short' : ''})
                  </span>
                )}
              </li>
            ))}
          </ul>
        </div>
      )}
      {conflicts.departure_moved && conflicts.turnover !== null && (
        <TurnoverLine task={conflicts.turnover} timeZone={tz} lead="The cleaning after this stay" route={route} />
      )}
      {conflicts.arrival_moved && conflicts.turnover_before !== null && (
        <TurnoverLine task={conflicts.turnover_before} timeZone={tz} lead="The cleaning before this stay" route={route} />
      )}
    </div>
  )
}

function TurnoverLine({
  task,
  timeZone,
  lead,
  route,
}: {
  task: TurnoverTask
  timeZone: string
  lead: string
  route: ChangeRequest['decision']['route']
}) {
  const when = task.scheduled_start !== null ? formatMoment(task.scheduled_start, { timeZone }) : 'not scheduled'
  const who = task.assignee !== null ? task.assignee : 'nobody yet'
  const moves =
    route === 'habitat'
      ? 'Accepting reschedules it.'
      : route === 'channex'
        ? 'It is rescheduled once Airbnb’s updated booking arrives.'
        : 'It is rescheduled once the channel’s updated booking arrives.'

  return (
    <p className="small">
      {lead} ({task.reference ?? task.title}): {task.status_label}, {who}, {when}. {moves}
    </p>
  )
}

function Outcome({ request }: { request: ChangeRequest }) {
  const turnover = request.outcome.turnover

  return (
    <div className="change-card__outcome-detail stack" role="status">
      <p className="small">
        {request.outcome.text}
        {request.resolved_at !== null && ` ${formatMoment(request.resolved_at)}.`}
      </p>
      {request.channel_answer !== null && <p className="small faint">Channel’s answer: {request.channel_answer}</p>}
      {turnover?.error !== undefined && <p className="small">{turnover.error}</p>}
      {(turnover?.rescheduled?.length ?? 0) > 0 && <p className="small faint">The cleaning was rescheduled to the new dates.</p>}
      {(turnover?.flagged ?? []).map((flag) => (
        <p key={flag.task_id} className="small">
          Cleaning {flag.reference ?? ''} flagged: the window is now {minutesText(flag.window_minutes)}; the clean needs{' '}
          {minutesText(flag.needed_minutes)}. Priority {flag.priority}
          {flag.told > 0 ? `; ${flag.told === 1 ? '1 person' : `${flag.told} people`} told.` : '.'}
        </p>
      ))}
    </div>
  )
}

const TITLES: Record<Decision, string> = {
  accept: 'Accept the change request?',
  decline: 'Decline the change request?',
  handled: 'Mark the change request as handled?',
}

function Confirm({
  request,
  choice,
  busy,
  error,
  onConfirm,
  onClose,
}: {
  request: ChangeRequest
  choice: Decision
  busy: boolean
  error: Error | null
  onConfirm: () => void
  onClose: () => void
}) {
  const { decision, summary } = request
  const blocking = request.conflicts?.blocking ?? []
  const warnings = request.conflicts?.warnings ?? []
  const stay = requestedStayText(summary)

  const body =
    choice === 'accept'
      ? decision.route === 'channex'
        ? `Channex tells Airbnb you accept: ${stay}. Airbnb changes the booking and tells the guest. Habitat shows it as applied once Airbnb’s updated booking arrives.`
        : `The booking changes here to ${stay}. Nothing is sent to the guest; tell them in the thread if they need to know.`
      : choice === 'decline'
        ? decision.route === 'channex'
          ? 'The booking stays as it is. Channex tells Airbnb, and Airbnb tells the guest.'
          : 'The booking stays as it is. Nothing is sent to the guest or the channel; answer the guest in the thread.'
        : `${decision.unsupported ?? ''} Marking it as handled records that it was dealt with on ${decision.channel}. Nothing is changed from Habitat.`

  const confirmLabel =
    choice === 'accept' ? (decision.accept_label ?? 'Accept') : choice === 'decline' ? 'Decline change request' : 'Mark as handled'

  return (
    <div
      className="dialog-backdrop"
      role="presentation"
      onClick={onClose}
      onKeyDown={(event) => {
        if (event.key === 'Escape') onClose()
      }}
    >
      <div className="dialog" role="dialog" aria-modal="true" aria-label={TITLES[choice]} onClick={(event) => event.stopPropagation()}>
        <header className="dialog__header row row--between">
          <h2>{TITLES[choice]}</h2>
          <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close">
            <X size={16} aria-hidden />
          </button>
        </header>
        <div className="dialog__body stack">
          <p className="strong">{summaryLine(summary)}</p>
          <p>{body}</p>
          {choice === 'accept' && blocking.length > 0 && (
            <div className="notice notice--error small">
              {decision.route === 'channex' ? 'Airbnb checks its own calendar, but here this collides: ' : 'This collides: '}
              {blocking.map((conflict) => conflict.message).join(' ')}
            </div>
          )}
          {choice === 'accept' && warnings.length > 0 && (
            <div className="notice notice--warning small">{warnings.map((warning) => warning.message).join(' ')}</div>
          )}
          {choice === 'accept' && decision.route === 'channex' && <p className="small faint">This cannot be undone from Habitat.</p>}
          {error !== null && (
            <div className="notice notice--error" role="alert">
              {error instanceof ApiError ? error.message : 'The answer could not be sent.'}
            </div>
          )}
          <div className="row">
            <button
              type="button"
              className={`btn ${choice === 'decline' ? 'btn--danger' : 'btn--primary'}`}
              disabled={busy}
              onClick={onConfirm}
            >
              {confirmLabel}
            </button>
            <button type="button" className="btn" onClick={onClose} autoFocus>
              Cancel
            </button>
          </div>
        </div>
      </div>
    </div>
  )
}
