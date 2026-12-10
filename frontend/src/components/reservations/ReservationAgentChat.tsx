import type { AgentHubEntry, Reservation } from '@/api/types'
import { AgentChat } from '@/components/AgentChat'
import { formatDateRange } from '@/lib/format'

/**
 * A small, private chat with a property's agent about one booking.
 *
 * The owner asks; the agent answers from the booking (dates, guests, status,
 * money), the guest's recent messages about it and what it knows about the
 * property. The server puts all of that together for a manager's question
 * that names a booking, so this only has to name the booking. The chat itself
 * is {@link AgentChat}, shared with the Guests list.
 */
export function ReservationAgentChat({
  reservation,
  agent,
  onClose,
}: {
  reservation: Reservation
  agent: AgentHubEntry
  onClose: () => void
}) {
  const named = agent.name ?? 'The agent'
  const guest = reservation.guest?.display_name ?? 'this guest'
  const place = reservation.property?.display_name ?? reservation.property?.name ?? agent.property.name

  return (
    <AgentChat
      agent={agent}
      propertyId={reservation.property_id}
      subject={{ reservation_id: reservation.id }}
      title={`Ask ${agent.name ?? 'the agent'} about ${guest}’s booking`}
      subtitle={`${formatDateRange(reservation.stay.check_in_date, reservation.stay.check_out_date)} · ${place}`}
      intro={`${named} reads this booking, the guest’s recent messages and what it knows about ${place}, and answers you here.`}
      waiting={`${named} is reading the booking…`}
      placeholder="Has the guest said when they arrive?"
      suggestions={SUGGESTIONS}
      simulated={reservation.property?.agent}
      onClose={onClose}
    />
  )
}

const SUGGESTIONS = ['What has the guest asked for so far?', 'Is anything still owed on this booking?']
