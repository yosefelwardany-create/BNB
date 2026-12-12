import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CircleCheck, CircleX, Info, Share2 } from 'lucide-react'
import { ApiError } from '@/api/client'
import type { KnowledgeShareResponse, KnowledgeShareRow } from '@/api/types'
import { AgentChecklist, AgentDialog, GroupPresets } from '@/components/AgentGroups'
import { agentHubQuery } from '@/lib/agentHub'
import { applyShare, invalidateShared, previewShare } from '@/lib/agentGroups'
import { useAuth } from '@/lib/auth'
import { toast } from '@/lib/toast'
import { NewBadge } from '@/components/NewBadge'

/**
 * "Also add to other agents": one learning, saved to one agent's knowledge
 * base, offered to others.
 *
 * Never automatic. The person picks the agents (all of them, a saved group,
 * or by hand), then reads exactly the text that will be written and what will
 * happen at each agent, and only their second click writes anything. An agent
 * that already knows it, or that they may not change, is left alone and says
 * why.
 */
export function ShareLearning({
  propertyId,
  entryId,
  topic,
  label = 'Also add to other agents',
  ariaLabel,
  className = 'btn btn--sm',
}: {
  /** The property whose knowledge base holds the learning. */
  propertyId: string
  entryId: string
  topic: string
  label?: string
  /** Where the visible label is short ("Share"), the full name of the button. */
  ariaLabel?: string
  className?: string
}) {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)

  if (!can('properties.update')) return null

  return (
    <>
      <button
        type="button"
        className={className}
        aria-haspopup="dialog"
        aria-label={ariaLabel}
        onClick={() => setOpen(true)}
      >
        <Share2 size={14} aria-hidden /> {label}
      </button>
      {open && (
        <ShareDialog propertyId={propertyId} entryId={entryId} topic={topic} onClose={() => setOpen(false)} />
      )}
    </>
  )
}

type Step = 'choose' | 'review' | 'done'

function ShareDialog({
  propertyId,
  entryId,
  topic,
  onClose,
}: {
  propertyId: string
  entryId: string
  topic: string
  onClose: () => void
}) {
  const queryClient = useQueryClient()
  const hub = useQuery(agentHubQuery())
  const [step, setStep] = useState<Step>('choose')
  const [targets, setTargets] = useState<string[]>([])
  const [guestSafe, setGuestSafe] = useState<boolean | null>(null)

  // Every agent this person can see, but the one it was learned by.
  const others = (hub.data?.data ?? []).filter((agent) => agent.property_id !== propertyId)
  const chosen = targets.filter((id) => others.some((agent) => agent.property_id === id))
  const request = { propertyId, entryId, targets: chosen }

  const preview = useMutation({
    mutationFn: () => previewShare(request),
    onSuccess: (response) => {
      setGuestSafe(response.meta.guest_safe)
      setStep('review')
    },
  })

  const apply = useMutation({
    mutationFn: () => applyShare(request, guestSafe ?? preview.data?.meta.guest_safe ?? false),
    onSuccess: (response) => {
      setStep('done')
      const added = response.data.filter((row) => row.status === 'added').map((row) => row.property_id)
      invalidateShared(queryClient, [propertyId, ...added])
      toast(
        added.length === 0
          ? 'Nothing was added'
          : `Added to ${added.length} ${added.length === 1 ? 'agent' : 'agents'}`,
      )
    },
  })

  const busy = preview.isPending || apply.isPending
  const shown: KnowledgeShareResponse | undefined = step === 'done' ? apply.data : preview.data
  const willAdd = preview.data?.data.filter((row) => row.status === 'will_add').length ?? 0

  const title =
    step === 'done' && apply.data !== undefined
      ? doneTitle(apply.data)
      : `Also add “${topic}” to other agents`

  return (
    <AgentDialog title={title} busy={busy} onClose={onClose} className="share-learning">
      {step === 'choose' && (
        <>
          <p className="small muted">
            Choose the agents that should know this too. Nothing is added until you have read what will be written and
            confirmed it. <NewBadge feature="learning-sharing" />
          </p>

          {hub.error !== null && (
            <div className="notice notice--error small" role="alert">
              {hub.error instanceof ApiError ? hub.error.message : 'The agents could not be loaded.'}
            </div>
          )}

          <GroupPresets agents={others} picked={chosen} onPick={setTargets} label="Choose agents by group" />
          <AgentChecklist agents={others} value={chosen} onChange={setTargets} label="Agents to add it to" />

          {preview.error !== null && (
            <div className="notice notice--error small" role="alert">
              {preview.error instanceof ApiError ? preview.error.message : 'It could not be checked.'}
            </div>
          )}

          <div className="row row--between">
            <button type="button" className="btn" onClick={onClose} disabled={busy}>
              Cancel
            </button>
            <button
              type="button"
              className="btn btn--primary"
              disabled={busy || chosen.length === 0}
              onClick={() => preview.mutate()}
            >
              {preview.isPending ? 'Checking…' : `Review for ${count(chosen.length)}`}
            </button>
          </div>
        </>
      )}

      {step !== 'choose' && shown !== undefined && (
        <>
          <figure className="share-learning__text">
            <figcaption className="small faint">
              {step === 'review' ? 'Exactly what will be added' : 'What was added'}
            </figcaption>
            <p className="share-learning__topic">{shown.meta.topic}</p>
            <p className="share-learning__content">{shown.meta.content}</p>
          </figure>

          {step === 'review' && (
            <label className="row small share-learning__safe">
              <input
                type="checkbox"
                role="switch"
                className="switch"
                checked={guestSafe ?? shown.meta.guest_safe}
                onChange={(event) => setGuestSafe(event.target.checked)}
              />
              The agents may tell guests this
            </label>
          )}

          <ul className="agent-switch-dialog__list" aria-label={step === 'review' ? 'What will happen' : 'What happened'}>
            {shown.data.map((row) => (
              <ShareRow key={row.property_id} row={row} />
            ))}
          </ul>

          {apply.error !== null && (
            <div className="notice notice--error small" role="alert">
              {apply.error instanceof ApiError ? apply.error.message : 'It could not be added.'}
            </div>
          )}

          <div className="row row--between">
            {step === 'review' ? (
              <>
                <button type="button" className="btn" onClick={() => setStep('choose')} disabled={busy}>
                  Back
                </button>
                <button
                  type="button"
                  className="btn btn--primary"
                  disabled={busy || willAdd === 0}
                  onClick={() => apply.mutate()}
                >
                  {apply.isPending ? 'Adding…' : willAdd === 0 ? 'Nothing to add' : `Add to ${count(willAdd)}`}
                </button>
              </>
            ) : (
              <button type="button" className="btn btn--primary" onClick={onClose}>
                Close
              </button>
            )}
          </div>
        </>
      )}
    </AgentDialog>
  )
}

function count(n: number): string {
  return `${n} ${n === 1 ? 'agent' : 'agents'}`
}

function doneTitle(response: KnowledgeShareResponse): string {
  const added = response.data.filter((row) => row.status === 'added').length

  return added === response.data.length
    ? `Added to all ${response.data.length}`
    : `Added to ${added} of ${response.data.length}`
}

const ROW_TEXT: Record<KnowledgeShareRow['status'], string> = {
  will_add: 'Will be added to its knowledge base.',
  added: 'Added to its knowledge base.',
  already_knows: 'Already knows this.',
  refused: 'Left out.',
}

function ShareRow({ row }: { row: KnowledgeShareRow }) {
  const tone = row.status === 'refused' ? 'is-refused' : row.status === 'already_knows' ? 'is-same' : 'is-ok'
  const Mark = row.status === 'refused' ? CircleX : row.status === 'already_knows' ? Info : CircleCheck

  return (
    <li className={`agent-switch-dialog__row ${tone}`}>
      <span className="agent-switch-dialog__mark" aria-hidden="true">
        <Mark size={18} />
      </span>
      <span className="agent-switch-dialog__who">
        <strong>{row.agent_name ?? row.property_name ?? 'This agent'}</strong>
        {row.agent_name !== null && row.property_name !== null && (
          <span className="small faint">{row.property_name}</span>
        )}
        <span className="small">
          {row.status === 'refused'
            ? `Left out: ${row.reason ?? 'refused.'}`
            : row.status === 'already_knows'
              ? (row.reason ?? ROW_TEXT.already_knows)
              : ROW_TEXT[row.status]}
        </span>
      </span>
    </li>
  )
}
