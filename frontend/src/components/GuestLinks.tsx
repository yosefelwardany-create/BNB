import { useMutation } from '@tanstack/react-query'
import { Link, useNavigate } from 'react-router-dom'
import { ExternalLink, MessageSquare } from 'lucide-react'
import { api } from '@/api/client'
import type { AirbnbLink, Guest } from '@/api/types'
import { toast } from '@/lib/toast'

/**
 * "Open on Airbnb", saying which page it opens: the conversation itself, the
 * reservation (Airbnb's thread id is not known), or the host's inbox (an
 * inquiry with no booking yet). `short` shows only which page, for a header
 * with little room; the accessible name says the rest.
 */
export function OpenOnAirbnb({
  link,
  compact = false,
  short = false,
}: {
  link: AirbnbLink
  compact?: boolean
  short?: boolean
}) {
  return (
    <a
      className="btn btn--sm btn--ghost"
      href={link.url}
      target="_blank"
      rel="noopener noreferrer"
      title={`Opens the ${link.label} in a new tab`}
      aria-label={`Open on Airbnb: ${link.label}`}
    >
      <ExternalLink size={14} aria-hidden /> {short ? link.label : 'Open on Airbnb'}
      {!compact && !short && <span className="faint small"> · {link.label}</span>}
    </a>
  )
}

/**
 * "Message guest": the guest's thread in Habitat's inbox. A guest with no
 * thread yet gets one opened, then shown.
 */
export function MessageGuest({ guest, canStart }: { guest: Guest; canStart: boolean }) {
  const navigate = useNavigate()
  const start = useMutation({
    mutationFn: () =>
      api.post<{ data: { id: string } }>('conversations', {
        guest_id: guest.id,
        participant_type: 'guest',
        subject: guest.display_name,
      }),
    onSuccess: (response) => navigate(`/inbox?conversation=${response.data.id}`),
    onError: () => toast('Could not open a conversation with this guest', { tone: 'error' }),
  })

  if (guest.conversation === undefined) return null

  if (guest.conversation !== null) {
    return (
      <Link className="btn btn--sm" to={`/inbox?conversation=${guest.conversation.id}`}>
        <MessageSquare size={14} aria-hidden /> Message guest
      </Link>
    )
  }

  if (!canStart) return null

  return (
    <button type="button" className="btn btn--sm" disabled={start.isPending} onClick={() => start.mutate()}>
      <MessageSquare size={14} aria-hidden /> Message guest
    </button>
  )
}
