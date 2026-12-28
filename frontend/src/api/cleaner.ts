import { queryOptions } from '@tanstack/react-query'
import { api } from '@/api/client'
import { FRESH } from '@/api/queries'
import type { TurnoverNote, UnitReady } from '@/api/turnovers'

/**
 * The cleaner portal (routes/api/cleaner-portal.php): a cleaner's own
 * turnovers, and what they do to them from a phone.
 *
 * Every answer is the caller's own work. A host previewing a cleaner adds
 * `view_as` (a cleaner's user id, or `sample`) to the reads; the server
 * answers as that cleaner and refuses every change carrying it. The payloads
 * hold no money, no guest contact details and no messages: a guest is a first
 * name and a head count.
 *
 * Times are instants; each turnover names its property's zone.
 */

export type ProofKind = 'photo' | 'video' | 'any'
export type MediaStage = 'before' | 'after' | 'damage' | 'issue' | 'supplies' | 'left_behind' | 'ready'
export type ChecklistStatus = 'pending' | 'passed' | 'failed' | 'skipped'
export type ReportKind = 'issue' | 'damage' | 'left_behind'
export type ReportSeverity = 'minor' | 'moderate' | 'major' | 'critical'

export interface MediaLimits {
  image_max_mb: number
  video_max_mb: number
  video_max_seconds: number
}

export interface CleanerMedia {
  id: string
  type: 'image' | 'video'
  /** One of {@link MediaStage}; older photos may carry 'during'. */
  stage: string
  checklist_item_id: string | null
  report_id: string | null
  supply_flag_id: string | null
  caption: string | null
  mime_type: string | null
  size_bytes: number | null
  duration_seconds: number | null
  url: string | null
  poster_url: string | null
  created_at: string | null
  mine: boolean
  can_delete: boolean
}

export interface CleanerChecklistItem {
  id: string
  label: string
  section: string | null
  status: ChecklistStatus
  note: string | null
  proof: ProofKind | null
  proof_met: boolean
  media: CleanerMedia[]
}

export interface CleanerSupplyFlag {
  id: string
  item: string
  label: string
  note: string | null
  flagged_at: string | null
  resolved_at: string | null
  mine: boolean
  media: CleanerMedia[]
}

export interface CleanerReport {
  id: string
  kind: ReportKind
  kind_label: string
  severity: ReportSeverity | null
  summary: string
  details: string | null
  created_at: string | null
  mine: boolean
  media: CleanerMedia[]
}

export interface AccessCodeShown {
  label: string
  code: string
  valid_from: string | null
  valid_until: string | null
}

export interface CleanerTurnover {
  id: string
  reference: string
  kind: string
  /** The property's own calendar date of the clean. */
  date: string
  timezone: string
  is_today: boolean
  property: { id: string; name: string; address: string | null; map_url: string | null }
  unit: { id: string; name: string } | null
  access: { notes: string | null; codes: AccessCodeShown[] }
  checkout: { at: string | null; late: boolean; guest_first_name: string | null; guests: number | null } | null
  next_check_in: {
    at: string | null
    date: string
    early: boolean
    same_day: boolean
    guest_first_name: string | null
    guests: number | null
    nights: number | null
  } | null
  window: { from: string | null; until: string | null; minutes: number | null; estimated_minutes: number | null; tight: boolean }
  prep_notes: TurnoverNote[]
  state: string
  state_label: string
  state_colour: string
  timer: { started_at: string | null; completed_at: string | null; elapsed_minutes: number | null; estimated_minutes: number | null }
  checklist: { done: number; total: number }
  counts: { media: number; open_supply_flags: number; reports: number }
  issue: { flagged_at: string; summary: string | null } | null
  ready: (Omit<UnitReady, 'by_id'> & { videos: number }) | null
  actions: { accept: boolean; start: boolean; mark_ready: boolean }
}

export interface CleanerTurnoverDetail extends Omit<CleanerTurnover, 'checklist'> {
  checklist: { done: number; total: number; sections: { name: string; items: CleanerChecklistItem[] }[] }
  media: CleanerMedia[]
  supply_flags: CleanerSupplyFlag[]
  reports: CleanerReport[]
  blockers: string[]
  /** The supervisor's photo check of this clean, once there is one. */
  photo_check: {
    status: string
    status_label: string
    notes: { room: string; photo_id: string; photo_url: string | null; fixes: string[] }[]
  } | null
  limits: MediaLimits
}

export interface PortalMeta {
  today: string
  timezone: string
  cleaner: { id: string | null; name: string; first_name: string }
  preview: { kind: 'cleaner' | 'sample'; name: string } | null
  supplies: { key: string; label: string }[]
  limits: MediaLimits
  photos_notice: string | null
  from?: string
  to?: string
}

export interface CleanerTurnoversResponse {
  data: CleanerTurnover[]
  meta: PortalMeta
}

export interface CleanerTurnoverResponse {
  data: CleanerTurnoverDetail
  meta: PortalMeta
}

/** What the server says when a preview tries to change something. */
export const PREVIEW_ONLY = 'Preview only: nothing is changed while viewing as a cleaner.'

export const SAMPLE = 'sample'

function previewQuery(viewAs: string | null): Record<string, string> {
  return viewAs === null ? {} : { view_as: viewAs }
}

export const cleanerTurnoversQuery = (viewAs: string | null, range: { from: string; to: string } | null = null) =>
  queryOptions({
    queryKey: ['cleaner-turnovers', viewAs, range] as const,
    queryFn: () =>
      api.get<CleanerTurnoversResponse>('cleaner/turnovers', { ...previewQuery(viewAs), ...(range ?? {}) }),
    staleTime: FRESH.live,
    refetchOnWindowFocus: true,
  })

export const cleanerTurnoverQuery = (id: string, viewAs: string | null) =>
  queryOptions({
    queryKey: ['cleaner-turnover', id, viewAs] as const,
    queryFn: () => api.get<CleanerTurnoverResponse>(`cleaner/turnovers/${id}`, previewQuery(viewAs)),
    staleTime: FRESH.live,
    refetchOnWindowFocus: true,
  })

export interface TransitionResponse {
  data: CleanerTurnover
  already: boolean
}

export function transitionTurnover(id: string, action: 'accept' | 'start'): Promise<TransitionResponse> {
  return api.post<TransitionResponse>(`cleaner/turnovers/${id}/${action}`)
}

export interface ChecklistSaveResponse {
  data: CleanerChecklistItem
  checklist: { done: number; total: number }
}

export function saveChecklistItem(
  turnoverId: string,
  itemId: string,
  change: { status: ChecklistStatus; note?: string | null },
): Promise<ChecklistSaveResponse> {
  return api.patch<ChecklistSaveResponse>(`cleaner/turnovers/${turnoverId}/checklist/${itemId}`, change)
}

export interface MediaUpload {
  file: File
  stage: MediaStage
  checklistItemId?: string | null
  durationSeconds?: number | null
  poster?: File | null
  replaces?: string | null
  /** The same key on a retry: the server keeps the file once. */
  clientKey?: string | null
}

export interface MediaResponse {
  data: CleanerMedia
  checklist: { done: number; total: number }
}

export function uploadMedia(turnoverId: string, upload: MediaUpload): Promise<MediaResponse> {
  const form = new FormData()
  form.append('file', upload.file, upload.file.name)
  form.append('stage', upload.stage)
  if (upload.checklistItemId) form.append('checklist_item_id', upload.checklistItemId)
  if (upload.durationSeconds != null) form.append('duration_seconds', String(Math.max(1, Math.round(upload.durationSeconds))))
  if (upload.poster) form.append('poster', upload.poster, upload.poster.name)
  if (upload.replaces) form.append('replaces', upload.replaces)
  if (upload.clientKey) form.append('client_key', upload.clientKey)

  return api.post<MediaResponse>(`cleaner/turnovers/${turnoverId}/media`, form)
}

export function deleteMedia(turnoverId: string, mediaId: string): Promise<{ deleted: boolean }> {
  return api.delete<{ deleted: boolean }>(`cleaner/turnovers/${turnoverId}/media/${mediaId}`)
}

export interface CleanerReadyResponse {
  data: CleanerTurnover
  already_ready: boolean
}

export function markCleanReady(turnoverId: string, note: string): Promise<CleanerReadyResponse> {
  return api.post<CleanerReadyResponse>(`cleaner/turnovers/${turnoverId}/ready`, note.trim() === '' ? {} : { note: note.trim() })
}

export interface SupplyResponse {
  data: CleanerSupplyFlag
  already: boolean
}

export function flagSupply(turnoverId: string, item: string, note: string | null, photo: File | null = null): Promise<SupplyResponse> {
  const form = new FormData()
  form.append('item', item)
  if (note !== null && note.trim() !== '') form.append('note', note.trim())
  if (photo !== null) form.append('photo', photo, photo.name)

  return api.post<SupplyResponse>(`cleaner/turnovers/${turnoverId}/supplies`, form)
}

export function withdrawSupply(turnoverId: string, flagId: string): Promise<{ data: CleanerSupplyFlag }> {
  return api.delete<{ data: CleanerSupplyFlag }>(`cleaner/turnovers/${turnoverId}/supplies/${flagId}`)
}

export interface ReportDraft {
  kind: ReportKind
  severity: ReportSeverity | null
  summary: string
  details: string
  media: { file: File; durationSeconds: number | null }[]
  clientKey: string
}

export interface ReportResponse {
  data: CleanerReport
  already: boolean
}

export function sendReport(turnoverId: string, draft: ReportDraft): Promise<ReportResponse> {
  const form = new FormData()
  form.append('kind', draft.kind)
  if (draft.severity !== null && draft.kind !== 'left_behind') form.append('severity', draft.severity)
  form.append('summary', draft.summary.trim())
  if (draft.details.trim() !== '') form.append('details', draft.details.trim())
  form.append('client_key', draft.clientKey)
  draft.media.forEach(({ file, durationSeconds }, index) => {
    form.append('media[]', file, file.name)
    if (durationSeconds != null) form.append(`durations[${index}]`, String(Math.max(1, Math.round(durationSeconds))))
  })

  return api.post<ReportResponse>(`cleaner/turnovers/${turnoverId}/reports`, form)
}

/** A key for one tap, kept across retries of it. */
export function clientKey(): string {
  const random = typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
    ? crypto.randomUUID()
    : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`

  return random.slice(0, 64)
}
