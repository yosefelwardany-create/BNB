import { queryOptions, type QueryClient } from '@tanstack/react-query'
import { api } from '@/api/client'
import type { AgentGroup, AgentHubEntry, KnowledgeShareResponse } from '@/api/types'

/**
 * Named groups of agents, and sharing one agent's learning with others.
 *
 * A group only chooses agents: it changes nothing by existing. Sharing is
 * always two steps, a preview that writes nothing and then the person's
 * click, so what lands in each knowledge base is what they read first.
 */

export const AGENT_GROUPS_KEY = ['agent-groups'] as const

export const agentGroupsQuery = () =>
  queryOptions({
    queryKey: AGENT_GROUPS_KEY,
    queryFn: () => api.get<{ data: AgentGroup[] }>('agents/groups'),
    select: (response) => response.data,
  })

export function createGroup(name: string, propertyIds: string[]) {
  return api.post<{ data: AgentGroup }>('agents/groups', { name, property_ids: propertyIds })
}

export function updateGroup(id: string, changes: { name?: string; property_ids?: string[] }) {
  return api.patch<{ data: AgentGroup }>(`agents/groups/${encodeURIComponent(id)}`, changes)
}

export function deleteGroup(id: string) {
  return api.delete<{ data: { deleted: boolean } }>(`agents/groups/${encodeURIComponent(id)}`)
}

/** The agents a group names that are on this list, in the list's order. */
export function membersOn(group: AgentGroup, agents: AgentHubEntry[]): string[] {
  const wanted = new Set(group.property_ids)

  return agents.filter((agent) => wanted.has(agent.property_id)).map((agent) => agent.property_id)
}

export function invalidateGroups(queryClient: QueryClient): void {
  void queryClient.invalidateQueries({ queryKey: AGENT_GROUPS_KEY })
}

export interface ShareRequest {
  /** The property whose knowledge base holds the learning. */
  propertyId: string
  entryId: string
  targets: string[]
}

/** What sharing would do for each agent. Writes nothing. */
export function previewShare({ propertyId, entryId, targets }: ShareRequest) {
  return api.post<KnowledgeShareResponse>('agents/knowledge-shares/preview', {
    property_id: propertyId,
    entry_id: entryId,
    target_property_ids: targets,
  })
}

/** Add the learning to each chosen agent's knowledge base, as previewed. */
export function applyShare({ propertyId, entryId, targets }: ShareRequest, guestSafe: boolean) {
  return api.post<KnowledgeShareResponse>('agents/knowledge-shares', {
    property_id: propertyId,
    entry_id: entryId,
    target_property_ids: targets,
    guest_safe: guestSafe,
  })
}

/** Every screen that shows a knowledge base the share wrote to. */
export function invalidateShared(queryClient: QueryClient, propertyIds: string[]): void {
  for (const id of propertyIds) {
    void queryClient.invalidateQueries({ queryKey: ['property-knowledge', id] })
    void queryClient.invalidateQueries({ queryKey: ['agent-activity', id] })
  }
}
