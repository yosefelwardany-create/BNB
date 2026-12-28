import { queryOptions } from '@tanstack/react-query'
import { api } from '@/api/client'

/**
 * Photo checks (routes/api/photo-checks.php): what each apartment should look
 * like, the live photos taken against it in the supervisor app, and the
 * damage they show. Photos are only ever taken in the app; here they are
 * watched and decided.
 */

export type CheckKind = 'cleaning' | 'checkout'
export type CheckStatus = 'in_progress' | 'needs_fix' | 'needs_review' | 'passed' | 'approved' | 'recorded'
export type ShotStatus = 'open' | 'checking' | 'pass' | 'fail' | 'retake' | 'unchecked'
export type FindingStatus = 'open' | 'resolved' | 'dismissed'

export interface Picture {
  id: string
  url: string | null
  width: number | null
  height: number | null
}

export interface CheckSummary {
  id: string
  kind: CheckKind
  status: CheckStatus
  status_label: string
  task_id: string
  rounds: number
  started_at: string | null
  finished_at: string | null
}

export interface Place {
  key: string
  property_id: string
  unit_id: string | null
  name: string
  unit_name: string | null
  standard: { id: string; is_active: boolean; angles: number; ready_angles: number } | null
  clean: {
    id: string
    reference: string
    status: string
    status_label: string
    scheduled_start: string | null
    due_at: string | null
    assignee: string | null
    checks: Partial<Record<CheckKind, CheckSummary>> | null
  } | null
  last_cleaning: CheckSummary | null
  last_checkout: CheckSummary | null
  open_damage: number
}

export interface PlacesResponse {
  data: Place[]
  meta: { may_manage: boolean; photos_notice: string | null }
}

export interface Finding {
  id: string
  kind: 'cleanliness' | 'arrangement' | 'missing' | 'damage'
  severity: 'minor' | 'moderate' | 'major'
  note: string
  fix: string | null
  location: string | null
  status: FindingStatus
  ticket: { id: string; reference: string } | null
  fee_claim_id: string | null
}

export interface Shot {
  id: string
  angle_id: string
  status: ShotStatus
  taken_at: string | null
  taken_by: string | null
  photo: Picture | null
  compared_with: (Picture & { is_standard: boolean; taken_at: string | null }) | null
  reason: string | null
  summary: string | null
  can_recheck: boolean
  findings: Finding[]
}

export interface CheckAngle {
  id: string
  room: string
  name: string
  guidance: string | null
  reference: Picture | null
  shot: Shot | null
  earlier: Shot[]
}

export interface PhotoCheck extends CheckSummary {
  property: { id: string; name: string }
  unit: { id: string; name: string } | null
  task: {
    id: string
    reference: string
    kind: string
    status: string
    status_label: string
    assignee: string | null
    reservation_id: string | null
    checklist_open: string[]
    blocked_reason: string | null
  } | null
  started_by: string | null
  approved_by: string | null
  approval_reason: string | null
  angles: CheckAngle[]
}

export interface Angle {
  id: string
  room: string
  name: string
  guidance: string | null
  look_for: string | null
  position: number
  reference: (Picture & { taken_at: string | null; taken_by: string | null }) | null
}

export interface Standard {
  id: string
  property_id: string
  unit_id: string | null
  name: string
  unit_name: string | null
  is_active: boolean
  angles: Angle[]
}

export interface Damage extends Finding {
  check_id: string
  check_kind: CheckKind
  found_at: string | null
  property: { id: string; name: string }
  unit: { id: string; name: string } | null
  angle: string
  reservation: { id: string; reference: string | null } | null
  shot: Shot
}

export type AngleInput = Pick<Angle, 'room' | 'name' | 'guidance' | 'look_for'>

const KEY = 'photo-checks'

export const OPEN_CHECK: CheckStatus[] = ['in_progress', 'needs_fix', 'needs_review']

export const placesQuery = () =>
  queryOptions({
    queryKey: [KEY, 'places'],
    queryFn: ({ signal }) => api.get<PlacesResponse>('photo-checks/places', undefined, signal),
    refetchInterval: 30_000,
  })

/** One check, asked for again every few seconds while somebody is on site. */
export const photoCheckQuery = (id: string) =>
  queryOptions({
    queryKey: [KEY, 'check', id],
    queryFn: ({ signal }) => api.get<{ data: PhotoCheck; meta: { may_manage: boolean } }>(`photo-checks/checks/${id}`, undefined, signal),
    refetchInterval: (query) => {
      const check = query.state.data?.data

      return check !== undefined && OPEN_CHECK.includes(check.status) ? 5_000 : false
    },
  })

export const placeHistoryQuery = (propertyId: string, unitId: string | null) =>
  queryOptions({
    queryKey: [KEY, 'history', propertyId, unitId],
    queryFn: ({ signal }) =>
      api.get<{ data: CheckSummary[] }>('photo-checks/checks', { property_id: propertyId, ...(unitId === null ? {} : { unit_id: unitId }) }, signal),
  })

export const standardQuery = (id: string) =>
  queryOptions({
    queryKey: [KEY, 'standard', id],
    queryFn: ({ signal }) => api.get<{ data: Standard }>(`photo-checks/standards/${id}`, undefined, signal),
  })

export const damageQuery = (status: FindingStatus) =>
  queryOptions({
    queryKey: [KEY, 'damage', status],
    queryFn: ({ signal }) => api.get<{ data: Damage[]; meta: { total: number } }>('photo-checks/damage', { status, per_page: 50 }, signal),
  })

export const createStandard = (place: Pick<Place, 'property_id' | 'unit_id'>) =>
  api.post<{ data: Standard }>('photo-checks/standards', { property_id: place.property_id, unit_id: place.unit_id })

export const setStandardActive = (id: string, isActive: boolean) =>
  api.patch<{ data: Standard }>(`photo-checks/standards/${id}`, { is_active: isActive })

export const addAngle = (standardId: string, angle: AngleInput) =>
  api.post<{ data: Angle }>(`photo-checks/standards/${standardId}/angles`, angle)

export const updateAngle = (id: string, angle: AngleInput) => api.patch<{ data: Angle }>(`photo-checks/angles/${id}`, angle)

export const removeAngle = (id: string) => api.delete<{ data: Standard }>(`photo-checks/angles/${id}`)

export const approveCheck = (id: string, reason: string) => api.post<{ data: PhotoCheck }>(`photo-checks/checks/${id}/approve`, { reason })

export const recheckShot = (id: string) => api.post<{ data: Shot }>(`photo-checks/shots/${id}/recheck`)

export const decideFinding = (id: string, status: Exclude<FindingStatus, 'open'>) =>
  api.patch<{ data: Finding }>(`photo-checks/findings/${id}`, { status })

export const ticketFromFinding = (id: string) => api.post<{ data: Finding }>(`photo-checks/findings/${id}/ticket`)

export const claimFromFinding = (id: string) => api.post<{ data: Finding }>(`photo-checks/findings/${id}/claim`)

export const photoChecksKey = [KEY] as const
