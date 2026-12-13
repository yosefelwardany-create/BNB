import { queryOptions } from '@tanstack/react-query'
import { api } from '@/api/client'
import { FRESH } from '@/api/queries'
import type { Paginated } from '@/api/types'

/**
 * Cleaning checklists (routes/api/operations.php, `checklist-templates`).
 *
 * A checklist is general, or a listing's own; the listing's own wins when a
 * clean is created. Each step belongs to a room and says what proof it asks
 * for. `requires_photo` stays in step for older readers.
 */

export type Proof = 'none' | 'photo' | 'video' | 'any'

export const PROOF_OPTIONS: { value: Proof; label: string }[] = [
  { value: 'none', label: 'None' },
  { value: 'photo', label: 'Photo' },
  { value: 'video', label: 'Video' },
  { value: 'any', label: 'Photo or video' },
]

export interface ChecklistItem {
  section: string | null
  label: string
  proof: Proof
  requires_photo: boolean
}

export interface ChecklistTemplate {
  id: string
  name: string
  kind: string
  description: string | null
  property_id: string | null
  items: ChecklistItem[]
  items_count: number
  is_default: boolean
  is_active: boolean
  created_at: string | null
}

export interface StarterRoom {
  section: string
  items: { label: string; proof: Proof }[]
}

export interface DuplicatePlanEntry {
  property_id: string
  property_name: string
  template_id?: string | null
  reason?: string
}

export interface DuplicatePlan {
  created: DuplicatePlanEntry[]
  replaced: DuplicatePlanEntry[]
  skipped: DuplicatePlanEntry[]
}

/** Every active cleaning checklist: the general ones and each listing's own. */
export const cleaningChecklistsQuery = () =>
  queryOptions({
    queryKey: ['checklist-templates', { kind: 'cleaning' }] as const,
    queryFn: () => api.get<Paginated<ChecklistTemplate>>('checklist-templates', { kind: 'cleaning', per_page: 100 }),
    staleTime: FRESH.list,
  })

export const starterRoomsQuery = () =>
  queryOptions({
    queryKey: ['checklist-templates', 'starters'] as const,
    queryFn: () => api.get<{ data: StarterRoom[] }>('checklist-templates/starters'),
    staleTime: FRESH.reference,
  })

export const upcomingCountQuery = (templateId: string) =>
  queryOptions({
    queryKey: ['checklist-templates', templateId, 'upcoming'] as const,
    queryFn: () => api.get<{ data: { count: number } }>(`checklist-templates/${templateId}/upcoming`),
    staleTime: 0,
  })

export interface SaveChecklist {
  name: string
  property_id: string | null
  items: { section: string | null; label: string; proof: Proof }[]
}

export function saveChecklist(id: string | null, body: SaveChecklist) {
  return id === null
    ? api.post<{ data: ChecklistTemplate }>('checklist-templates', { ...body, kind: 'cleaning' })
    : api.patch<{ data: ChecklistTemplate }>(`checklist-templates/${id}`, { name: body.name, items: body.items })
}

export function duplicateChecklist(id: string, propertyIds: string[], dryRun: boolean) {
  return api.post<{ data: DuplicatePlan }>(`checklist-templates/${id}/duplicate`, { property_ids: propertyIds, dry_run: dryRun })
}

export function applyChecklist(id: string) {
  return api.post<{ data: { updated: number } }>(`checklist-templates/${id}/apply`)
}
