import type { MessageAttachment } from '@/api/types'
import { AttachmentReading } from '@/components/inbox/AttachmentReading'
import { AttachmentTicket } from '@/components/inbox/AttachmentTicket'
import { conversationOf, useAttachmentInsights } from '@/components/inbox/attachmentInsights'

/**
 * The line under a photo or file in a thread: what the agent saw in it, and
 * the ticket raised from it or the button that raises one.
 *
 * Nothing at all until the thread's insights have loaded, and nothing if
 * they cannot be: the file itself never waits on them.
 */
export function AttachmentInsight({ item }: { item: MessageAttachment }) {
  const conversationId = conversationOf(item)
  const insights = useAttachmentInsights(conversationId)

  if (conversationId === null || insights.data === undefined) return null

  const reading = insights.data.readings[item.id]
  const ticket = insights.data.tickets[item.id]

  return (
    <div className="attachment-insight">
      <AttachmentReading item={item} conversationId={conversationId} reading={reading} />
      <AttachmentTicket item={item} conversationId={conversationId} reading={reading} ticket={ticket} />
    </div>
  )
}
