import { queryOptions, type QueryClient } from '@tanstack/react-query'
import { api } from '@/api/client'
import type {
  AgentHubEntry,
  AgentHubResponse,
  AgentHubStatus,
  AgentSwitchKey,
  AgentSwitchResponse,
  ReviewReplyMode,
} from '@/api/types'

/**
 * The words and links the Agents hub uses, kept in one place so a card, the
 * stage and the switch dialog describe an agent the same way.
 */

export const HUB_QUERY_KEY = ['agent-hub'] as const

/**
 * Every agent this person may see, one per property: the same request and the
 * same cache entry as the Agents page, so a screen that only needs to put a
 * face to a property costs nothing once either has asked.
 */
export const agentHubQuery = () =>
  queryOptions({
    queryKey: HUB_QUERY_KEY,
    queryFn: () => api.get<AgentHubResponse>('agents'),
  })

/**
 * The property's agent, where it has one worth showing: named, or switched
 * on. An unnamed agent nobody has turned on is not one yet, and a face over
 * it would say otherwise (the property card draws the same line).
 */
export function agentsByProperty(agents: AgentHubEntry[] | undefined): Map<string, AgentHubEntry> {
  const found = new Map<string, AgentHubEntry>()

  for (const agent of agents ?? []) {
    if (agent.name !== null || agent.enabled) found.set(agent.property_id, agent)
  }

  return found
}

// Coloured by class (`agent-pill--<status>`), so the stage can draw the same
// four on its own dark background.
export const STATUS: Record<AgentHubStatus, { label: string }> = {
  needs_attention: { label: 'Needs attention' },
  on: { label: 'On' },
  drafting_only: { label: 'Drafting only' },
  off: { label: 'Off' },
}

/** What to call an agent nobody has named yet. */
export function agentName(agent: Pick<AgentHubEntry, 'name'>): string {
  return agent.name ?? 'Unnamed agent'
}

/** The threads waiting on a person: held, failed and handed over. */
export function waitingCount(agent: AgentHubEntry): number {
  const { held, errors, handoffs } = agent.notable

  return held.count + errors.count + handoffs.count
}

/** The inbox, narrowed to this property's threads that need a person. */
export function needsHelpLink(propertyId: string): string {
  return `/inbox?filter=needs_help&property=${encodeURIComponent(propertyId)}`
}

export function threadLink(conversationId: string): string {
  return `/inbox?conversation=${encodeURIComponent(conversationId)}`
}

/** A section of an agent's settings, by name, so a link can land on it. */
export function sectionLink(propertyId: string, section: AgentSection): string {
  return `/agent?property=${encodeURIComponent(propertyId)}&section=${encodeURIComponent(section)}`
}

function plural(count: number, one: string, many = `${one}s`): string {
  return `${count} ${count === 1 ? one : many}`
}

/**
 * One sentence about what the agent is doing, for the stage.
 *
 * Leads with what needs a person, because that is the one thing the reader
 * should act on; then what the agent does on its own; then, if automatic
 * replies are switched on but cannot run, why not.
 */
export function summarise(agent: AgentHubEntry): string {
  const parts: string[] = []
  const waiting = waitingCount(agent)

  if (waiting > 0) {
    parts.push(`${plural(waiting, 'conversation')} waiting on a person.`)
  }

  if (!agent.enabled) {
    parts.push('Switched off: it still drafts replies for a person to read.')
  } else if (agent.replies_on_its_own) {
    parts.push(
      `Replies on its own about ${plural(agent.auto_send.length, 'subject')} through ${agent.provider.name}, and drafts the rest.`,
    )
  } else {
    parts.push(`Drafts every reply through ${agent.provider.name} for a person to send.`)
  }

  if (agent.auto_reply_blocker !== null) {
    parts.push(agent.auto_reply_blocker)
  }

  return parts.join(' ')
}

/** Flip one common switch on one or more agents, through the hub's checks. */
export function switchAgents(propertyIds: string[], setting: AgentSwitchKey, value: boolean) {
  return api.post<AgentSwitchResponse>('agents/bulk', { property_ids: propertyIds, setting, value })
}

/**
 * Choose how several agents answer reviews. "Automatic" posts in public, so
 * the server takes it only with the person's explicit second confirmation.
 */
export function setReviewReplies(propertyIds: string[], mode: ReviewReplyMode, confirmAutomatic = false) {
  return api.post<AgentSwitchResponse>('agents/bulk', {
    property_ids: propertyIds,
    setting: 'review_replies',
    mode,
    ...(mode === 'automatic' ? { confirm_automatic: confirmAutomatic } : {}),
  })
}

/** Everything that shows a switched agent, so every screen reads the new state. */
export function invalidateAgents(queryClient: QueryClient, propertyIds: string[]): void {
  void queryClient.invalidateQueries({ queryKey: HUB_QUERY_KEY })
  void queryClient.invalidateQueries({ queryKey: ['properties'] })

  for (const id of propertyIds) {
    void queryClient.invalidateQueries({ queryKey: ['agent', id] })
    void queryClient.invalidateQueries({ queryKey: ['property', id] })
  }
}

/**
 * The parts of an agent's settings, in the order the page shows them.
 *
 * Named by what a person is deciding in each, so a link from elsewhere ("look
 * at the approvals") can land on the right one.
 */
export const SECTIONS = [
  { key: 'replies', label: 'Replies' },
  { key: 'identity', label: 'Who it is' },
  { key: 'answers', label: 'Who answers' },
  { key: 'abilities', label: 'What it may do' },
  { key: 'handovers', label: 'Hand-overs' },
  { key: 'knowledge', label: 'Knowledge' },
  { key: 'approvals', label: 'Approvals' },
  { key: 'bench', label: 'Test bench' },
  { key: 'activity', label: 'Activity' },
] as const

export type AgentSection = (typeof SECTIONS)[number]['key']

export function isSection(value: string | null): value is AgentSection {
  return SECTIONS.some((section) => section.key === value)
}

export function sectionId(section: AgentSection): string {
  return `agent-section-${section}`
}

/**
 * Bring a section into view and put the focus on it.
 *
 * The focus moves too, so a keyboard user who chose "Approvals" carries on
 * from the approvals rather than from the button they pressed. The scroll is
 * instant for anybody who has asked their system for less motion.
 */
export function jumpTo(section: AgentSection): boolean {
  const target = document.getElementById(sectionId(section))

  if (target === null) return false

  // A section whose card starts folded away opens on arrival: landing on a
  // closed header is landing short of what the link was for.
  const folded = target.querySelector<HTMLButtonElement>('.collapsible__toggle[aria-expanded="false"]')
  folded?.click()

  const still =
    typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches

  if (typeof target.scrollIntoView === 'function') {
    target.scrollIntoView({ behavior: still ? 'auto' : 'smooth', block: 'start' })
  }

  target.focus({ preventScroll: true })

  return true
}
