import type { InfiniteData, Query, QueryClient, QueryKey } from '@tanstack/react-query'
import type { AttentionItem, Conversation, InboxSummary, Paginated, WhatsAppConnection } from '@/api/types'

/**
 * Changing what the inbox shows before the server has answered.
 *
 * Every request takes a second or more, and somebody clearing a hand-over or
 * opening an unread thread should see it take effect when they click, not
 * when the server gets round to it. So the change is made to the cached lists,
 * the thread and the counts at once, and put back exactly as it was if the
 * server refuses. The server's answer still wins: whoever made the change
 * refetches afterwards.
 */

type Snapshot = [QueryKey, unknown][]

type ConversationPages = InfiniteData<Paginated<Conversation>, unknown>

/** A cached page of the conversation list, under any filter or search. */
function isList(query: Query): boolean {
  const [root, view] = query.queryKey

  return root === 'conversations' && typeof view === 'object' && view !== null
}

function hasData(query: Query): boolean {
  return query.state.data !== undefined
}

/**
 * Stop refetches already on their way, so an answer that left the server
 * before this change cannot paint over it. Only for entries already holding
 * data: cancelling a first load would leave it with nothing to show.
 */
async function settle(client: QueryClient, conversationId: string): Promise<void> {
  await Promise.all([
    client.cancelQueries({ predicate: (query) => hasData(query) && isList(query) }),
    client.cancelQueries({ queryKey: ['conversation', conversationId], predicate: hasData }),
    client.cancelQueries({ queryKey: ['conversations', 'summary'], predicate: hasData }),
    client.cancelQueries({ queryKey: ['conversations', 'attention'], predicate: hasData }),
  ])
}

/** Change one conversation wherever it is cached: every list, and its own entry. */
export function patchConversation(
  client: QueryClient,
  id: string,
  change: (conversation: Conversation) => Conversation,
): Snapshot {
  const snapshot: Snapshot = []

  for (const query of client.getQueryCache().findAll({ predicate: isList })) {
    const data = query.state.data as ConversationPages | undefined
    if (data === undefined || !data.pages.some((page) => page.data.some((item) => item.id === id))) continue

    snapshot.push([query.queryKey, data])
    client.setQueryData<ConversationPages>(query.queryKey, {
      ...data,
      // Untouched rows keep their identity, so only the changed row redraws.
      pages: data.pages.map((page) => ({
        ...page,
        data: page.data.map((item) => (item.id === id ? change(item) : item)),
      })),
    })
  }

  const detailKey = ['conversation', id]
  const detail = client.getQueryData<{ data: Conversation }>(detailKey)

  if (detail !== undefined) {
    snapshot.push([detailKey, detail])
    client.setQueryData(detailKey, { ...detail, data: change(detail.data) })
  }

  return snapshot
}

/**
 * Round 11: WhatsApp's threads are counted apart, in the WhatsApp Inbox's own
 * counts, and the Inbox's counts leave them out.
 */
function summaryKeyFor(conversation: Conversation | undefined): QueryKey {
  return conversation?.channel === 'whatsapp' ? ['conversations', 'summary', 'whatsapp'] : ['conversations', 'summary']
}

/** Round 11: the WhatsApp Inbox's badge, one unread conversation fewer. */
function patchWhatsAppUnread(client: QueryClient): Snapshot {
  const key = ['whatsapp', 'connection']
  const connection = client.getQueryData<{ data: WhatsAppConnection }>(key)
  if (connection === undefined) return []

  client.setQueryData(key, { ...connection, data: { ...connection.data, unread: Math.max(0, connection.data.unread - 1) } })

  return [[key, connection]]
}

/** Adjust the inbox counts, never below zero. */
export function patchSummary(
  client: QueryClient,
  change: Partial<Record<keyof InboxSummary, number>>,
  key: QueryKey = ['conversations', 'summary'],
): Snapshot {
  const summary = client.getQueryData<{ data: InboxSummary }>(key)
  if (summary === undefined) return []

  const next = { ...summary.data }

  for (const [field, delta] of Object.entries(change) as [keyof InboxSummary, number][]) {
    const current = next[field]
    if (typeof current === 'number') (next as Record<string, number | null | undefined>)[field] = Math.max(0, current + delta)
  }

  client.setQueryData(key, { ...summary, data: next })

  return [[key, summary]]
}

/** Put back what a snapshot recorded. */
export function restore(client: QueryClient, snapshot: Snapshot): void {
  for (const [key, data] of snapshot) client.setQueryData(key, data)
}

/** Find a conversation in whatever is cached. */
function cachedConversation(client: QueryClient, id: string): Conversation | undefined {
  const detail = client.getQueryData<{ data: Conversation }>(['conversation', id])
  if (detail !== undefined) return detail.data

  for (const query of client.getQueryCache().findAll({ predicate: isList })) {
    const data = query.state.data as ConversationPages | undefined
    const found = data?.pages.flatMap((page) => page.data).find((item) => item.id === id)
    if (found !== undefined) return found
  }

  return undefined
}

/**
 * Opening a thread marks it read on the server. Show it read straight away:
 * the unread chip on its row and the Unread count. Returns what to put back if
 * the thread then fails to load (and so was not marked).
 */
export function markReadLocally(client: QueryClient, id: string): Snapshot {
  const conversation = cachedConversation(client, id)
  if (conversation === undefined || conversation.unread_count === 0) return []

  return [
    ...patchConversation(client, id, (item) => ({ ...item, unread_count: 0 })),
    ...patchSummary(client, { unread: -1 }, summaryKeyFor(conversation)),
    ...(conversation.channel === 'whatsapp' ? patchWhatsAppUnread(client) : []),
  ]
}

/** The hand-over kinds that "Mark handled" clears from the attention card. */
const HANDED_OVER: AttentionItem['kind'][] = ['held', 'failed', 'handed_over']

/**
 * Optimistic "Mark handled": the conversation stops asking for help in the
 * list, the thread and the counts, and leaves the dashboard's attention card,
 * the moment it is clicked. Spread into the mutation's options.
 */
export function optimisticHandled(client: QueryClient, conversationId: string | null) {
  return {
    onMutate: async (): Promise<{ snapshot: Snapshot }> => {
      if (conversationId === null) return { snapshot: [] }

      await settle(client, conversationId)

      const handled = cachedConversation(client, conversationId)
      const wasWaiting = handled?.needs_human != null
      const snapshot = patchConversation(client, conversationId, (item) => ({ ...item, needs_human: null }))

      const attentionKey = ['conversations', 'attention']
      const attention = client.getQueryData<{ data: AttentionItem[] }>(attentionKey)
      let leftCard = false

      if (attention !== undefined) {
        const remaining = attention.data.filter(
          (item) => !(item.id === conversationId && HANDED_OVER.includes(item.kind)),
        )
        leftCard = remaining.length !== attention.data.length

        if (leftCard) {
          snapshot.push([attentionKey, attention])
          client.setQueryData(attentionKey, { ...attention, data: remaining })
        }
      }

      snapshot.push(
        ...patchSummary(
          client,
          {
            ...(wasWaiting ? { needs_help: -1 } : {}),
            ...(leftCard ? { attention: -1 } : {}),
          },
          summaryKeyFor(handled),
        ),
      )

      return { snapshot }
    },
    onError: (_error: unknown, _variables: unknown, context: { snapshot: Snapshot } | undefined) => {
      if (context !== undefined) restore(client, context.snapshot)
    },
  }
}
