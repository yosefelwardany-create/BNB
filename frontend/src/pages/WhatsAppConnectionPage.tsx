import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { ArrowLeft } from 'lucide-react'
import { whatsappConnectionQuery } from '@/api/whatsapp'
import { QueryState } from '@/components/QueryState'
import { WhatsAppConnectionPanel } from '@/components/whatsapp/WhatsAppConnectionPanel'

/**
 * Connecting the account's WhatsApp Business number (round 11): its status,
 * the callback URL for Meta, the credentials and the steps on Meta's side.
 * Anybody who reads the inbox can see whether it works; only whoever manages
 * channels can change it, which the server decides and says.
 */
export function WhatsAppConnectionPage() {
  const connection = useQuery(whatsappConnectionQuery())

  return (
    <div className="wa-connection">
      <div className="page-header">
        <div>
          <Link to="/whatsapp" className="small row">
            <ArrowLeft size={14} aria-hidden /> WhatsApp Inbox
          </Link>
          <h1>WhatsApp connection</h1>
          <div className="page-header__subtitle">
            One WhatsApp Business number for this account, through Meta&apos;s WhatsApp Business Platform.
          </div>
        </div>
      </div>

      <QueryState isLoading={connection.isLoading} error={connection.error}>
        {connection.data !== undefined && <WhatsAppConnectionPanel connection={connection.data.data} />}
      </QueryState>
    </div>
  )
}
