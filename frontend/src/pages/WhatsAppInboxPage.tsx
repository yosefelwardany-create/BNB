import { useQuery } from '@tanstack/react-query'
import { whatsappConnectionQuery } from '@/api/whatsapp'
import { QueryState } from '@/components/QueryState'
import { WhatsAppSetup } from '@/components/whatsapp/WhatsAppSetup'
import { WhatsAppStatusStrip } from '@/components/whatsapp/WhatsAppStatusStrip'
import { InboxPage } from '@/pages/InboxPage'

/**
 * The WhatsApp Inbox (round 11).
 *
 * WhatsApp conversations in the same chat as the Inbox, which leaves them
 * out: the Inbox page itself, asked for WhatsApp's threads alone, with the
 * connection in a line above them. Until a number is connected there is
 * nothing to list, so it explains what it is and how to connect one instead.
 *
 * An account whose last check failed still has its conversations, so they
 * stay readable, with the problem said in that line.
 */
export function WhatsAppInboxPage() {
  const connection = useQuery(whatsappConnectionQuery())
  const data = connection.data?.data

  if (data !== undefined && data.status !== 'not_connected') {
    return <InboxPage scope="whatsapp" strip={<WhatsAppStatusStrip connection={data} />} />
  }

  return (
    <>
      <div className="page-header">
        <div>
          <h1>WhatsApp Inbox</h1>
          <div className="page-header__subtitle">Your WhatsApp Business conversations, answered here.</div>
        </div>
      </div>

      <QueryState isLoading={connection.isLoading} error={connection.error}>
        {data !== undefined && <WhatsAppSetup canManage={data.can_manage} />}
      </QueryState>
    </>
  )
}
