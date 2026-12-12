import { useId, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CircleCheck, GraduationCap } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { PropertyKnowledgeEntry, ReplyLearning } from '@/api/types'
import { ShareLearning } from '@/components/ShareLearning'
import { toast } from '@/lib/toast'

/**
 * "Anything new the agent should learn from this?", under a reply a person
 * just sent from one of the agent's drafts.
 *
 * The server is asked once for a suggested knowledge entry. When it has none —
 * no model behind the property, nothing new in the reply, or the fact is
 * already written down — nothing is drawn at all: a prompt that appears after
 * every send with nothing in it teaches people to dismiss it. When it has one,
 * the topic and the words are the person's to change, and nothing is saved
 * until they press Save, through the knowledge base's own endpoint. Nothing
 * here reaches the guest.
 *
 * Once saved, it offers to add the same entry to other agents. That is only
 * an offer: it opens a chooser, and nothing reaches another agent until the
 * person has read the text and confirmed.
 *
 * The caller shows it only to people who may change the property
 * (`properties.update`).
 */
export function LearningPrompt({
  conversationId,
  messageId,
  propertyId,
  onDone,
}: {
  conversationId: string
  /** The reply that was sent. */
  messageId: string
  propertyId: string
  /** Saved or skipped: the prompt goes. */
  onDone: () => void
}) {
  const suggestion = useQuery({
    queryKey: ['reply-learning', messageId],
    queryFn: () =>
      api.post<{ data: ReplyLearning | null }>(`conversations/${conversationId}/messages/${messageId}/learning`),
    // One question per reply: it spends a model call, and the answer does
    // not change while the prompt is on screen.
    staleTime: Infinity,
    retry: false,
    refetchOnWindowFocus: false,
  })

  const found = suggestion.data?.data ?? null

  // Still asking, could not ask, or nothing to learn: nothing to show.
  if (found === null) return null

  return <LearningForm key={messageId} found={found} propertyId={propertyId} onDone={onDone} />
}

function LearningForm({
  found,
  propertyId,
  onDone,
}: {
  found: ReplyLearning
  propertyId: string
  onDone: () => void
}) {
  const queryClient = useQueryClient()
  const id = useId()
  const [topic, setTopic] = useState(found.topic)
  const [content, setContent] = useState(found.content)
  const [guestSafe, setGuestSafe] = useState(true)
  const [saved, setSaved] = useState<{ id: string; topic: string } | null>(null)

  // Saving under a topic that exists replaces that entry, and leaves who may
  // read it as it was. A new entry is the guest agent's to use unless turned
  // off: it is what a guest was just told.
  const replacing =
    found.current_content !== null && topic.trim().toLowerCase() === found.topic.trim().toLowerCase()

  const save = useMutation({
    mutationFn: () =>
      api.post<{ data: Partial<PropertyKnowledgeEntry> | null }>(`properties/${propertyId}/agent/knowledge`, {
        topic: topic.trim(),
        content: content.trim(),
        ...(replacing ? {} : { guest_safe: guestSafe }),
      }),
    onSuccess: (response) => {
      void queryClient.invalidateQueries({ queryKey: ['property-knowledge'] })
      toast('Saved to the knowledge base. The agent uses it from its next answer.')

      // Offer it to the other agents where the entry can be named; otherwise done.
      const entry = response?.data
      if (typeof entry?.id === 'string' && entry.id !== '') setSaved({ id: entry.id, topic: entry.topic ?? topic.trim() })
      else onDone()
    },
  })

  if (saved !== null) {
    return (
      <section className="learning-prompt learning-prompt--saved" aria-labelledby={`${id}-saved`}>
        <div className="learning-prompt__header">
          <CircleCheck size={15} aria-hidden />
          <strong id={`${id}-saved`}>Saved to this agent&rsquo;s knowledge base.</strong>
        </div>
        <p className="small faint">Other agents may need it too. Nothing is added to them unless you choose.</p>
        <div className="learning-prompt__actions">
          <button type="button" className="btn btn--ghost btn--sm" onClick={onDone}>
            Done
          </button>
          <ShareLearning propertyId={propertyId} entryId={saved.id} topic={saved.topic} />
        </div>
      </section>
    )
  }

  return (
    <section className="learning-prompt" aria-labelledby={`${id}-title`}>
      <div className="learning-prompt__header">
        <GraduationCap size={15} aria-hidden />
        <strong id={`${id}-title`}>Anything new the agent should learn from this?</strong>
      </div>
      <p className="small faint">
        Suggested from this reply. Change it as you like; nothing is saved until you choose.
      </p>

      <form
        className="learning-prompt__form"
        onSubmit={(event) => {
          event.preventDefault()
          if (topic.trim() !== '' && content.trim() !== '') save.mutate()
        }}
      >
        <label className="field">
          <span className="field__label">Topic</span>
          <input type="text" value={topic} maxLength={120} onChange={(event) => setTopic(event.target.value)} />
        </label>
        <label className="field">
          <span className="field__label">What the agent should know</span>
          <textarea
            rows={Math.min(6, Math.max(2, Math.ceil(content.length / 70)))}
            value={content}
            maxLength={2000}
            onChange={(event) => setContent(event.target.value)}
          />
        </label>

        {replacing ? (
          <div className="small learning-prompt__current">
            <span className="faint">This replaces what “{found.topic}” says now:</span> {found.current_content}
          </div>
        ) : (
          <label className="row small learning-prompt__safe">
            <input
              type="checkbox"
              role="switch"
              className="switch"
              checked={guestSafe}
              onChange={(event) => setGuestSafe(event.target.checked)}
            />
            The agent may tell guests this
          </label>
        )}

        {save.error !== null && (
          <div className="notice notice--error small" role="alert">
            {save.error instanceof ApiError ? save.error.message : 'It could not be saved.'}
          </div>
        )}

        <div className="learning-prompt__actions">
          <button type="button" className="btn btn--ghost btn--sm" onClick={onDone} disabled={save.isPending}>
            Skip
          </button>
          <button
            type="submit"
            className="btn btn--primary btn--sm"
            disabled={save.isPending || topic.trim() === '' || content.trim() === ''}
          >
            {save.isPending ? 'Saving…' : 'Save to knowledge base'}
          </button>
        </div>
      </form>
    </section>
  )
}
