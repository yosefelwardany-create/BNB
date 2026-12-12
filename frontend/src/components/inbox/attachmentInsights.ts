import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/api/client'
import type { MessageAttachment } from '@/api/types'

/**
 * What the agent saw in a conversation's photos and files, and the tickets
 * raised from them: one request per open thread, whatever the number of
 * files, read from what was stored when each file was read in the
 * background. Opening a thread never asks a model anything.
 */

/** The triage a reading files a photo under. */
export type ReadingCategory = 'usage_question' | 'damage' | 'missing_item' | 'cleanliness' | 'document' | 'other'

/** A ticket the reading prepared for a person to create in one click. */
export interface TicketDraft {
  kind: 'maintenance' | 'cleaning'
  title: string
  description: string | null
  priority: 'low' | 'normal' | 'high' | 'urgent'
  property_id: string | null
  unit_id: string | null
  reservation_id: string | null
}

export interface AttachmentReadingView {
  id: string
  attachment_id: string
  message_id: string | null
  /** `pending` while it is being read; `not_read` when nothing could look. */
  status: 'pending' | 'read' | 'not_read' | 'failed'
  origin: 'guest' | 'staff'
  summary: string | null
  extracted_text: string | null
  category: ReadingCategory | null
  subject: string | null
  confidence: number | null
  /** Sure enough of the category to act on. */
  confident: boolean
  is_live: boolean
  provider: string | null
  /** Why it was not read, in a sentence for a person. */
  error: string | null
  knowledge: { id: string | null; topic: string } | null
  ticket_draft: TicketDraft | null
  read_at: string | null
  attempts: number
  can_read_again: boolean
}

export interface AttachmentTicketView {
  attachment_id: string
  task_id: string
  reference: string | null
  title: string | null
  status: string | null
  kind: string | null
}

export interface AttachmentInsights {
  readings: Record<string, AttachmentReadingView>
  tickets: Record<string, AttachmentTicketView>
}

/** The conversation a file belongs to, read from its own address. */
export function conversationOf(item: Pick<MessageAttachment, 'href'>): string | null {
  const match = /^conversations\/([^/?#]+)\/attachments\//.exec(item.href)

  return match?.[1] ?? null
}

export function insightsKey(conversationId: string | null) {
  return ['attachment-insights', conversationId] as const
}

/**
 * The thread's insights, shared by every file on it. Asked again every few
 * seconds only while a file is being read.
 */
export function useAttachmentInsights(conversationId: string | null) {
  return useQuery({
    queryKey: insightsKey(conversationId),
    queryFn: () => api.get<{ data: AttachmentInsights }>(`conversations/${conversationId}/attachment-insights`),
    select: (response) => response.data,
    enabled: conversationId !== null,
    staleTime: 30_000,
    retry: false,
    refetchInterval: (query) => {
      const readings = query.state.data?.data.readings ?? {}

      return Object.values(readings).some((reading) => reading.status === 'pending') ? 5_000 : false
    },
  })
}

/**
 * Put what a request returned into the thread's insights at once, under the
 * file's address in the thread and under the id the server answered with
 * (a link the channel gave becomes a file of its own once it is read).
 */
export function useRememberInsight(conversationId: string | null) {
  const client = useQueryClient()

  return {
    reading(itemId: string, reading: AttachmentReadingView) {
      client.setQueryData<{ data: AttachmentInsights }>(insightsKey(conversationId), (current) => {
        const base = current?.data ?? { readings: {}, tickets: {} }

        return {
          data: {
            ...base,
            readings: { ...base.readings, [itemId]: reading, [reading.attachment_id]: reading },
          },
        }
      })
    },
    ticket(itemId: string, ticket: AttachmentTicketView) {
      client.setQueryData<{ data: AttachmentInsights }>(insightsKey(conversationId), (current) => {
        const base = current?.data ?? { readings: {}, tickets: {} }

        return {
          data: {
            ...base,
            tickets: { ...base.tickets, [itemId]: ticket, [ticket.attachment_id]: ticket },
          },
        }
      })
    },
  }
}

/** "Damage", "A missing item": what a reading filed the photo under. */
export const CATEGORY_LABELS: Record<ReadingCategory, string> = {
  usage_question: 'How to use it',
  damage: 'Damage',
  missing_item: 'Something missing',
  cleanliness: 'Cleanliness',
  document: 'Document',
  other: 'Other',
}
