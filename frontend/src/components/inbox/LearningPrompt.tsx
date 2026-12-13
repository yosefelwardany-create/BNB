import { useId, useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CircleAlert, CircleCheck, GraduationCap } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { PropertyKnowledgeEntry, ReplyLearning } from '@/api/types'
import { NewBadge } from '@/components/NewBadge'
import { ShareLearning } from '@/components/ShareLearning'
import { propertyOptionsQuery } from '@/lib/options'
import { toast } from '@/lib/toast'

/** What the server says happened to each listing a learning was saved to. */
export interface SavedListing {
  property_id: string
  property_name: string | null
  /** saved (this listing), added, already_knows or refused. */
  status: string
  ok: boolean
  reason: string | null
}

interface SaveResponse {
  data: Partial<PropertyKnowledgeEntry> | null
  meta?: { outcome?: string; listings?: SavedListing[]; saved_count?: number }
}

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
 * "Apply to listings" saves the same entry to other listings in one go: this
 * conversation's listing is always included, others can be picked one by one,
 * or "All listings" takes every listing the person may change. The server
 * checks each one again and never overwrites a listing that says something
 * else under that topic; the saved panel says what happened to each.
 *
 * Saved to this listing alone, it still offers to add the entry to other
 * agents. That is only an offer: it opens a chooser, and nothing reaches
 * another agent until the person has read the text and confirmed.
 *
 * Both panels are marked `data-keep-scroll`: typing, pressing and the saved
 * panel replacing the form are not new messages, so the conversation must not
 * jump to its latest bubble because of them (see useStickToBottom).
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
  const [saved, setSaved] = useState<{ id: string | null; topic: string; listings: SavedListing[]; count: number } | null>(
    null,
  )
  const [picked, setPicked] = useState<ReadonlySet<string>>(() => new Set())
  const [allListings, setAllListings] = useState(false)

  // The other listings that can be picked: archived ones answer nobody.
  const properties = useQuery(propertyOptionsQuery())
  const others = useMemo(
    () =>
      (properties.data?.data ?? [])
        .filter((property) => property.id !== propertyId && property.status !== 'archived')
        .map((property) => ({ id: property.id, name: property.name })),
    [properties.data, propertyId],
  )
  const here = (properties.data?.data ?? []).find((property) => property.id === propertyId)?.name ?? 'This listing'
  const extra = allListings ? others.length : picked.size

  function toggle(listingId: string) {
    setPicked((current) => {
      const next = new Set(current)
      if (next.has(listingId)) next.delete(listingId)
      else next.add(listingId)
      return next
    })
  }

  // Saving under a topic that exists replaces that entry, and leaves who may
  // read it as it was. A new entry is the guest agent's to use unless turned
  // off: it is what a guest was just told.
  const replacing =
    found.current_content !== null && topic.trim().toLowerCase() === found.topic.trim().toLowerCase()

  const save = useMutation({
    mutationFn: () =>
      api.post<SaveResponse>(`properties/${propertyId}/agent/knowledge`, {
        topic: topic.trim(),
        content: content.trim(),
        ...(replacing ? {} : { guest_safe: guestSafe }),
        ...(allListings ? { all_listings: true } : picked.size > 0 ? { property_ids: [...picked] } : {}),
      }),
    onSuccess: (response) => {
      void queryClient.invalidateQueries({ queryKey: ['property-knowledge'] })

      const listings = response?.meta?.listings ?? []
      const count = response?.meta?.saved_count ?? 1
      toast(
        count > 1
          ? `Saved to ${count} listings. Their agents use it from their next answer.`
          : 'Saved to the knowledge base. The agent uses it from its next answer.',
      )

      const entry = response?.data
      const entryId = typeof entry?.id === 'string' && entry.id !== '' ? entry.id : null
      const askedForOthers = listings.length > 1

      // Saved here alone and nameable: offer it to the other agents. Asked for
      // other listings too: say what happened to each. Otherwise done.
      if (entryId === null && !askedForOthers) onDone()
      else setSaved({ id: entryId, topic: entry?.topic ?? topic.trim(), listings, count })
    },
  })

  if (saved !== null) {
    const refused = saved.listings.filter((listing) => !listing.ok)
    const askedForOthers = saved.listings.length > 1

    return (
      <section
        className="learning-prompt learning-prompt--saved"
        aria-labelledby={`${id}-saved`}
        data-keep-scroll
      >
        <div className="learning-prompt__header">
          <CircleCheck size={15} aria-hidden />
          <strong id={`${id}-saved`} role="status">
            {saved.count > 1 ? `Saved to ${saved.count} listings.` : 'Saved to this agent’s knowledge base.'}
          </strong>
        </div>

        {refused.length > 0 && (
          <ul className="learning-prompt__refused small">
            {refused.map((listing) => (
              <li key={listing.property_id}>
                <CircleAlert size={13} aria-hidden />
                <span>
                  <strong>{listing.property_name ?? 'A listing'}</strong>: {listing.reason ?? 'not added.'}
                </span>
              </li>
            ))}
          </ul>
        )}

        {!askedForOthers && (
          <p className="small faint">Other agents may need it too. Nothing is added to them unless you choose.</p>
        )}
        <div className="learning-prompt__actions">
          <button type="button" className="btn btn--ghost btn--sm" onClick={onDone}>
            Done
          </button>
          {!askedForOthers && saved.id !== null && (
            <ShareLearning propertyId={propertyId} entryId={saved.id} topic={saved.topic} />
          )}
        </div>
      </section>
    )
  }

  return (
    <section className="learning-prompt" aria-labelledby={`${id}-title`} data-keep-scroll>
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

        {others.length > 0 && (
          <fieldset className="learning-prompt__listings" disabled={save.isPending}>
            <legend className="field__label">
              Apply to listings <NewBadge feature="learning-listings" />
            </legend>
            <div className="learning-prompt__chips">
              <label className="learning-chip learning-chip--locked" title="This conversation’s listing is always included">
                <input type="checkbox" checked readOnly disabled />
                <span>{here}</span>
              </label>
              {others.map((listing) => (
                <label key={listing.id} className="learning-chip">
                  <input
                    type="checkbox"
                    checked={allListings || picked.has(listing.id)}
                    disabled={allListings}
                    onChange={() => toggle(listing.id)}
                  />
                  <span>{listing.name}</span>
                </label>
              ))}
            </div>
            <label className="row small learning-prompt__all">
              <input
                type="checkbox"
                role="switch"
                className="switch"
                checked={allListings}
                onChange={(event) => setAllListings(event.target.checked)}
              />
              All listings ({others.length + 1})
            </label>
            <span className="small faint" aria-live="polite">
              {extra > 0 ? `Saves to ${extra + 1} listings.` : 'Saves to this listing only.'}
            </span>
          </fieldset>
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
            aria-busy={save.isPending}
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
