import type { QueryClient } from '@tanstack/react-query'
import type { Conversation, HeldDraft, Message, ReplySuggestions } from '@/api/types'
import { HUB_QUERY_KEY } from '@/lib/agentHub'

/** What a message's status says once it has gone to the guest, or is on its way. */
const WENT = ['queued', 'sending', 'sent', 'delivered', 'read']

/**
 * A reply went to the guest: the drafts written before it go too.
 *
 * The server puts them away itself whichever way a reply was sent: the
 * replies the agent held and the ones it suggested, from before the reply, and
 * a message it was asked to send that still waits for approval. So a reload
 * or another device shows them gone. This takes them off this screen at once,
 * without waiting for the thread to be read again, then reads again what
 * shows or counts waiting drafts. A note, or a reply the channel refused,
 * changes nothing: the guest is still waiting, and so are the drafts.
 *
 * `sendingNoteId` is the held draft the reply was sent from. Its own send
 * marks it as sent, so it is left to that.
 */
export function clearDraftsAfterSend(
  queryClient: QueryClient,
  conversationId: string | null,
  sent: Message | undefined,
  sendingNoteId?: string,
): void {
  if (conversationId === null) return

  if (sent !== undefined && wentToGuest(sent)) {
    const at = position(sent)

    queryClient.setQueryData<{ data: Conversation }>(['conversation', conversationId], (current) => {
      const messages = current?.data.messages
      if (current === undefined || messages === undefined) return current

      const byId = new Map(messages.map((message) => [message.id, message]))
      let changed = false
      const next = messages.map((message) => {
        const draft = message.held_draft
        if (draft === undefined || draft.state !== 'pending' || draft.dismissed === true || message.id === sendingNoteId) {
          return message
        }

        // Written at or before the reply, or answering a guest message that
        // was: a draft for a newer question stays.
        const asked = draft.for_message_id === null ? undefined : byId.get(draft.for_message_id)
        if (position(message) > at && (asked === undefined || position(asked) > at)) return message

        changed = true
        const putAway: HeldDraft = { ...draft, state: 'superseded', dismissed: true }

        return { ...message, held_draft: putAway }
      })

      return changed ? { ...current, data: { ...current.data, messages: next } } : current
    })

    queryClient.setQueryData<{ data: ReplySuggestions | null }>(['reply-suggestions', conversationId], (current) => {
      const offered = current?.data
      if (current === undefined || offered == null || !['pending', 'ready'].includes(offered.status)) return current

      const thread = queryClient.getQueryData<{ data: Conversation }>(['conversation', conversationId])
      const asked = thread?.data.messages?.find((message) => message.id === offered.guest_message_id)
      if (asked === undefined || position(asked) > at) return current

      return { ...current, data: { ...offered, status: 'dismissed', answered: true } }
    })
  }

  // Read again: the suggestions, and every count of drafts waiting for a
  // person (the dashboard, the agents' cards, proposals, the bell). The
  // thread and the inbox list are read again by whoever sent.
  void queryClient.invalidateQueries({ queryKey: ['reply-suggestions', conversationId] })
  void queryClient.invalidateQueries({ queryKey: ['dashboard', 'summary'] })
  void queryClient.invalidateQueries({ queryKey: HUB_QUERY_KEY })
  void queryClient.invalidateQueries({ queryKey: ['agent-actions'] })
  void queryClient.invalidateQueries({ queryKey: ['notifications', 'action'] })
}

/** A reply that reached the guest or is on its way: not a note, and not refused. */
function wentToGuest(message: Message): boolean {
  return (
    message.direction === 'outbound' &&
    !message.is_internal_note &&
    WENT.includes(message.status) &&
    message.sent_at !== null
  )
}

/** Where a message sits in the thread: when it went, else when it was written. */
function position(message: Message): number {
  return Date.parse(message.sent_at ?? message.created_at)
}
