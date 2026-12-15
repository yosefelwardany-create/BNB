import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { Check, Pencil, Send, Trash2, X } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { HeldDraft, Message } from '@/api/types'
import { formatMoment } from '@/lib/datetime'
import { NewBadge } from '@/components/NewBadge'

interface SendResult {
  data: Message
  notice: string | null
  held_draft: HeldDraft | null
}

/**
 * The reply the agent held for review, with what can be done about it.
 *
 * Drawn inside the internal note that keeps it, because that is where it has
 * always been, and a draft is not a message: nothing here has reached the
 * guest until "Send" says so. Send posts the words through the conversation's
 * own send — the same endpoint, permission and channel as a typed reply —
 * with which draft it was, so the server can send it once and mark it. Edit
 * opens the words in place, with its own Send and Cancel. Discard keeps the
 * note, marked, dimmed and folded.
 *
 * A send the channel refuses leaves the draft waiting, with the reason, so it
 * can be tried again; a send that only reached a local transport says so on
 * the draft rather than claiming the guest has it.
 *
 * Its X dismisses it: the note leaves the thread for good, for everybody,
 * and a draft still waiting is discarded with it (the server does both in
 * one step, so it cannot be sent by somebody who saw it a moment ago).
 */
export function HeldDraftCard({
  conversationId,
  note,
  draft,
  canSend,
  canSendDirect,
  timeZone,
  onSent,
  onChanged,
  onDismissed,
}: {
  conversationId: string
  /** The internal note the draft is kept on. */
  note: Message
  draft: HeldDraft
  /** May answer guests at all: `messages.send`. */
  canSend: boolean
  /**
   * May send from here right now. Off while the composer is recording a reply
   * the person sends elsewhere, as for the suggested replies.
   */
  canSendDirect: boolean
  timeZone: string | null
  /** The draft went: the reply it became. */
  onSent: (message: Message) => void
  /** Something about the draft changed on the server: read the thread again. */
  onChanged: () => void
  /** Dismissed with its X: the note as the server now has it. */
  onDismissed?: (note: Message) => void
}) {
  const [editing, setEditing] = useState(false)
  const [text, setText] = useState(draft.reply)
  const [showDiscarded, setShowDiscarded] = useState(false)
  const [refused, setRefused] = useState<string | null>(null)

  const send = useMutation({
    mutationFn: (body: string) =>
      api.post<SendResult>(`conversations/${conversationId}/messages`, { body, held_draft_id: note.id }),
    onMutate: () => setRefused(null),
    onSuccess: (result) => {
      // On the thread, marked failed, as any refused reply is; the draft is
      // not spent by it.
      if (result.data.status === 'failed' || result.held_draft?.state !== 'sent') {
        setRefused(
          result.held_draft?.last_failure?.reason ?? result.data.failure_reason ?? 'The channel did not take the message.',
        )
        onChanged()
        return
      }

      setEditing(false)
      onSent(result.data)
    },
    // Already sent or discarded by somebody else: show what it is now.
    onError: onChanged,
  })

  const discard = useMutation({
    mutationFn: () => api.post(`conversations/${conversationId}/held-drafts/${note.id}/discard`),
    onSuccess: onChanged,
    onError: onChanged,
  })

  const dismiss = useMutation({
    mutationFn: () => api.post<{ data: Message }>(`conversations/${conversationId}/held-drafts/${note.id}/dismiss`),
    onSuccess: (result) => (onDismissed !== undefined ? onDismissed(result.data) : onChanged()),
    onError: onChanged,
  })

  const pending = draft.state === 'pending'
  const busy = send.isPending || discard.isPending || dismiss.isPending
  const discarded = draft.state === 'discarded'
  const empty = text.trim() === ''

  /*
   * Why the last attempt did not go. A refusal by the channel, or a send that
   * stopped, leaves the draft to try again and says so; a conflict (somebody
   * else sent or discarded it first) is said as it is.
   */
  const failure: { text: string; retry: boolean } | null =
    send.error !== null
      ? send.error instanceof ApiError
        ? { text: send.error.message, retry: !send.error.isConflict }
        : { text: 'The draft could not be sent.', retry: true }
      : discard.error !== null || dismiss.error !== null
        ? {
            text:
              (discard.error ?? dismiss.error) instanceof ApiError
                ? (discard.error ?? dismiss.error)!.message
                : discard.error !== null
                  ? 'The draft could not be discarded.'
                  : 'The draft could not be dismissed.',
            retry: false,
          }
        : refused !== null
          ? { text: refused, retry: true }
          : pending && draft.last_failure?.reason != null
            ? { text: draft.last_failure.reason, retry: true }
            : null

  return (
    <div className={`held-draft held-draft--${draft.state}`}>
      <div className="small held-draft__head">
        <div>
          <strong>Automatic reply held for review</strong>
          <NewBadge feature="held-draft-send" />
          {draft.reason !== '' && <div className="faint mt-1">{draft.reason}</div>}
        </div>
        {/* Not while somebody is sending it: that has to finish first. */}
        {canSend && draft.state !== 'sending' && (
          <button
            type="button"
            className="btn btn--ghost btn--sm held-draft__dismiss"
            aria-label="Dismiss held reply"
            title={pending ? 'Dismiss: discard this draft and take it off the thread' : 'Dismiss: take this off the thread'}
            disabled={busy}
            onClick={() => dismiss.mutate()}
          >
            <X size={14} aria-hidden />
          </button>
        )}
      </div>

      {discarded && !showDiscarded ? null : editing && pending && canSend ? (
        <textarea
          className="held-draft__text"
          aria-label="Edit the draft"
          rows={Math.min(10, Math.max(3, Math.ceil(text.length / 60)))}
          value={text}
          autoFocus
          onChange={(event) => setText(event.target.value)}
        />
      ) : (
        <div className="held-draft__text held-draft__text--read">
          <span className="held-draft__label">Draft</span>
          {draft.reply}
        </div>
      )}

      {draft.is_simulated && !discarded && (
        <p className="small faint">Composed locally, not by a model: no language model is configured.</p>
      )}

      {failure !== null && (
        <div className="notice notice--error small" role="alert">
          {failure.retry && pending
            ? `Not sent: ${sentence(failure.text)} The draft is still here to send again.`
            : failure.text}
        </div>
      )}

      {draft.state === 'sent' && (
        <div className="held-draft__status small" role="status">
          <Check size={14} aria-hidden />
          <span>
            {draft.delivery_simulated ? 'Recorded, not delivered' : 'Sent to the guest'}
            {draft.by !== null && ` by ${draft.by}`}
            {draft.at !== null && ` · ${formatMoment(draft.at, { timeZone })}`}
            {draft.edited && ' · edited'}
            {draft.delivery_simulated && ' · no live channel carried it'}
          </span>
        </div>
      )}

      {draft.state === 'sending' && (
        <div className="held-draft__status small faint" role="status">
          Being sent by somebody right now…
        </div>
      )}

      {discarded && (
        <div className="held-draft__status small faint">
          <span>
            Discarded{draft.by !== null && ` by ${draft.by}`}
            {draft.at !== null && ` · ${formatMoment(draft.at, { timeZone })}`}
          </span>
          <button
            type="button"
            className="btn btn--ghost btn--sm"
            aria-expanded={showDiscarded}
            onClick={() => setShowDiscarded((open) => !open)}
          >
            {showDiscarded ? 'Hide draft' : 'Show draft'}
          </button>
        </div>
      )}

      {pending && canSend && (
        <div className="held-draft__actions">
          {editing ? (
            <>
              <button
                type="button"
                className="btn btn--sm btn--ghost"
                disabled={busy}
                onClick={() => {
                  setEditing(false)
                  setText(draft.reply)
                }}
              >
                Cancel
              </button>
              {canSendDirect && (
                <button
                  type="button"
                  className="btn btn--sm btn--primary"
                  aria-label="Send edited draft"
                  disabled={busy || empty}
                  onClick={() => send.mutate(text)}
                >
                  <Send size={13} aria-hidden /> {send.isPending ? 'Sending…' : 'Send'}
                </button>
              )}
            </>
          ) : (
            <>
              <button
                type="button"
                className="btn btn--sm btn--ghost"
                aria-label="Discard draft"
                disabled={busy}
                onClick={() => discard.mutate()}
              >
                <Trash2 size={13} aria-hidden /> {discard.isPending ? 'Discarding…' : 'Discard'}
              </button>
              {canSendDirect && (
                <>
                  <button
                    type="button"
                    className="btn btn--sm"
                    aria-label="Edit draft"
                    disabled={busy}
                    onClick={() => setEditing(true)}
                  >
                    <Pencil size={13} aria-hidden /> Edit
                  </button>
                  <button
                    type="button"
                    className="btn btn--sm btn--primary"
                    aria-label="Send draft"
                    disabled={busy}
                    onClick={() => send.mutate(draft.reply)}
                  >
                    <Send size={13} aria-hidden /> {send.isPending ? 'Sending…' : 'Send'}
                  </button>
                </>
              )}
            </>
          )}
        </div>
      )}
    </div>
  )
}

/** A reason, ending as a sentence ends. */
function sentence(text: string): string {
  const trimmed = text.trim()

  return /[.!?]$/.test(trimmed) ? trimmed : `${trimmed}.`
}
