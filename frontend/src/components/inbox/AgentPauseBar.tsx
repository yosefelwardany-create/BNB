import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { CirclePause, CirclePlay } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { AgentPauseState } from '@/api/types'
import { formatMoment } from '@/lib/datetime'
import { toast } from '@/lib/toast'
import { NewBadge } from '@/components/NewBadge'

/**
 * Whether the agent answers this guest on its own, under the thread's header.
 *
 * Paused, it says why in the specific words (handed to a person, a review
 * risk, a person's note) and since when, and offers to let it answer again.
 * Not paused, it offers to pause it for this guest alone. Nothing here
 * changes the property's settings: only what the agent does for this guest.
 *
 * Letting it answer again needs the right to manage the property's agent,
 * because it undoes a safety stop; pausing needs only the right to message
 * guests, because it can only make the agent more careful.
 */
export function AgentPauseBar({
  conversationId,
  pause,
  agentName,
  guestName,
  timeZone,
  canPause,
  canResume,
}: {
  conversationId: string
  pause: AgentPauseState | null | undefined
  agentName: string | null
  guestName: string | null
  timeZone: string | null
  canPause: boolean
  canResume: boolean
}) {
  const queryClient = useQueryClient()
  const [confirming, setConfirming] = useState(false)
  const [pausing, setPausing] = useState(false)
  const [note, setNote] = useState('')
  const [showAll, setShowAll] = useState(false)
  const agent = agentName ?? 'The agent'
  const guest = guestName ?? 'this guest'

  const refresh = async () => {
    await queryClient.invalidateQueries({ queryKey: ['conversation', conversationId] })
    await queryClient.invalidateQueries({ queryKey: ['conversations'] })
  }
  const failed = (error: unknown, fallback: string) =>
    toast(error instanceof ApiError ? error.message : fallback, { tone: 'error' })

  const resume = useMutation({
    mutationFn: () => api.post(`conversations/${conversationId}/agent-resume`, {}),
    onSuccess: async () => {
      setConfirming(false)
      toast(`${agent} can answer this guest again.`)
      await refresh()
    },
    onError: (error) => failed(error, 'The agent could not be let back in just now.'),
  })

  const pauseIt = useMutation({
    mutationFn: () => api.post(`conversations/${conversationId}/agent-pause`, { note: note.trim() || null }),
    onSuccess: async () => {
      setPausing(false)
      setNote('')
      toast(`${agent} is paused for this guest.`)
      await refresh()
    },
    onError: (error) => failed(error, 'The agent could not be paused just now.'),
  })

  // Nothing to say where the agent does not answer guests on its own anyway.
  if (pause == null || !pause.answers_on_its_own) return null

  if (pause.paused) {
    const [first, ...more] = pause.reasons

    return (
      <div className="agent-pause agent-pause--paused" role="status" aria-label="Agent paused for this guest">
        <CirclePause size={16} aria-hidden className="agent-pause__icon" />
        <div className="agent-pause__text">
          <div>
            <strong>{agent} is paused for this guest</strong>
            <NewBadge feature="inbox-agent-pause" />
            {pause.since !== null && (
              <span className="faint"> · since {formatMoment(pause.since, { timeZone })}</span>
            )}
          </div>
          {first !== undefined && <div className="small">{first.text}</div>}
          {more.length > 0 &&
            (showAll ? (
              more.map((reason) => (
                <div key={`${reason.kind}:${reason.key}`} className="small">
                  {reason.text}
                </div>
              ))
            ) : (
              <button type="button" className="agent-pause__more small" onClick={() => setShowAll(true)}>
                and {more.length} more {more.length === 1 ? 'reason' : 'reasons'}
              </button>
            ))}
          <div className="small faint agent-pause__hint">It drafts replies for a person to check and sends nothing on its own.</div>
          {confirming && (
            <div className="agent-pause__confirm small">
              {agent} will answer {guest}’s next message on its own again where it is sure. A new hand-off or a
              newly flagged review risk, complaint or money claim pauses it again.
            </div>
          )}
        </div>
        <div className="agent-pause__actions">
          {!canResume ? (
            <span className="small faint">Letting it answer again needs permission to manage this property’s agent.</span>
          ) : confirming ? (
            <>
              <button type="button" className="btn btn--sm btn--primary" disabled={resume.isPending} onClick={() => resume.mutate()}>
                Let it answer
              </button>
              <button type="button" className="btn btn--sm" onClick={() => setConfirming(false)}>
                Cancel
              </button>
            </>
          ) : (
            <button type="button" className="btn btn--sm" onClick={() => setConfirming(true)}>
              <CirclePlay size={14} aria-hidden /> Let the agent answer this guest again
            </button>
          )}
        </div>
      </div>
    )
  }

  return (
    <div className="agent-pause" aria-label="Agent for this guest">
      <CirclePlay size={14} aria-hidden className="agent-pause__icon" />
      <div className="agent-pause__text small">
        <span>{agent} answers this guest on its own.</span>
        {pause.resumed !== null && (
          <span className="faint">
            {' '}
            Let back in by {pause.resumed.by ?? 'a person'} · {formatMoment(pause.resumed.at, { timeZone })}
          </span>
        )}
        {pausing && (
          <form
            className="agent-pause__form"
            onSubmit={(event) => {
              event.preventDefault()
              pauseIt.mutate()
            }}
          >
            <label className="field__label" htmlFor={`pause-note-${conversationId}`}>
              Note for the team (optional)
            </label>
            <input
              id={`pause-note-${conversationId}`}
              type="text"
              maxLength={280}
              value={note}
              placeholder="Waiting on the owner about the parking"
              onChange={(event) => setNote(event.target.value)}
            />
            <div className="row">
              <button type="submit" className="btn btn--sm btn--primary" disabled={pauseIt.isPending}>
                Pause
              </button>
              <button type="button" className="btn btn--sm" onClick={() => setPausing(false)}>
                Cancel
              </button>
            </div>
          </form>
        )}
      </div>
      {canPause && !pausing && (
        <div className="agent-pause__actions">
          <button type="button" className="btn btn--ghost btn--sm" onClick={() => setPausing(true)}>
            <CirclePause size={14} aria-hidden /> Pause the agent for this guest
            <NewBadge feature="inbox-agent-pause" />
          </button>
        </div>
      )}
    </div>
  )
}
