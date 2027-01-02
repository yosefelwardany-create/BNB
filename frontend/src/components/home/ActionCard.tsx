import { useId, useState } from 'react'
import { ArrowRight, MessageSquareText } from 'lucide-react'
import {
  homeApi,
  type HomeAction,
  type HomeActionStatus,
  type HomeTarget,
  type HomeTargetStatus,
} from '@/api/home'
import { Chip } from '@/components/Chip'
import { AgentPicker } from '@/components/home/AgentPicker'
import { useHomeTools } from '@/components/home/HomeContext'
import { listed } from '@/components/home/people'
import { messageOf } from '@/components/home/useConversation'
import { formatClock, formatMoment } from '@/lib/datetime'
import { toast } from '@/lib/toast'

/**
 * One change, from preview to result.
 *
 * Until Confirm is pressed this is only a description of what would happen, a
 * line per agent. Afterwards each line says what did happen there, and what
 * can still be done: try the failed ones again, put it back, or make the same
 * decision somewhere else. Each of those starts with a preview of its own.
 */

const STATUS: Record<HomeActionStatus, { label: string; colour: string }> = {
  awaiting: { label: 'Preview', colour: 'sky' },
  running: { label: 'Working', colour: 'indigo' },
  succeeded: { label: 'Done', colour: 'emerald' },
  partial: { label: 'Partly done', colour: 'orange' },
  failed: { label: 'Not done', colour: 'rose' },
  unconfirmed: { label: 'Not confirmed', colour: 'orange' },
  cancelled: { label: 'Cancelled', colour: 'zinc' },
  expired: { label: 'Expired', colour: 'zinc' },
}

const TARGET: Record<HomeTargetStatus, { label: string; colour: string }> = {
  ready: { label: 'Will change', colour: 'sky' },
  already: { label: 'Already so', colour: 'zinc' },
  ineligible: { label: 'Not possible', colour: 'zinc' },
  unavailable: { label: 'Could not be read', colour: 'orange' },
  pending: { label: 'Waiting', colour: 'indigo' },
  succeeded: { label: 'Done', colour: 'emerald' },
  failed: { label: 'Failed', colour: 'rose' },
  unconfirmed: { label: 'Not confirmed', colour: 'orange' },
}

type Doing = 'confirm' | 'cancel' | 'retry' | 'undo' | 'elsewhere'

export function ActionCard({ action }: { action: HomeAction }) {
  const { keepEntry, keepReply, readOnly, timezone, agents } = useHomeTools()
  const [reason, setReason] = useState('')
  const [acknowledged, setAcknowledged] = useState(false)
  const [doing, setDoing] = useState<Doing | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [choosing, setChoosing] = useState(false)
  const id = useId()

  const awaiting = action.status === 'awaiting'
  const needsReason = awaiting && action.reason_prompt !== null
  const needsTick = awaiting && action.acknowledge !== null
  const blocked = (needsReason && reason.trim() === '') || (needsTick && !acknowledged)
  const failed = action.targets.filter((target) => target.status === 'failed').length
  const done = action.targets.filter((target) => target.status === 'succeeded').length
  const busy = doing !== null

  const run = async (what: Doing, work: () => Promise<void>, otherwise: string): Promise<boolean> => {
    setDoing(what)
    setError(null)
    try {
      await work()

      return true
    } catch (failure) {
      setError(messageOf(failure, otherwise))

      return false
    } finally {
      setDoing(null)
    }
  }

  const confirm = () =>
    run(
      'confirm',
      async () =>
        keepEntry(
          await homeApi.confirm(action.id, {
            ...(needsReason ? { reason: reason.trim() } : {}),
            ...(needsTick ? { acknowledged } : {}),
          }),
        ),
      // The press may have arrived all the same, and it only ever runs once.
      'No answer came back. This card shows what happened as soon as Habitat can be reached.',
    )

  return (
    <section className={`home-action home-action--${action.status}`} data-keep-scroll aria-labelledby={`${id}-title`}>
      <header className="home-action__head">
        <strong id={`${id}-title`}>{action.title}</strong>
        <Chip label={STATUS[action.status].label} colour={STATUS[action.status].colour} />
      </header>
      <p>{action.effect}</p>

      {action.consequence === 'guest_message' && awaiting && (
        <p className="home-action__guest">
          <MessageSquareText size={15} aria-hidden /> Confirming sends this to the guest.
        </p>
      )}

      {action.message_preview !== null && (
        <figure className="home-action__message">
          <figcaption>
            To {action.message_preview.to} by {action.message_preview.via}, word for word
          </figcaption>
          <blockquote>{action.message_preview.body}</blockquote>
        </figure>
      )}

      {action.targets.length > 0 && <Targets targets={action.targets} title={action.title} />}

      {awaiting && !readOnly && action.can_confirm && (
        <>
          {action.reason_prompt !== null && (
            <div className="home-action__field">
              <label htmlFor={`${id}-reason`}>{action.reason_prompt}</label>
              <textarea
                id={`${id}-reason`}
                rows={2}
                value={reason}
                disabled={busy}
                onChange={(event) => setReason(event.target.value)}
              />
            </div>
          )}
          {action.acknowledge !== null && (
            <label className="home-action__tick">
              <input
                type="checkbox"
                checked={acknowledged}
                disabled={busy}
                onChange={(event) => setAcknowledged(event.target.checked)}
              />
              <span>{action.acknowledge}</span>
            </label>
          )}
        </>
      )}

      <p className="home-action__progress small" aria-live="polite">
        {action.status === 'running' && `Working: ${done} of ${action.targets.length} done.`}
        {action.status === 'partial' && `${done} done, ${action.targets.filter((target) => target.status === 'failed' || target.status === 'unconfirmed').length} not.`}
        {action.status === 'unconfirmed' && 'It was asked for, and nothing has confirmed it yet. Check before asking again.'}
        {action.status === 'expired' && 'This preview is too old to confirm. Ask again for a fresh one.'}
        {action.confirmed_at !== null &&
          action.status !== 'running' &&
          ` Confirmed ${action.confirmed_by === null ? '' : `by ${action.confirmed_by} `}at ${formatMoment(action.confirmed_at, { timeZone: timezone })}.`}
      </p>

      {error !== null && (
        <p className="home-error" role="alert">
          {error}
        </p>
      )}

      {!readOnly && (
        <div className="home-buttons">
          {awaiting && action.can_confirm && (
            <button
              type="button"
              className="btn btn--sm btn--primary"
              disabled={busy || blocked}
              aria-busy={doing === 'confirm'}
              aria-describedby={blocked ? `${id}-missing` : undefined}
              onClick={() => void confirm()}
            >
              {action.confirm_label}
            </button>
          )}
          {awaiting && action.can_cancel && (
            <button
              type="button"
              className="btn btn--sm"
              disabled={busy}
              onClick={() =>
                void run('cancel', async () => keepEntry(await homeApi.cancel(action.id)), 'It could not be cancelled. Nothing was changed.')
              }
            >
              Cancel
            </button>
          )}
          {action.can_retry && (
            <button
              type="button"
              className="btn btn--sm btn--primary"
              disabled={busy}
              aria-busy={doing === 'retry'}
              onClick={() =>
                void run('retry', async () => keepEntry(await homeApi.retry(action.id)), 'It could not be tried again just now.')
              }
            >
              {failed > 0 ? `Retry the ${failed} that failed` : 'Check again'}
            </button>
          )}
          {action.can_undo && (
            <button
              type="button"
              className="btn btn--sm"
              disabled={busy}
              aria-busy={doing === 'undo'}
              onClick={() =>
                void run('undo', async () => keepReply(await homeApi.undo(action.id)), 'It could not be prepared. Nothing was changed.')
              }
            >
              Undo
            </button>
          )}
          {action.can_apply_elsewhere && (
            <button type="button" className="btn btn--sm" disabled={busy} onClick={() => setChoosing(true)}>
              Apply this decision elsewhere <ArrowRight size={14} aria-hidden />
            </button>
          )}
          {awaiting && action.can_confirm && blocked && (
            <span className="small muted" id={`${id}-missing`}>
              {needsReason && reason.trim() === '' ? 'Give a reason first.' : 'Tick the box first.'}
            </span>
          )}
          {awaiting && !blocked && action.expires_at !== null && (
            <span className="small faint">Good until {formatClock(action.expires_at, { timeZone: timezone })}</span>
          )}
        </div>
      )}
      {action.undo_note !== null && !awaiting && <p className="small muted">{action.undo_note}</p>}

      {choosing && (
        <AgentPicker
          title="Apply this decision elsewhere"
          description={`${action.title}. You see a preview for each agent before anything changes.`}
          agents={agents.filter((agent) => !action.targets.some((target) => target.property_id === agent.property_id))}
          several
          confirmLabel={(count) => `Preview for ${count === 1 ? '1 agent' : `${count} agents`}`}
          onClose={() => setChoosing(false)}
          onDone={(ids) => {
            setChoosing(false)
            void run('elsewhere', async () => keepReply(await homeApi.elsewhere(action.id, ids)), 'It could not be prepared. Nothing was changed.').then(
              (ready) => {
                if (ready) toast('Preview ready', { body: `For ${listed(agents.filter((agent) => ids.includes(agent.property_id)).map((agent) => agent.property_name))}.` })
              },
            )
          }}
        />
      )}
    </section>
  )
}

/** A message to send or a visit to arrange changes nothing that was there before. */
function labelOf(target: HomeTarget): string {
  return target.status === 'ready' && target.before === null && target.after === null ? 'Ready' : TARGET[target.status].label
}

/** A line per agent: what it is now, what it would be, and then what happened. */
function Targets({ targets, title }: { targets: HomeTarget[]; title: string }) {
  return (
    <ul className="home-targets" aria-label={`${title}: each agent`}>
      {targets.map((target) => (
        <li key={target.id} className={`home-target home-target--${target.status}`}>
          <span className="home-target__who">
            <strong>{target.agent_name ?? target.property_name}</strong>
            <span>
              {[target.agent_name === null ? null : target.property_name, target.record_label].filter(Boolean).join(' · ')}
            </span>
          </span>
          {(target.before !== null || target.after !== null) && (
            <span className="home-target__change">
              {target.before !== null && (
                <span className="home-target__before">
                  <span className="sr-only">Now: </span>
                  {target.before}
                </span>
              )}
              {target.after !== null && target.after !== target.before && (
                <>
                  {target.before !== null && <ArrowRight size={13} aria-hidden />}
                  <span className="home-target__after">
                    <span className="sr-only">After: </span>
                    {target.after}
                  </span>
                </>
              )}
            </span>
          )}
          <Chip label={labelOf(target)} colour={TARGET[target.status].colour} />
          {target.reason !== null && <p className="home-target__reason">{target.reason}</p>}
        </li>
      ))}
    </ul>
  )
}
