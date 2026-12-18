import { useEffect } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useNavigate } from 'react-router-dom'
import type { Conversation } from '@/api/types'
import { whatsappConnectionQuery } from '@/api/whatsapp'

/**
 * A WhatsApp thread opened from a link to the Inbox (a notification, the
 * attention card, an agent's examples) moves to the WhatsApp Inbox, where its
 * 24-hour window and templates are; the Inbox lists none of them. While no
 * number is connected the WhatsApp Inbox has no conversations to show, so the
 * thread stays where it was opened.
 */
export function useOpenInWhatsAppInbox(conversation: Conversation | undefined): void {
  const navigate = useNavigate()
  const id = conversation?.channel === 'whatsapp' ? conversation.id : null
  const connection = useQuery({ ...whatsappConnectionQuery(), enabled: id !== null })
  const status = connection.data?.data.status

  useEffect(() => {
    if (id !== null && status !== undefined && status !== 'not_connected') {
      void navigate(`/whatsapp?conversation=${encodeURIComponent(id)}`, { replace: true })
    }
  }, [id, status, navigate])
}
