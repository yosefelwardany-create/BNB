import { queryOptions, type QueryClient } from '@tanstack/react-query'
import { api } from '@/api/client'
import { FRESH } from '@/api/queries'
import type { CheckSummary } from '@/api/photoChecks'
import type { TurnoverState } from '@/api/turnoverState'
import type { Money } from '@/api/types'

/**
 * The host's turnover schedule (routes/api/turnover-schedule.php).
 *
 * One row per clean, on its property's own calendar day. Times are absolute
 * instants; the screen writes them in the property's zone through
 * lib/datetime. Host-only: the server refuses a cleaner.
 */

export type QuickFilter = 'unassigned' | 'same_day' | 'issues'

export const QUICK_FILTERS: { value: QuickFilter; label: string }[] = [
  { value: 'unassigned', label: 'Unassigned' },
  { value: 'same_day', label: 'Same-day' },
  { value: 'issues', label: 'Issues' },
]

/** How often the schedule is asked again while the page is in view. */
export const SCHEDULE_POLL_MS = 20_000

export interface ScheduleRow {
  id: string
  reference: string
  title: string
  /** The property's own calendar day of the clean. */
  day: string | null
  timezone: string
  property: { id: string; name: string; timezone: string; photo_url: string | null }
  unit: { id: string; name: string } | null
  reservation_id: string | null
  checkout: { date: string; at: string; late: boolean } | null
  next_check_in: {
    reservation_id: string
    date: string
    at: string | null
    early: boolean
    guest_first_name: string | null
  } | null
  window_minutes: number | null
  same_day: boolean
  tight: boolean
  assignee: { id: string; name: string; initials: string } | null
  team: { id: string; name: string } | null
  vendor: { id: string; name: string } | null
  status: string
  state: TurnoverState
  state_label: string
  state_colour: string
  checklist: { done: number; total: number }
  media_count: number
  issue_summary: string | null
  issue_flagged_at: string | null
  timer: {
    scheduled_start: string | null
    scheduled_end: string | null
    due_at: string | null
    estimated_minutes: number | null
    started_at: string | null
    completed_at: string | null
    actual_minutes: number | null
  }
  is_reclean: boolean
  reclean_of: { id: string; reference: string } | null
  reclean: { id: string; reference: string; state: TurnoverState; state_label: string; state_colour: string } | null
}

export interface ScheduleCounts {
  total: number
  states: Record<TurnoverState, number>
  quick: Record<QuickFilter, number>
}

export interface ScheduleResponse {
  data: ScheduleRow[]
  meta: {
    from: string
    to: string
    tight_minutes: number
    max_days: number
    timezones: string[]
    counts: ScheduleCounts
    /** More turnovers than one answer carries: narrow the range. */
    truncated: boolean
    polled_at: string
  }
}

export interface ChecklistStep {
  id: string
  label: string
  status: 'pending' | 'passed' | 'failed' | 'skipped'
  proof: 'none' | 'photo' | 'video' | 'any'
  notes: string | null
  completed_at: string | null
  media_count: number
}

export interface ChecklistRoom {
  name: string
  done: number
  total: number
  items: ChecklistStep[]
}

export interface TurnoverMedia {
  id: string
  media_type: 'image' | 'video'
  mime_type: string | null
  stage: string | null
  caption: string | null
  checklist_item_id: string | null
  checklist_item_label: string | null
  uploaded_by: string | null
  created_at: string | null
  duration_seconds: number | null
  size_bytes: number | null
  /** Read through the API, with the task's own checks. */
  href: string
  /** A short-lived direct link, where the storage can give one. */
  url: string | null
  maintenance_ticket: { id: string; reference: string; title: string } | null
  damage_claim: { id: string; reservation_id: string; status: string; kind: string } | null
}

export interface TurnoverReport {
  id: string
  body: string
  author: string | null
  created_at: string | null
}

/** An issue, damage or left-behind report the cleaner sent from their portal. */
export interface CleanerReport {
  id: string
  /** issue, damage or left_behind. */
  kind: string
  kind_label: string
  severity: string | null
  summary: string
  details: string | null
  by: string | null
  /** Its photos and videos, which are also in the turnover's media. */
  media_ids: string[]
  created_at: string | null
}

/** A supply the cleaner said is running low. */
export interface SupplyFlag {
  id: string
  item: string
  label: string
  note: string | null
  by: string | null
  created_at: string | null
  resolved_at: string | null
}

export interface TurnoverDetail extends ScheduleRow {
  description: string | null
  sections: ChecklistRoom[]
  media: TurnoverMedia[]
  reports: TurnoverReport[]
  cleaner_reports: CleanerReport[]
  photo_checks: CheckSummary[]
  supply_flags: SupplyFlag[]
  supplies_open: number
  resolved_issues: { summary: string | null; resolved_at: string | null; by_name: string | null; note: string | null }[]
  ready: { at: string; by_name: string | null; photos: number; note: string | null } | null
  blocked_reason: string | null
  reservation: { id: string; confirmation_code: string | null; is_airbnb: boolean } | null
  can: {
    reassign: boolean
    reclean: boolean
    clear_issue: boolean
    create_ticket: boolean
    create_claim: boolean
    resolve_supplies: boolean
  }
}

export interface ScheduleFilters {
  from: string
  to: string
  property_ids: string[]
  cleaner_ids: string[]
  states: TurnoverState[]
  only: QuickFilter | null
}

/** Lists travel comma-joined: the client sends one value per name. */
function joined(values: string[]): string | undefined {
  return values.length === 0 ? undefined : values.join(',')
}

export const scheduleQuery = (filters: ScheduleFilters) =>
  queryOptions({
    queryKey: ['turnover-schedule', 'list', filters] as const,
    queryFn: ({ signal }) =>
      api.get<ScheduleResponse>(
        'operations/turnovers/schedule',
        {
          from: filters.from,
          to: filters.to,
          property_ids: joined(filters.property_ids),
          cleaner_ids: joined(filters.cleaner_ids),
          states: joined(filters.states),
          only: filters.only ?? undefined,
        },
        signal,
      ),
    staleTime: FRESH.live,
    // Near-real-time: asked again every 20 s, and only while the page is in
    // view (a hidden tab does not poll).
    refetchInterval: SCHEDULE_POLL_MS,
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: true,
    placeholderData: (previous) => previous,
  })

export const turnoverDetailQuery = (taskId: string) =>
  queryOptions({
    queryKey: ['turnover-schedule', 'detail', taskId] as const,
    queryFn: ({ signal }) => api.get<{ data: TurnoverDetail }>(`operations/turnovers/schedule/${taskId}`, undefined, signal),
    staleTime: FRESH.live,
    refetchInterval: SCHEDULE_POLL_MS,
    refetchIntervalInBackground: false,
  })

/** A cleaner as the picker offers them (the cleaner-options endpoint). */
export interface CleanerOption {
  id: string
  name: string
  initials: string
  rank: 'primary' | 'backup' | null
  active: boolean
}

export const cleanerOptionsQuery = (propertyId: string | null = null) =>
  queryOptions({
    queryKey: ['cleaner-options', propertyId] as const,
    queryFn: () =>
      api.get<{ data: CleanerOption[] }>('operations/cleaners/options', propertyId === null ? undefined : { property_id: propertyId }),
    staleTime: FRESH.list,
  })

// ---------------------------------------------------------------------------
// What a host does about a turnover
// ---------------------------------------------------------------------------

export function assignCleaner(taskId: string, userId: string | null) {
  return api.post<unknown>(`tasks/${taskId}/assign`, { assigned_to_id: userId })
}

export interface RecleanResponse {
  data: ScheduleRow
  reclean: ScheduleRow
  created: boolean
}

export function requestReclean(taskId: string, reason: string) {
  return api.post<RecleanResponse>(`operations/turnovers/${taskId}/reclean`, { reason: reason.trim() === '' ? null : reason.trim() })
}

/** Marks a supply the cleaner flagged as restocked. */
export function resolveSupplyFlag(flagId: string) {
  return api.post<{ data: unknown }>(`operations/supply-flags/${flagId}/resolve`)
}

export function clearIssue(taskId: string, note: string) {
  return api.post<{ data: ScheduleRow }>(`operations/turnovers/${taskId}/clear-issue`, { note: note.trim() === '' ? null : note.trim() })
}

export interface TicketResponse {
  data: { ticket: { id: string; reference: string; title: string; kind: string } }
  created: boolean
  media_attached: boolean
}

export function createMaintenanceTicket(mediaId: string) {
  return api.post<TicketResponse>(`operations/task-media/${mediaId}/maintenance-ticket`)
}

export interface ClaimResponse {
  data: {
    claim: {
      id: string
      reservation_id: string
      kind: string
      status: string
      amount: Money
      is_airbnb: boolean
      resolution_center_url: string | null
      confirmation_code: string | null
    }
  }
  created: boolean
}

/** Where an Airbnb host files a damage claim themselves (the server names the same page). */
export const AIRBNB_RESOLUTION_CENTER = 'https://www.airbnb.com/resolutions'

export function createDamageClaim(mediaId: string) {
  return api.post<ClaimResponse>(`operations/task-media/${mediaId}/damage-claim`)
}

/**
 * Put a change into every copy of a turnover the screen holds: the open
 * drawer and each schedule page. Returns what to put back if it fails.
 */
export function patchTurnover(
  client: QueryClient,
  taskId: string,
  change: (row: ScheduleRow) => ScheduleRow,
): () => void {
  const lists = client.getQueriesData<ScheduleResponse>({ queryKey: ['turnover-schedule', 'list'] })
  const detailKey = turnoverDetailQuery(taskId).queryKey
  const detail = client.getQueryData(detailKey)

  for (const [key, value] of lists) {
    if (value === undefined) continue
    client.setQueryData<ScheduleResponse>(key, {
      ...value,
      data: value.data.map((row) => (row.id === taskId ? change(row) : row)),
    })
  }

  if (detail !== undefined) {
    client.setQueryData(detailKey, { data: { ...detail.data, ...change(detail.data) } })
  }

  return () => {
    for (const [key, value] of lists) client.setQueryData(key, value)
    if (detail !== undefined) client.setQueryData(detailKey, detail)
  }
}

export function refreshSchedule(client: QueryClient) {
  return client.invalidateQueries({ queryKey: ['turnover-schedule'] })
}
