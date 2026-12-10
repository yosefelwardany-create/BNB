import type { AgentHubEntry, Guest } from '@/api/types'
import { AgentChat } from '@/components/AgentChat'

/**
 * A private chat with a property's agent about one guest, from the Guests
 * list.
 *
 * The agent answers from what the server gathers for a manager's question
 * that names a guest: who they are, their stays, their recent messages across
 * every thread, and the team's notes and tags, each as far as the person
 * asking may see it. Never their phone or email, and nothing is sent to the
 * guest: not an answer, not a reply waiting for approval.
 */
export function GuestAgentChat({
  guest,
  agent,
  onClose,
}: {
  guest: Guest
  agent: AgentHubEntry
  onClose: () => void
}) {
  const named = agent.name ?? 'The agent'
  const stays = guest.stats.reservations

  return (
    <AgentChat
      agent={agent}
      propertyId={agent.property_id}
      subject={{ guest_id: guest.id }}
      title={`Ask ${agent.name ?? 'the agent'} about ${guest.display_name}`}
      subtitle={`${agent.property.name} · ${stays === 1 ? '1 stay' : `${stays} stays`} on record`}
      intro={`${named} reads ${guest.display_name}’s stays, their recent messages and the team’s notes, and answers you here.`}
      waiting={`${named} is reading about ${guest.display_name}…`}
      placeholder="Has this guest stayed with us before?"
      suggestions={SUGGESTIONS}
      onClose={onClose}
    />
  )
}

const SUGGESTIONS = ['What has this guest asked for before?', 'Anything to know before their next stay?']
