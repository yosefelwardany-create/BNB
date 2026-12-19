import { Link } from 'react-router-dom'
import { MessageCircle, Settings2 } from 'lucide-react'
import type { WhatsAppConnection } from '@/api/types'
import { Chip } from '@/components/Chip'

/**
 * The WhatsApp Inbox's connection in one line, above its conversations: the
 * number guests write to, the business name they see, whether it works, and
 * the way to the connection for whoever may change it.
 */
export function WhatsAppStatusStrip({ connection }: { connection: WhatsAppConnection }) {
  const healthy = connection.status === 'connected'

  return (
    <section className={healthy ? 'wa-strip' : 'wa-strip wa-strip--error'} aria-label="WhatsApp connection">
      <span className="wa-strip__icon" aria-hidden="true">
        <MessageCircle size={15} />
      </span>
      <span className="wa-strip__who">
        <span className="strong wa-strip__number">{connection.display_phone_number ?? 'WhatsApp number'}</span>
        {connection.verified_name !== null && connection.verified_name !== '' && (
          <span className="small muted truncate wa-strip__name">{connection.verified_name}</span>
        )}
      </span>
      <Chip label={healthy ? 'Connected' : 'Needs attention'} colour={healthy ? 'emerald' : 'rose'} />
      {!healthy && connection.last_error !== null && connection.last_error !== '' && (
        <span className="small wa-strip__error">{connection.last_error}</span>
      )}
      {connection.can_manage && (
        <Link to="/whatsapp/connection" className="btn btn--ghost btn--sm wa-strip__action">
          <Settings2 size={14} aria-hidden /> Connection
        </Link>
      )}
    </section>
  )
}
