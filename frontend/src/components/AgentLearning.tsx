import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, GraduationCap, Pencil, Play, X } from 'lucide-react'
import { useState } from 'react'
import { api } from '@/api/client'
import type {
  AgentLearningSettings,
  LearningProposal,
  LearningRun,
} from '@/api/learning'
import { Chip } from '@/components/Chip'
import { ReviseLearning } from '@/components/ReviseLearning'
import { ShareLearning } from '@/components/ShareLearning'
import { formatDay, formatMoment } from '@/lib/datetime'
import { TextChange } from '@/components/TextChange'

/**
 * What the agent proposes to learn from finished conversations, and the log of
 * each time it looked.
 *
 * The rules this screen is built around, all of them Yasser's:
 *
 *  - **Off until somebody switches it on**, per property, and the switch says
 *    who and when. While off, a review reads nothing; the log still shows that
 *    a slot came and went, so "why has it never learned anything" answers
 *    itself.
 *  - **Nothing reaches the knowledge base without a person.** Each proposal
 *    shows exactly what it would write and exactly what that replaces, as a
 *    before and after, and Approve writes that text and nothing else. If the
 *    entry has been edited since, the server refuses and this says so rather
 *    than offering a button that would fail.
 *  - **Honest about where it came from.** A suggestion from a language model is
 *    labelled as one; a local pattern note drawn without AI says that instead.
 *
 * Guest details are kept out on the server: summaries are in the reviewer's
 * words, and the source threads are links, not quotes.
 */

const DAYS: { value: number; label: string }[] = [
  { value: 1, label: 'Mon' },
  { value: 2, label: 'Tue' },
  { value: 3, label: 'Wed' },
  { value: 4, label: 'Thu' },
  { value: 5, label: 'Fri' },
  { value: 6, label: 'Sat' },
  { value: 7, label: 'Sun' },
]

const PROPOSAL_STATUS: Record<string, { label: string; colour: 'emerald' | 'amber' | 'rose' | 'slate' }> = {
  proposed: { label: 'Waiting for you', colour: 'amber' },
  approved: { label: 'Approved', colour: 'emerald' },
  rejected: { label: 'Turned down', colour: 'slate' },
  expired: { label: 'Expired unread', colour: 'slate' },
}

const RUN_STATUS: Record<string, { label: string; colour: 'emerald' | 'amber' | 'rose' | 'slate' }> = {
  running: { label: 'Running', colour: 'amber' },
  completed: { label: 'Reviewed', colour: 'emerald' },
  skipped: { label: 'Skipped', colour: 'slate' },
  failed: { label: 'Failed', colour: 'rose' },
}

const SKIPPED: Record<string, string> = {
  learning_off: 'learning was off',
  no_staff_reply: 'no staff reply to learn from',
  over_thread_cap: 'more threads than one review reads',
  over_proposal_cap: 'more ideas than one review proposes',
  already_known: 'already in the knowledge base',
  duplicate: 'the same idea twice',
  rejected_before: 'turned down before',
  already_waiting: 'already waiting for approval',
  approved_before: 'approved before',
  topic_already_waiting: 'another proposal for that topic is waiting',
  no_source_thread: 'no source thread',
  unknown_kind: 'not something it can propose',
  empty: 'empty',
  unreadable: 'unreadable',
}

export function AgentLearning({ propertyId }: { propertyId: string }) {
  const queryClient = useQueryClient()
  const [showDecided, setShowDecided] = useState(false)
  // The entry an approval just wrote, offered to the other agents.
  const [learned, setLearned] = useState<{ entryId: string; topic: string } | null>(null)
  // A proposal just turned down, kept in view so it can be put right at once
  // rather than only from "Show decided ones too".
  const [turnedDown, setTurnedDown] = useState<LearningProposal | null>(null)

  const settings = useQuery({
    queryKey: ['agent-learning', propertyId, 'settings'],
    queryFn: () => api.get<{ data: AgentLearningSettings }>(`properties/${propertyId}/agent/learning`),
  })

  const proposals = useQuery({
    queryKey: ['agent-learning', propertyId, 'proposals', showDecided ? 'all' : 'open'],
    queryFn: () =>
      api.get<{ data: LearningProposal[]; meta: { waiting: number } }>(
        `properties/${propertyId}/agent/learning/proposals`,
        { status: showDecided ? 'all' : 'open' },
      ),
  })

  const runs = useQuery({
    queryKey: ['agent-learning', propertyId, 'runs'],
    queryFn: () => api.get<{ data: LearningRun[] }>(`properties/${propertyId}/agent/learning/runs`),
  })

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['agent-learning', propertyId] })
  }

  const onDecided = (decided?: LearningProposal) => {
    if (decided?.status === 'approved' && decided.applied_entry_id != null) {
      setLearned({ entryId: decided.applied_entry_id, topic: decided.topic })
    }
    // Turned down: kept in view, to be put right if it was nearly right.
    // Saved as revised: the turned-down one has done its job.
    setTurnedDown(decided?.status === 'rejected' ? decided : null)
    refresh()
    // An approval writes the knowledge base shown further down.
    void queryClient.invalidateQueries({ queryKey: ['property-knowledge', propertyId] })
    void queryClient.invalidateQueries({ queryKey: ['agent-activity', propertyId] })
  }

  const current = settings.data?.data
  const waiting = proposals.data?.meta.waiting ?? 0
  const mayManage = current?.may_manage ?? false

  return (
    <section className="card mb-3" aria-labelledby="agent-learning-title">
      <header className="card__header row row--between">
        <h2 id="agent-learning-title">
          <GraduationCap size={16} aria-hidden /> Learning
        </h2>
        {waiting > 0 && <Chip label={`${waiting} waiting`} colour="amber" />}
      </header>

      <div className="card__body stack">
        {settings.error && <p role="alert">{settings.error.message}</p>}
        {current !== undefined && (
          <LearningSettings
            key={`${current.enabled}-${current.days.join()}-${current.hour}`}
            propertyId={propertyId}
            settings={current}
            onChanged={refresh}
          />
        )}

        {learned !== null && (
          <div className="notice share-offer" role="status">
            <span className="small">
              Added &ldquo;{learned.topic}&rdquo; to this agent&rsquo;s knowledge base. Other agents may need it too;
              nothing is added to them unless you choose.
            </span>
            <span className="row wrap">
              <ShareLearning propertyId={propertyId} entryId={learned.entryId} topic={learned.topic} />
              <button type="button" className="btn btn--sm btn--ghost" onClick={() => setLearned(null)}>
                Dismiss
              </button>
            </span>
          </div>
        )}

        <div className="row row--between">
          <h3 className="small">Proposals</h3>
          <label className="small row gap-1">
            <input
              type="checkbox"
              checked={showDecided}
              onChange={(event) => setShowDecided(event.target.checked)}
            />
            Show decided ones too
          </label>
        </div>

        {proposals.error && <p role="alert">{proposals.error.message}</p>}
        {turnedDown !== null && !(proposals.data?.data ?? []).some((row) => row.id === turnedDown.id) && (
          <ProposalCard
            key={`turned-down-${turnedDown.id}`}
            propertyId={propertyId}
            proposal={turnedDown}
            mayManage={mayManage}
            justTurnedDown
            onDismiss={() => setTurnedDown(null)}
            onDecided={onDecided}
          />
        )}
        {(proposals.data?.data ?? []).length === 0 ? (
          <p className="small muted">
            Nothing waiting. When a review finds something staff keep having to answer, the
            proposed knowledge-base text appears here, and nothing changes until somebody approves
            it.
          </p>
        ) : (
          (proposals.data?.data ?? []).map((proposal) => (
            <ProposalCard
              key={proposal.id}
              propertyId={propertyId}
              proposal={proposal}
              mayManage={mayManage}
              onDecided={onDecided}
            />
          ))
        )}

        <h3 className="small">Review log</h3>
        {runs.error && <p role="alert">{runs.error.message}</p>}
        <RunLog runs={runs.data?.data ?? []} timeZone={current?.timezone} />
      </div>
    </section>
  )
}

function LearningSettings({
  propertyId,
  settings,
  onChanged,
}: {
  propertyId: string
  settings: AgentLearningSettings
  onChanged: () => void
}) {
  const [days, setDays] = useState<number[]>(settings.days)
  const [hour, setHour] = useState(settings.hour)

  const save = useMutation({
    mutationFn: (changes: Partial<Pick<AgentLearningSettings, 'enabled' | 'days' | 'hour'>>) =>
      api.patch(`properties/${propertyId}/agent/learning`, changes),
    onSuccess: onChanged,
  })

  const runNow = useMutation({
    mutationFn: () => api.post(`properties/${propertyId}/agent/learning/run`, {}),
    onSuccess: onChanged,
  })

  const scheduleChanged =
    hour !== settings.hour || [...days].sort().join() !== [...settings.days].sort().join()

  return (
    <div className="stack stack--tight">
      <label className="toggle-row">
        <span className="toggle-row__title">Learn from finished conversations</span>
        <input
          type="checkbox"
          role="switch"
          className="switch"
          checked={settings.enabled}
          disabled={!settings.may_manage || save.isPending}
          onChange={(event) => save.mutate({ enabled: event.target.checked })}
        />
      </label>

      <p className="small faint">
        {settings.enabled
          ? 'On. On the days below it reads conversations that are closed, archived or quiet for a week, paying most attention to what staff wrote after the agent handed over, and proposes knowledge-base text here.'
          : 'Off. Nothing is read and nothing is proposed until somebody switches it on.'}{' '}
        It never changes the knowledge base by itself, never sends a message, and never changes
        automatic replies.
      </p>

      <p className="small faint">
        {settings.enabled && settings.enabled_by !== null && (
          <>
            Switched on by {settings.enabled_by}
            {settings.enabled_at !== null && <> on {formatMoment(settings.enabled_at)}</>}.{' '}
          </>
        )}
        {!settings.enabled && settings.disabled_by !== null && (
          <>
            Switched off by {settings.disabled_by}
            {settings.disabled_at !== null && <> on {formatMoment(settings.disabled_at)}</>}.{' '}
          </>
        )}
        {settings.enabled && settings.next_run_at !== null && (
          <>Next review {formatMoment(settings.next_run_at, { timeZone: settings.timezone })}.</>
        )}
        {!settings.may_manage && ' Only somebody allowed to manage agents can change this.'}
      </p>

      {!settings.provider.is_live && settings.enabled && (
        <div className="notice notice--info" role="status">
          {settings.provider.name} is not a live model here, so a review only draws simple pattern
          notes from staff replies, without AI, and labels them that way.
        </div>
      )}

      {settings.may_manage && (
        <div className="row row--wrap gap-2">
          <fieldset className="chip-choices">
            <legend className="small mb-1">Review on</legend>
            {DAYS.map((day) => (
              <label key={day.value} className="chip-choice">
                <input
                  type="checkbox"
                  checked={days.includes(day.value)}
                  onChange={(event) =>
                    setDays((chosen) =>
                      event.target.checked
                        ? [...chosen, day.value].sort((a, b) => a - b)
                        : chosen.filter((value) => value !== day.value),
                    )
                  }
                />
                {day.label}
              </label>
            ))}
          </fieldset>
          <label className="small stack stack--tight">
            From (local time, {settings.timezone})
            <select value={hour} onChange={(event) => setHour(Number(event.target.value))}>
              {Array.from({ length: 24 }, (_, value) => (
                <option key={value} value={value}>
                  {String(value).padStart(2, '0')}:00
                </option>
              ))}
            </select>
          </label>
          <button
            type="button"
            className="btn btn--sm btn--ghost"
            disabled={!scheduleChanged || days.length === 0 || save.isPending}
            onClick={() => save.mutate({ days, hour })}
          >
            Save schedule
          </button>
          <button
            type="button"
            className="btn btn--sm btn--ghost"
            disabled={!settings.enabled || runNow.isPending}
            onClick={() => runNow.mutate()}
          >
            <Play size={14} aria-hidden /> Review now
          </button>
        </div>
      )}

      {(save.error || runNow.error) && <p role="alert">{(save.error || runNow.error)?.message}</p>}
    </div>
  )
}

function ProposalCard({
  propertyId,
  proposal,
  mayManage,
  onDecided,
  justTurnedDown = false,
  onDismiss,
}: {
  propertyId: string
  proposal: LearningProposal
  mayManage: boolean
  onDecided: (decided?: LearningProposal) => void
  /** Shown because it was turned down a moment ago: it offers to put it right. */
  justTurnedDown?: boolean
  onDismiss?: () => void
}) {
  const [rejecting, setRejecting] = useState(false)
  const [revising, setRevising] = useState(false)
  const [because, setBecause] = useState('')
  const [guestSafe, setGuestSafe] = useState(false)

  const approve = useMutation({
    mutationFn: () =>
      api.post<{ data: LearningProposal }>(`properties/${propertyId}/agent/learning/proposals/${proposal.id}/approve`, {
        guest_safe: guestSafe,
      }),
    onSuccess: (response) => onDecided(response?.data),
  })

  const reject = useMutation({
    mutationFn: () =>
      api.post<{ data: LearningProposal }>(`properties/${propertyId}/agent/learning/proposals/${proposal.id}/reject`, {
        because: because.trim() === '' ? undefined : because.trim(),
      }),
    onSuccess: (response) => onDecided(response?.data),
  })

  // Turned down (or left to expire), not yet put right, and this person may.
  const mayRevise =
    mayManage && !proposal.is_open && proposal.is_revisable === true && (proposal.revised_as_id ?? null) === null

  const status = PROPOSAL_STATUS[proposal.status] ?? { label: proposal.status, colour: 'slate' as const }
  const isNew = proposal.current_text === null

  return (
    <article className="stack stack--tight bordered p-2" aria-label={`${proposal.kind_label}: ${proposal.topic}`}>
      <div className="row row--between">
        <span className="small">
          <strong>{proposal.kind_label}</strong> · {proposal.topic}
        </span>
        <Chip label={status.label} colour={status.colour} />
      </div>

      <p className="small">{proposal.summary}</p>

      <p className="small faint">
        {proposal.origin === 'model'
          ? `Suggested by ${proposal.provider ?? 'the AI model'}`
          : proposal.origin === 'person'
            ? proposal.provider !== null
              ? `Revised by a person, rewritten by ${proposal.provider} from their instruction`
              : 'Revised by a person'
            : 'Local pattern note — no AI'}
        {' · '}confidence {Math.round(proposal.confidence * 100)}%
        {proposal.is_open && proposal.expires_at !== null && <> · expires {formatMoment(proposal.expires_at)}</>}
        {proposal.decided_by !== null && <> · decided by {proposal.decided_by}</>}
        {proposal.decided_at !== null && <> on {formatMoment(proposal.decided_at)}</>}
      </p>

      {proposal.sources.length > 0 && (
        <p className="small">
          From{' '}
          {proposal.sources.map((source, index) => (
            <span key={source.conversation_id}>
              {index > 0 && ', '}
              <a href={source.url}>conversation {index + 1}</a>
            </span>
          ))}
        </p>
      )}

      <TextChange before={proposal.current_text} after={proposal.proposed_text} />

      {proposal.rejection_reason !== null && (
        <p className="small faint">Turned down: {proposal.rejection_reason}</p>
      )}

      {(proposal.revised_as_id ?? null) !== null && (
        <p className="small faint">Revised and saved in its place.</p>
      )}

      {justTurnedDown && mayRevise && !revising && (
        <div className="notice notice--info small" role="status">
          Turned down. If it was nearly right, put it right instead: edit the text, or tell the agent
          what to add or change.
        </div>
      )}

      {mayRevise && !revising && (
        <div className="row gap-2">
          <button type="button" className="btn btn--sm" onClick={() => setRevising(true)}>
            <Pencil size={14} aria-hidden /> Revise
          </button>
          {justTurnedDown && onDismiss !== undefined && (
            <button type="button" className="btn btn--sm btn--ghost" onClick={onDismiss}>
              Leave it turned down
            </button>
          )}
        </div>
      )}

      {mayRevise && revising && (
        <ReviseLearning
          propertyId={propertyId}
          proposal={proposal}
          onSaved={(revision) => {
            setRevising(false)
            onDecided(revision)
          }}
          onCancel={() => setRevising(false)}
        />
      )}

      {proposal.is_open && proposal.is_stale && (
        <div className="notice notice--warning" role="status">
          {proposal.stale_reason ?? 'The entry has changed since this was proposed.'} Approving it
          would overwrite somebody&rsquo;s edit, so it cannot be approved. Turn it down; the next
          review starts from what the entry says now.
        </div>
      )}

      {proposal.is_open && mayManage && (
        <div className="stack stack--tight">
          {isNew && !proposal.is_stale && (
            <label className="small row gap-1">
              <input
                type="checkbox"
                checked={guestSafe}
                onChange={(event) => setGuestSafe(event.target.checked)}
              />
              The agent may tell guests this
            </label>
          )}
          {rejecting && (
            <label className="small stack stack--tight">
              Why not? (optional, kept so it is not proposed again)
              <input
                type="text"
                value={because}
                onChange={(event) => setBecause(event.target.value)}
                placeholder="That changed last month."
              />
            </label>
          )}
          <div className="row gap-2">
            {!proposal.is_stale && (
              <button
                type="button"
                className="btn btn--sm"
                disabled={approve.isPending || reject.isPending}
                onClick={() => approve.mutate()}
              >
                <Check size={14} aria-hidden /> {isNew ? 'Approve and add' : 'Approve and replace'}
              </button>
            )}
            <button
              type="button"
              className="btn btn--sm btn--ghost"
              disabled={approve.isPending || reject.isPending}
              onClick={() => (rejecting ? reject.mutate() : setRejecting(true))}
            >
              <X size={14} aria-hidden /> {rejecting ? 'Confirm turning it down' : 'Turn it down'}
            </button>
          </div>
          {(approve.error || reject.error) && (
            <p role="alert" className="small">
              {(approve.error || reject.error)?.message}
            </p>
          )}
        </div>
      )}
    </article>
  )
}

function RunLog({ runs, timeZone }: { runs: LearningRun[]; timeZone?: string }) {
  if (runs.length === 0) {
    return <p className="small muted">No reviews yet.</p>
  }

  return (
    <ul className="stack stack--tight" aria-label="Review log" style={{ listStyle: 'none', padding: 0, margin: 0 }}>
      {runs.map((run) => {
        const status = RUN_STATUS[run.status] ?? { label: run.status, colour: 'slate' as const }
        const skipped = Object.entries(run.skipped ?? {})

        return (
          <li key={run.id} className="bordered p-2 stack stack--tight small">
            <div className="row row--between">
              <span>
                {formatMoment(run.started_at, { timeZone })}
                {run.trigger === 'manual' && ` · asked for by ${run.requested_by ?? 'somebody'}`}
              </span>
              <Chip label={status.label} colour={status.colour} />
            </div>
            {run.status !== 'skipped' && (
              <span className="faint">
                {run.period_from !== null && run.period_to !== null && (
                  <>
                    {formatDay(run.period_from, { timeZone })} to {formatDay(run.period_to, { timeZone })} ·{' '}
                  </>
                )}
                {run.threads_read} {run.threads_read === 1 ? 'thread' : 'threads'} read ·{' '}
                {run.threads_with_staff} with staff replies · {run.threads_handed_off} after a hand-off ·{' '}
                {run.proposals_made} {run.proposals_made === 1 ? 'proposal' : 'proposals'}
                {run.method !== null && (run.method === 'model' ? ` · by ${run.provider ?? 'AI'}` : ' · without AI')}
              </span>
            )}
            {run.note !== null && <span>{run.note}</span>}
            {skipped.length > 0 && (
              <span className="faint">
                Left out:{' '}
                {skipped.map(([reason, count]) => `${SKIPPED[reason] ?? reason.replace(/_/g, ' ')} (${count})`).join(', ')}
              </span>
            )}
            {run.errors.length > 0 && <span role="alert">{run.errors.join(' ')}</span>}
          </li>
        )
      })}
    </ul>
  )
}
