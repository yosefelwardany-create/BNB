import { Link } from 'react-router-dom'
import { MessageCircle, Plug } from 'lucide-react'

/**
 * The WhatsApp Inbox before a number is connected: what it is, what it takes,
 * and who can do it. No empty inbox behind it: there is nothing to list yet.
 */
export function WhatsAppSetup({ canManage }: { canManage: boolean }) {
  return (
    <section className="card wa-setup" aria-labelledby="wa-setup-title">
      <span className="wa-setup__icon" aria-hidden="true">
        <MessageCircle size={26} />
      </span>
      <h2 id="wa-setup-title">Connect WhatsApp to answer guests here</h2>
      <p className="muted">
        Guests who message your WhatsApp Business number show up in this inbox. Your team and your agents answer them
        here, with the same notes, held drafts and approvals as the Inbox.
      </p>

      <div className="wa-setup__needs">
        <h3>What you need</h3>
        <ul>
          <li>A Meta app with the WhatsApp product, on your business account</li>
          <li>Your business phone number, added and verified in Meta</li>
          <li>A permanent access token and the app secret from that app</li>
        </ul>
      </div>

      {canManage ? (
        <Link to="/whatsapp/connection" className="btn btn--primary">
          <Plug size={16} aria-hidden /> Connect WhatsApp
        </Link>
      ) : (
        <p className="notice notice--info wa-setup__ask">Ask an admin to connect WhatsApp.</p>
      )}
    </section>
  )
}
