import type { HomeAgent, HomeAgentState, HomeEntry, HomeFocus } from '@/api/home'
import { botFace } from '@/lib/botAvatars'

/**
 * Who is in the room, and who is being spoken to.
 */

export const HABITAT: HomeFocus = { mode: 'habitat', property_ids: [], record: null }

/** For an agent nobody gave a face and a property nobody gave a colour. */
const ACCENTS = ['#d9a441', '#4fa3a5', '#d2735c', '#7a8fd6', '#8fb04a', '#b07cc0', '#c98a5b', '#5aa97a', '#cf6f93', '#5c9bd1']

/**
 * The colour an agent keeps everywhere on Home: its face's, else the
 * property's own, else one that always comes out the same for that property.
 */
export function accentOf(agent: Pick<HomeAgent, 'avatar' | 'color' | 'property_id'> | null | undefined): string {
  const face = botFace(agent?.avatar)?.bg
  if (face !== undefined) return face
  if (agent?.color?.startsWith('#') === true) return agent.color

  return agent == null ? '#b8cc4a' : ACCENTS[numberOf(agent.property_id) % ACCENTS.length]
}

export type Outline = 'antenna' | 'headphones' | 'cap' | 'bun' | 'beret' | 'ears'

const OUTLINES: Outline[] = ['antenna', 'headphones', 'cap', 'bun', 'beret', 'ears']

/** The shape an agent is known by across the room, before its colour or name. */
export function outlineOf(agent: Pick<HomeAgent, 'property_id'>): Outline {
  // Counted apart from the colour, so two agents who share one differ in the other.
  return OUTLINES[Math.floor(numberOf(agent.property_id) / ACCENTS.length) % OUTLINES.length]
}

/** The same number for the same id, on every screen and every visit. */
function numberOf(id: string): number {
  let sum = 7
  for (const letter of id) sum = (sum * 31 + letter.charCodeAt(0)) % 1_000_003

  return sum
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

const URGENCY: Record<HomeAgentState, number> = {
  needs_you: 0,
  working: 1,
  disconnected: 2,
  unknown: 3,
  drafting_only: 4,
  on: 5,
  paused: 6,
}

/**
 * The few agents worth a desk in view, in the order the room lists them.
 *
 * Chosen by what matters now (who is being spoken to, who needs a person, who
 * is at work), then put back in the room's own order, so a desk does not jump
 * across the screen because a state changed.
 */
export function desksFor(agents: HomeAgent[], limit: number, kept: string[] = []): HomeAgent[] {
  if (agents.length <= limit) return agents

  const chosen = new Set(
    agents
      .map((agent, index) => ({ agent, index, rank: kept.includes(agent.property_id) ? -1 : URGENCY[agent.state] }))
      .sort((a, b) => a.rank - b.rank || a.index - b.index)
      .slice(0, limit)
      .map(({ agent }) => agent.property_id),
  )

  return agents.filter((agent) => chosen.has(agent.property_id))
}

export function sameFocus(a: HomeFocus, b: HomeFocus): boolean {
  return (
    a.mode === b.mode &&
    a.property_ids.length === b.property_ids.length &&
    a.property_ids.every((id) => b.property_ids.includes(id)) &&
    (a.record?.id ?? null) === (b.record?.id ?? null)
  )
}
