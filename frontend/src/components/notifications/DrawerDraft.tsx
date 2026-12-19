import { useState } from 'react'
import { createPortal } from 'react-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Check, MessageSquare, Pencil, Send, Trash2, X } from 'lucide-react'
import { Link } from 'react-router-dom'
import { api, ApiError } from '@/api/client'
import type { NotificationAction } from '@/api/changeRequests'
import type { HeldDraft, Message } from '@/api/types'
import { clearDraftsAfterSend } from '@/components/inbox/draftsAfterSend'
import { formatMoment } from '@/lib/datetime'
import { toast } from '@/lib/toast'

type HeldDraftAction = Extract<NotificationAction, { kind: 'held_draft' }>

interface SendResult {
  data: Message
  notice: string | null
  held_draft: HeldDraft | null
}

/**
 * A reply the agent held for review, answered from the bell.
 *
 * Send posts the words through the conversation's own send, with the draft it
 * is — the endpoint, permission and channel rules a reply typed in the thread
 * goes through, go-live and a paused agent included — after the person
 * confirms who it goes to. Edit opens the words in place first. Discard keeps
 * the note in the thread, marked. A draft already sent or discarded by
 * somebody else says so instead of offering buttons.
 */
export function DrawerDraft({
  action,
  onActed,
  onChanged,
  onNavigate,
}: {
  action: HeldDraftAction
  /** Something was done: the notification can be marked read. */
  onActed: () => void
  /** The draft may have changed elsewhere: read it again. */
  onChanged: () => void
  /** Leaving for the thread. */
  onNavigate?: () => void
}) {
  const { draft, conversation_id: conversationId, note_id: noteId, can_send: canSend, timezone } = action
  const queryClient = useQueryClient()
  const [editing, setEditing] = useState(false)
  const [text, setText] = useState(draft?.reply ?? '')
  const [confirming, setConfirming] = useState(false)
  const [refused, setRefused] = useState<string | null>(null)
  const guest = action.guest ?? 'the guest'
  const threadLink = `/inbox?conversation=${conversationId}`

  const send = useMutation({
    mutationFn: (body: string) =>
      api.post<SendResult>(`conversations/${conversationId}/messages`, { body, held_draft_id: noteId }),
    onMutate: () => setRefused(null),
    onSuccess: (result) => {
      if (result.data.status === 'failed' || result.held_draft?.state !== 'sent') {
        setRefused(result.held_draft?.last_failure?.reason ?? result.data.failure_reason ?? 'The channel did not take the message.')
        setConfirming(false)
        onChanged()
        return
      }

      setConfirming(false)
      setEditing(false)
      toast(result.held_draft.delivery_simulated ? 'Reply recorded, not delivered' : 'Reply sent', {
        body: result.notice ?? undefined,
      })
      // The thread, if open, shows the reply, and the other drafts from
      // before it go.
      void queryClient.invalidateQueries({ queryKey: ['conversation', conversationId] })
      void queryClient.invalidateQueries({ queryKey: ['conversations'] })
      clearDraftsAfterSend(queryClient, conversationId, result.data, noteId ?? undefined)
      onActed()
    },
    onError: onChanged,
  })

  const discard = useMutation({
    mutationFn: () => api.post(`conversations/${conversationId}/held-drafts/${noteId}/discard`),
    onSuccess: () => {
      toast('Draft discarded', { body: 'It stays in the thread, marked as discarded.' })
      onActed()
    },
    onError: onChanged,
  })

  if (draft === null || noteId === null) {
    return (
      <div className="drawer-draft small">
        <p className="faint">{action.message}</p>
        <Link className="btn btn--sm btn--ghost" to={threadLink} onClick={onNavigate}>
          <MessageSquare size={14} aria-hidden /> Open thread
        </Link>
      </div>
    )
  }

  const pending = draft.state === 'pending'
  const busy = send.isPending || discard.isPending
  const failure =
    discard.error !== null
      ? discard.error instanceof ApiError
        ? discard.error.message
        : 'The draft could not be discarded.'
      : refused ?? (pending ? (draft.last_failure?.reason ?? null) : null)

  return (
    <div className={`drawer-draft drawer-draft--${draft.state}`} role="group" aria-label={`Held reply to ${guest}`}>
      {editing && pending && canSend ? (
        <textarea
          className="drawer-draft__text"
          aria-label="Edit the reply"
          rows={4}
          value={text}
          autoFocus
          onChange={(event) => setText(event.target.value)}
        />
      ) : (
        <p className="drawer-draft__text drawer-draft__text--read">{draft.reply}</p>
      )}

      {failure !== null && (
        <div className="notice notice--error small" role="alert">
          Not sent: {failure} The draft is still here.
        </div>
      )}

      {draft.state === 'sent' && (
        <p className="drawer-draft__status small" role="status">
          <Check size={13} aria-hidden /> {draft.delivery_simulated ? 'Recorded, not delivered' : 'Sent'}
          {draft.by !== null && ` by ${draft.by}`}
          {draft.at !== null && ` · ${formatMoment(draft.at, { timeZone: timezone })}`}
          {draft.edited === true && ' · edited'}
        </p>
      )}
      {draft.state === 'sending' && (
        <p className="drawer-draft__status small faint" role="status">
          Being sent by somebody right now…
        </p>
      )}
      {draft.state === 'discarded' && (
        <p className="drawer-draft__status small faint" role="status">
          Discarded{draft.by !== null && ` by ${draft.by}`}
          {draft.at !== null && ` · ${formatMoment(draft.at, { timeZone: timezone })}`}
        </p>
      )}

      <div className="drawer-draft__actions">
        {pending && canSend && !editing && (
          <>
            <button type="button" className="btn btn--sm btn--primary" disabled={busy} onClick={() => { send.reset(); setConfirming(true) }}>
              <Send size={13} aria-hidden /> Send
            </button>
            <button type="button" className="btn btn--sm" disabled={busy} onClick={() => { setText(draft.reply); setEditing(true) }}>
              <Pencil size={13} aria-hidden /> Edit
            </button>
            <button type="button" className="btn btn--sm btn--ghost" disabled={busy} onClick={() => discard.mutate()}>
              <Trash2 size={13} aria-hidden /> Discard
            </button>
          </>
        )}
        {pending && canSend && editing && (
          <>
            <button
              type="button"
              className="btn btn--sm btn--primary"
              disabled={busy || text.trim() === ''}
              onClick={() => { send.reset(); setConfirming(true) }}
            >
              <Send size={13} aria-hidden /> Send edited reply
            </button>
            <button type="button" className="btn btn--sm btn--ghost" disabled={busy} onClick={() => setEditing(false)}>
              Cancel
            </button>
          </>
        )}
        <Link className="btn btn--sm btn--ghost" to={threadLink} onClick={onNavigate}>
          <MessageSquare size={13} aria-hidden /> Open thread
        </Link>
      </div>
      {pending && !canSend && <p className="small faint">Sending replies takes the permission to message guests.</p>}

      {confirming &&
        createPortal(
          <div className="dialog-backdrop" role="presentation" onClick={() => setConfirming(false)}>
            <div
              className="dialog"
              role="dialog"
              aria-modal="true"
              aria-label={`Send this reply to ${guest}?`}
              onClick={(event) => event.stopPropagation()}
            >
              <header className="dialog__header row row--between">
                <h2>Send this reply to {guest}?</h2>
                <button type="button" className="btn btn--ghost btn--sm" onClick={() => setConfirming(false)} aria-label="Close">
                  <X size={16} aria-hidden />
                </button>
              </header>
              <div className="dialog__body stack">
                <p className="drawer-draft__text drawer-draft__text--read">{editing ? text : draft.reply}</p>
                <p className="small faint">It goes to the guest on the thread’s channel, exactly as a reply typed in the thread.</p>
                {send.error !== null && (
                  <div className="notice notice--error" role="alert">
                    {send.error instanceof ApiError ? send.error.message : 'The reply could not be sent.'}
                  </div>
                )}
                <div className="row">
                  <button
                    type="button"
                    className="btn btn--primary"
                    disabled={send.isPending}
                    onClick={() => send.mutate(editing ? text.trim() : draft.reply)}
                  >
                    Send reply
                  </button>
                  <button type="button" className="btn" onClick={() => setConfirming(false)} autoFocus>
                    Cancel
                  </button>
                </div>
              </div>
            </div>
          </div>,
          document.body,
        )}
    </div>
  )
}
