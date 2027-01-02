import type { HomeAgent, HomeBrief, HomeChange, HomeEntry, HomeFocus, HomeLevel } from '@/api/home'

/**
 * Who is on Home, and who is being spoken to.
 */

export const HABITAT: HomeFocus = { mode: 'habitat', property_ids: [], record: null }

/** An agent's own colour, or a grey for one that is no longer in the room. */
export function accentOf(agent: Pick<HomeAgent, 'color'> | null | undefined): string {
  return agent?.color ?? '#8b8f9a'
}

/** The light an agent glows in, which says how it is from across the room. */
export type Light = 'good' | 'urgent' | 'note' | 'off' | 'unknown'

export function lightOf(agent: Pick<HomeAgent, 'state' | 'says'>): Light {
  if (agent.says.level === 'urgent') return 'urgent'
  if (agent.says.level === 'note' || agent.state === 'disconnected') return 'note'
  if (agent.state === 'unknown') return 'unknown'

  return agent.state === 'paused' ? 'off' : 'good'
}

/** "Alex, Alfama Terrace": an agent is never named without its property. */
export function fullNameOf(agent: { agent_name: string | null; property_name: string }): string {
  return agent.agent_name === null ? agent.property_name : `${agent.agent_name}, ${agent.property_name}`
}

/** Who said something: "Alex at Alfama Terrace", "Habitat". */
export function speaker(entry: HomeEntry): string {
  return entry.author.property_name === null || entry.author.property_name === entry.author.name
    ? entry.author.name
    : `${entry.author.name} at ${entry.author.property_name}`
}

/** "Alex", "Alex and Bea", "Alex, Bea and Cy". */
export function listed(names: string[]): string {
  if (names.length < 2) return names[0] ?? ''

  return `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`
}

export function agentsCount(count: number): string {
  return `${count} ${count === 1 ? 'agent' : 'agents'}`
}

const RANK: Record<HomeLevel, number> = { urgent: 0, note: 1, working: 2, good: 3, info: 4, calm: 5 }

/** Who has the most to say first, and otherwise in the order the room lists them. */
export function byWeight(agents: HomeAgent[]): HomeAgent[] {
  return agents
    .map((agent, index) => ({ agent, index }))
    .sort((a, b) => RANK[a.agent.says.level] - RANK[b.agent.says.level] || a.index - b.index)
    .map(({ agent }) => agent)
}

/**
 * The few agents there is room to draw, in the order the room lists them.
 *
 * Chosen by what matters now (who is being spoken to, who needs a person, who
 * is at work), then put back in the room's own order, so a bot does not jump
 * across the screen because a state changed.
 */
export function inView(agents: HomeAgent[], limit: number, kept: string[] = []): HomeAgent[] {
  if (agents.length <= limit) return agents

  const isKept = (agent: HomeAgent) => kept.includes(agent.property_id)
  const ranked = byWeight(agents)
  const chosen = new Set(
    [...ranked.filter(isKept), ...ranked.filter((agent) => !isKept(agent))].slice(0, limit).map((agent) => agent.property_id),
  )

  return agents.filter((agent) => chosen.has(agent.property_id))
}

/** How the day stands, in one short line: the first thing read on Home. */
export function headlineFor(brief: HomeBrief, agents: HomeAgent[], focus: HomeFocus): string {
  const spoken = agents.filter((agent) => focus.property_ids.includes(agent.property_id))
  if (focus.mode === 'group') return spoken.length === 0 ? 'Who do you want to talk to?' : `Talking to ${agentsCount(spoken.length)}`
  const [one] = spoken
  if (one !== undefined) return one.agent_name ?? one.property_name

  // Nothing to count, or not all of it could be read: the server's own words say why.
  if (agents.length === 0 || agents.some((agent) => agent.state === 'unknown')) return brief.sentence

  const urgent = agents.filter((agent) => lightOf(agent) === 'urgent').length
  const notes = agents.filter((agent) => lightOf(agent) === 'note').length
  if (urgent > 0) return `${agentsCount(urgent)} ${urgent === 1 ? 'needs' : 'need'} you now`

  return notes > 0 ? `Nothing urgent. ${notes} to look at` : 'All good today'
}

export interface SinceLastVisit {
  at: string
  changes: HomeChange[]
}

export function sameFocus(a: HomeFocus, b: HomeFocus): boolean {
  return (
    a.mode === b.mode &&
    a.property_ids.length === b.property_ids.length &&
    a.property_ids.every((id) => b.property_ids.includes(id)) &&
    (a.record?.id ?? null) === (b.record?.id ?? null)
  )
}
