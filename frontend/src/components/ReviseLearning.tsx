import { useMutation, useQuery } from '@tanstack/react-query'
import { Check, Sparkles } from 'lucide-react'
import { useId, useState } from 'react'
import { api, ApiError } from '@/api/client'
import type { LearningProposal, LearningRewrite } from '@/api/learning'
import type { PropertyKnowledgeEntry } from '@/api/types'
import { NewBadge } from '@/components/NewBadge'
import { Segmented } from '@/components/Segmented'
import { TextChange } from '@/components/TextChange'

type Mode = 'edit' | 'ask'

/** The knowledge base's reading of "the same topic": case and spacing aside. */
function topicKey(topic: string): string {
  return topic.trim().replace(/\s+/g, ' ').toLowerCase()
}

/**
 * Putting a turned-down learning right, and saving it.
 *
 * Turning a proposal down is often "nearly": the space is 14, not 12. So the
 * person can edit the text themselves, or tell the agent what to add or change
 * and read what it rewrote. Either way the text is theirs to change until they
 * press Save, and the before and after shows exactly what saving writes over
 * what the knowledge base says now. Asking for a rewrite saves nothing.
 *
 * Saved, it goes in as a new proposal, approved by them; the turned-down one
 * keeps its text and reason, so the review still never proposes that again.
 */
export function ReviseLearning({
  propertyId,
  proposal,
  onSaved,
  onCancel,
}: {
  propertyId: string
  proposal: LearningProposal
  onSaved: (revision: LearningProposal) => void
  onCancel: () => void
}) {
  const id = useId()
  const [mode, setMode] = useState<Mode>('edit')
  const [text, setText] = useState(proposal.proposed_text)
  const [instruction, setInstruction] = useState('')
  // Set once the agent has rewritten it: the model that did, sent with the save.
  const [rewrittenBy, setRewrittenBy] = useState<string | null>(null)
  const [guestSafe, setGuestSafe] = useState(false)

  // What the entry says now, which may not be what it said when this was
  // proposed: somebody may have written the topic down since.
  const knowledge = useQuery({
    queryKey: ['property-knowledge', propertyId],
    queryFn: () => api.get<{ data: PropertyKnowledgeEntry[] }>(`properties/${propertyId}/agent/knowledge`),
  })
  const entry = knowledge.data?.data.find((each) => topicKey(each.topic) === topicKey(proposal.topic))
  const currentText = knowledge.isSuccess ? (entry?.content ?? null) : proposal.current_text

  const rewrite = useMutation({
    mutationFn: () =>
      api.post<{ data: LearningRewrite }>(
        `properties/${propertyId}/agent/learning/proposals/${proposal.id}/rewrite`,
        { instruction: instruction.trim() },
      ),
    onSuccess: (response) => {
      if (response === undefined) return
      setText(response.data.text)
      setRewrittenBy(response.data.provider)
    },
  })

  const save = useMutation({
    mutationFn: () =>
      api.post<{ data: LearningProposal }>(`properties/${propertyId}/agent/learning/proposals/${proposal.id}/revise`, {
        text: text.trim(),
        ...(currentText === null ? { guest_safe: guestSafe } : {}),
        ...(rewrittenBy !== null ? { provider: rewrittenBy } : {}),
      }),
    onSuccess: (response) => {
      if (response !== undefined) onSaved(response.data)
    },
  })

  const busy = rewrite.isPending || save.isPending
  // In "tell the agent" the text to save appears once there is a rewrite.
  const showText = mode === 'edit' || rewrittenBy !== null
  const failed = rewrite.error ?? save.error

  return (
    <section className="stack stack--tight revise-learning" aria-labelledby={`${id}-title`}>
      <span className="row gap-1">
        <strong id={`${id}-title`} className="small">
          Put it right
        </strong>
        <NewBadge feature="learning-revise" />
      </span>
      <Segmented<Mode>
        label="How to put it right"
        value={mode}
        onChange={setMode}
        options={[
          { value: 'edit', label: 'Edit the text' },
          { value: 'ask', label: 'Tell the agent what to change' },
        ]}
      />

      {mode === 'ask' && (
        <div className="stack stack--tight">
          <label className="small stack stack--tight">
            What should it add or change?
            <textarea
              rows={2}
              maxLength={1000}
              value={instruction}
              placeholder="It is space 14, not 12. Also say the height limit is 1.9 m."
              onChange={(event) => setInstruction(event.target.value)}
            />
          </label>
          <div className="row">
            <button
              type="button"
              className="btn btn--sm"
              aria-busy={rewrite.isPending}
              disabled={busy || instruction.trim() === ''}
              onClick={() => rewrite.mutate()}
            >
              <Sparkles size={14} aria-hidden /> {rewrite.isPending ? 'Rewriting…' : 'Rewrite it'}
            </button>
          </div>
          {rewrittenBy !== null && (
            <p className="small faint" role="status">
              Rewritten by {rewrittenBy}. Read it, change anything you like, then save. Nothing is saved yet.
            </p>
          )}
        </div>
      )}

      {showText && (
        <>
          <label className="small stack stack--tight">
            Text to save
            <textarea
              rows={Math.min(8, Math.max(3, Math.ceil(text.length / 70)))}
              maxLength={2000}
              value={text}
              onChange={(event) => setText(event.target.value)}
            />
          </label>

          <TextChange before={currentText} after={text} />

          {currentText === null && (
            <label className="small row gap-1">
              <input type="checkbox" checked={guestSafe} onChange={(event) => setGuestSafe(event.target.checked)} />
              The agent may tell guests this
            </label>
          )}
        </>
      )}

      {failed !== null && (
        <p role="alert" className="small">
          {failed instanceof ApiError ? failed.message : 'That did not work. Try again.'}
        </p>
      )}

      <div className="row gap-2">
        {showText && (
          <button
            type="button"
            className="btn btn--sm btn--primary"
            aria-busy={save.isPending}
            disabled={busy || text.trim() === ''}
            onClick={() => save.mutate()}
          >
            <Check size={14} aria-hidden /> {save.isPending ? 'Saving…' : 'Save to knowledge base'}
          </button>
        )}
        <button type="button" className="btn btn--sm btn--ghost" disabled={busy} onClick={onCancel}>
          Cancel
        </button>
      </div>
    </section>
  )
}
