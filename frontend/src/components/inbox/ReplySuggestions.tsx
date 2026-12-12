import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { CornerDownLeft, RefreshCw, Send, Sparkles, X } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { Message, ReplySuggestions as Suggestions } from '@/api/types'
import { toast } from '@/lib/toast'

/**
 * Three replies the agent prepared for a guest message it did not answer.
 *
 * Shown under the held notice, or under the hand-off banner, while they are
 * still worth reading: once somebody has replied to the guest they would only
 * offer to answer the same question twice, so they go.
 *
 * Each one is the agent's words until somebody clicks it, and then it is a
 * text box: whatever is in the box is what "Use" puts in the composer and
 * what "Send" sends. "Send" goes through the conversation's own send, with the
 * same checks as any reply, and carries which option it was so the agent can
 * learn from what a person actually chose. Nothing here sends anything by
 * itself.
 */
export function ReplySuggestions({
  conversationId,
  suggestions,
  agentName,
  placement,
  canSend,
  canSendDirect,
  onUse,
  onSent,
}: {
  conversationId: string
  suggestions: Suggestions
  agentName: string | null
  /** Hung off the held message, or lined up under the hand-off banner. */
  placement: 'message' | 'banner'
  /** May answer guests at all: `messages.send`. */
  canSend: boolean
  /**
   * May send from a card right now. Off while the composer is recording a
   * reply the person sends elsewhere, so a card cannot send what they meant
   * to carry by hand.
   */
  canSendDirect: boolean
  /** Put this text in the composer, as option `index`. */
  onUse: (index: number, text: string) => void
  /** Sent from a card: the reply it became. */
  onSent: (sent: Message | undefined) => void
}) {
  const queryClient = useQueryClient()
  const [texts, setTexts] = useState<string[]>(suggestions.options)
  const [editing, setEditing] = useState<number | null>(null)
  const [sendingIndex, setSendingIndex] = useState<number | null>(null)
  const who = agentName ?? 'The agent'
  const where = placement === 'message' ? 'suggestions--under-message' : 'suggestions--under-banner'

  function refresh() {
    void queryClient.invalidateQueries({ queryKey: ['reply-suggestions', conversationId] })
  }

  const send = useMutation({
    mutationFn: ({ index, body }: { index: number; body: string }) =>
      api.post<{ data: Message }>(`conversations/${conversationId}/messages`, {
        body,
        suggestion_id: suggestions.id,
        picked_index: index,
      }),
    onMutate: ({ index }) => setSendingIndex(index),
    // No "sent" toast: the reply appears in the thread with how it really
    // left, which on a local transport is not "sent to the guest".
    onSuccess: (result) => {
      refresh()
      onSent(result?.data)
    },
    onSettled: () => setSendingIndex(null),
  })

  const regenerate = useMutation({
    mutationFn: () => api.post(`conversations/${conversationId}/reply-suggestions/regenerate`),
    onSuccess: refresh,
    onError: (error) =>
      toast(error instanceof ApiError ? error.message : 'New suggestions could not be asked for.', { tone: 'error' }),
  })

  const dismiss = useMutation({
    mutationFn: () => api.post(`conversations/${conversationId}/reply-suggestions/${suggestions.id}/dismiss`),
    onSuccess: refresh,
  })

  if (suggestions.answered || suggestions.status === 'used' || suggestions.status === 'dismissed') {
    return null
  }

  const again = canSend && suggestions.can_regenerate && (
    <button
      type="button"
      className="btn btn--ghost btn--sm"
      onClick={() => regenerate.mutate()}
      disabled={regenerate.isPending}
    >
      <RefreshCw size={13} aria-hidden /> {suggestions.status === 'failed' ? 'Try again' : 'New suggestions'}
    </button>
  )

  if (suggestions.status === 'pending') {
    return (
      <section className={`suggestions suggestions--pending ${where}`} aria-label="Suggested replies" aria-busy="true">
        <div className="suggestions__header">
          <span className="suggestions__title">
            <Sparkles size={14} aria-hidden /> Suggested replies
          </span>
          <span className="small faint">{who} is preparing three replies for you…</span>
        </div>
        <div className="suggestions__list" aria-hidden>
          {[0, 1, 2].map((index) => (
            <div key={index} className="suggestion suggestion--placeholder" />
          ))}
        </div>
      </section>
    )
  }

  if (suggestions.status === 'failed') {
    return (
      <section className={`suggestions suggestions--failed ${where}`} aria-label="Suggested replies">
        <div className="suggestions__header">
          <span className="suggestions__title">
            <Sparkles size={14} aria-hidden /> Suggested replies
          </span>
          {again}
        </div>
        <p className="small" role="status">
          Suggestions could not be prepared: {suggestions.error ?? 'the agent gave no reason.'}
        </p>
      </section>
    )
  }

  return (
    <section className={`suggestions ${where}`} aria-label="Suggested replies">
      <div className="suggestions__header">
        <span className="suggestions__title">
          <Sparkles size={14} aria-hidden /> Suggested replies
        </span>
        <span className="small faint suggestions__hint">
          {who} prepared three. Click one to edit it; nothing is sent until you choose.
        </span>
        <span className="row">
          {again}
          {canSend && (
            <button
              type="button"
              className="btn btn--ghost btn--sm"
              aria-label="Dismiss the suggestions"
              title="Dismiss"
              onClick={() => dismiss.mutate()}
              disabled={dismiss.isPending}
            >
              <X size={13} aria-hidden />
            </button>
          )}
        </span>
      </div>

      <ol className="suggestions__list">
        {texts.map((text, index) => {
          const changed = text !== suggestions.options[index]
          const empty = text.trim() === ''

          return (
            <li key={index} className={editing === index ? 'suggestion suggestion--editing' : 'suggestion'}>
              <div className="suggestion__label small">
                <span>Option {index + 1}</span>
                {changed && <span className="suggestion__edited">edited</span>}
              </div>

              {editing === index && canSend ? (
                <textarea
                  className="suggestion__text"
                  aria-label={`Suggestion ${index + 1}`}
                  rows={Math.min(8, Math.max(3, Math.ceil(text.length / 60)))}
                  value={text}
                  autoFocus
                  onChange={(event) =>
                    setTexts((current) => current.map((value, at) => (at === index ? event.target.value : value)))
                  }
                />
              ) : canSend ? (
                <button
                  type="button"
                  className="suggestion__text suggestion__text--read"
                  title="Click to edit"
                  onClick={() => setEditing(index)}
                >
                  {text}
                </button>
              ) : (
                <p className="suggestion__text suggestion__text--read">{text}</p>
              )}

              {canSend && (
                <div className="suggestion__actions">
                  <button
                    type="button"
                    className="btn btn--sm"
                    disabled={empty}
                    aria-label={`Use suggestion ${index + 1}`}
                    onClick={() => onUse(index, text)}
                  >
                    <CornerDownLeft size={13} aria-hidden /> Use
                  </button>
                  {canSendDirect && (
                    <button
                      type="button"
                      className="btn btn--sm btn--primary"
                      disabled={empty || send.isPending}
                      aria-label={`Send suggestion ${index + 1}`}
                      onClick={() => send.mutate({ index, body: text })}
                    >
                      <Send size={13} aria-hidden /> {sendingIndex === index ? 'Sending…' : 'Send'}
                    </button>
                  )}
                </div>
              )}

              {send.error !== null && sendingIndex === null && send.variables?.index === index && (
                <div className="notice notice--error small mt-1" role="alert">
                  {send.error instanceof ApiError ? send.error.message : 'That reply could not be sent.'}
                </div>
              )}
            </li>
          )
        })}
      </ol>

      {suggestions.basis != null && <p className="small faint">{suggestions.basis}</p>}

      {suggestions.is_simulated && (
        <p className="small faint">Composed locally, not by a model: no language model is configured.</p>
      )}
    </section>
  )
}
