import { queryOptions } from '@tanstack/react-query'
import { api } from '@/api/client'
import { FRESH } from '@/api/queries'

/**
 * Today's turnovers (routes/api/turnovers.php): one card per departure, and
 * "Mark unit ready" with photo proof.
 *
 * Times are absolute instants; each card names its property's zone, and the
 * screen writes them through lib/datetime in that zone. A guest is only ever
 * a first name and a head count here: the server sends nothing that reaches
 * them or says what they paid.
 */

export type TurnoverDay = 'yesterday' | 'today' | 'tomorrow'

export const DAY_OFFSETS: Record<TurnoverDay, number> = { yesterday: -1, today: 0, tomorrow: 1 }

export interface TurnoverNote {
  kind: 'pets' | 'infant' | 'cot' | 'extra_bed' | 'note'
  which: 'departure' | 'arrival'
  label: string
  text: string
}

export interface TurnoverChange {
  reservation_id: string
  which: 'departure' | 'arrival'
  summary: string
  changed_at: string | null
  today: boolean
}

export interface TurnoverChecklistItem {
  id: string
  label: string
  section: string | null
  status: 'pending' | 'passed' | 'failed' | 'skipped'
  requires_photo: boolean
}

export interface UnitReady {
  at: string
  by_id: string | null
  by_name: string | null
  photos: number
  note: string | null
}

export interface TurnoverTask {
  id: string
  reference: string
  kind: string
  status: string
  status_label: string
  status_colour: string
  assignee: { id: string; name: string } | null
  team: { id: string; name: string } | null
  estimated_minutes: number | null
  scheduled_start: string | null
  due_at: string | null
  checklist: { total: number; done: number }
  checklist_items: TurnoverChecklistItem[]
  photos: number
  ready: UnitReady | null
  can_mark_ready: boolean
  cannot_mark_ready_reason: string | null
}

export interface Turnover {
  /** The departing booking's id. */
  id: string
  /** The property's own calendar date of the departure. */
  date: string
  timezone: string
  property: { id: string; name: string; photo_url: string | null }
  unit: { id: string; name: string } | null
  departure: {
    reservation_id: string
    guest_first_name: string | null
    guests: number | null
    at: string
    late_checkout: boolean
    checked_out: boolean
  }
  next_arrival: {
    reservation_id: string
    guest_first_name: string | null
    guests: number | null
    nights: number
    date: string
    at: string | null
    same_day: boolean
    early_check_in: boolean
  } | null
  window: {
    from: string
    until: string | null
    minutes: number | null
    estimated_minutes: number
    too_short: boolean
  }
  changes: TurnoverChange[]
  notes: TurnoverNote[]
  task: TurnoverTask | null
}

export interface TurnoversResponse {
  data: Turnover[]
  meta: {
    date: string | null
    offset: number | null
    /** Each property's own day for what was asked: more than one across time zones. */
    dates: string[]
    timezones: string[]
    /** False for somebody who sees only the cleans given to them. */
    sees_all: boolean
    /** Set when photos would be lost at the next deploy. */
    photos_notice: string | null
  }
}

export interface MarkReadyResponse {
  data: {
    id: string
    reference: string
    status: string
    status_label: string
    status_colour: string
    completed_at: string | null
    ready: UnitReady | null
  }
  already_ready: boolean
}

/** Either a named calendar date or a day relative to each property's own today. */
export type TurnoverSelection = { date: string } | { day: TurnoverDay }

export const turnoversQuery = (selection: TurnoverSelection) =>
  queryOptions({
    queryKey: ['turnovers', selection] as const,
    queryFn: () =>
      api.get<TurnoversResponse>(
        'operations/turnovers',
        'date' in selection ? { date: selection.date } : { offset: DAY_OFFSETS[selection.day] },
      ),
    staleTime: FRESH.live,
    refetchOnWindowFocus: true,
  })

/** A chosen photo, with its preview address in this tab's memory (null where the browser has none). */
export interface DraftPhoto {
  file: File
  preview: string | null
  /** Round 9, the cleaner portal: a video as well as a photo. Absent: a photo. */
  kind?: 'image' | 'video'
  /** A video's length in seconds, where the browser could read it. */
  duration?: number | null
  /** A still from a video, sent with it. */
  poster?: File | null
  /** The same key on every retry of this upload. */
  key?: string
}

export interface ReadyDraft {
  photos: DraftPhoto[]
  note: string
  /** Checklist items ticked in the sheet. */
  ticked: string[]
  /** A photo for an item that needs its own. */
  itemPhotos: Record<string, File>
}

export const EMPTY_DRAFT: ReadyDraft = { photos: [], note: '', ticked: [], itemPhotos: {} }

export function markUnitReady(taskId: string, draft: ReadyDraft): Promise<MarkReadyResponse> {
  const form = new FormData()

  for (const { file } of draft.photos) form.append('photos[]', file, file.name)
  if (draft.note.trim() !== '') form.append('note', draft.note.trim())
  for (const id of draft.ticked) form.append('checklist[]', id)
  for (const [id, photo] of Object.entries(draft.itemPhotos)) form.append(`checklist_photos[${id}]`, photo, photo.name)

  return api.post<MarkReadyResponse>(`operations/turnovers/${taskId}/ready`, form)
}
