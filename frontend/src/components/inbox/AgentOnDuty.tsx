import { AgentAvatar } from '@/components/AgentAvatar'

/** What the glow says, to a pointer and to a screen reader alike. */
export const ANSWERING = 'Agent is answering this guest'

interface Face {
  name: string | null
  initial: string | null
  avatar?: string | null
  avatar_url: string | null
}

/**
 * The agent's face, glowing softly while it is answering this guest on its
 * own: switched on, not paused, nothing in its way. The server works that
 * out (`agent_active`, with `agent_state_reason` for why not), from the same
 * gates the automatic reply goes through, so the glow is never a guess.
 *
 * The glow is a ring on a pseudo-element that breathes in opacity and scale
 * only, so it costs the page nothing; for someone who asked for less motion
 * it is a still ring. Without an active agent there is no ring at all.
 */
export function AgentFace({
  agent,
  active,
  size = 16,
}: {
  agent: Face
  active: boolean
  size?: number
}) {
  return (
    <span className={active ? 'agent-glow agent-glow--on' : 'agent-glow'} data-testid="agent-face">
      <AgentAvatar avatar={agent.avatar} url={agent.avatar_url} initial={agent.initial} size={size} />
    </span>
  )
}

/**
 * The thread header's agent: its face and name, glowing while it answers
 * this guest, with why not on hover when it does not.
 */
export function ThreadAgentChip({
  agent,
  active,
  reason,
}: {
  agent: Face | null | undefined
  active: boolean | undefined
  reason: string | null | undefined
}) {
  if (agent == null || (agent.name == null && agent.initial == null)) return null

  const on = active === true
  const name = agent.name ?? 'Agent'
  const title = on ? ANSWERING : reason != null && reason !== '' ? `${name}: ${reason}` : name

  return (
    <span className={on ? 'thread-agent thread-agent--on' : 'thread-agent'} title={title}>
      <AgentFace agent={agent} active={on} size={20} />
      <span className="thread-agent__name truncate">{name}</span>
      <span className="sr-only">{on ? ` · ${ANSWERING}` : reason != null && reason !== '' ? ` · ${reason}` : ''}</span>
    </span>
  )
}
