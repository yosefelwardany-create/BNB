import { queryOptions } from '@tanstack/react-query'
import { api } from '@/api/client'
import { FRESH } from '@/api/queries'
import { botFace } from '@/lib/botAvatars'
import { isGreen } from '@/lib/isGreen'

/**
 * Habitat Home (routes/api/home.php): the room, the day's conversation and
 * the actions taken from it.
 *
 * The server decides everything that matters here: whose message goes where,
 * what today is, what a button would change, and whether it did. This file
 * only names the shapes.
 */

/** Who a message is for: everything I may see, one agent, or a chosen group. */
export type HomeMode = 'habitat' | 'agent' | 'group'

/** A record picked on screen: what "this guest" and "turn it off" refer to. */
export interface HomeRecord {
  type: 'conversation' | 'reservation' | 'photo_check' | 'change_request' | 'setting'
  id: string
  label: string
}

export interface HomeFocus {
  mode: HomeMode
  property_ids: string[]
  record: HomeRecord | null
}

// ---------------------------------------------------------------------------
// The room
// ---------------------------------------------------------------------------

/**
 * What a record supports saying about an agent right now.
 *
 * `working` only ever comes from a live record (a reply being written, a photo
 * being read). `unknown` is said when it could not be worked out.
 */
export type HomeAgentState =
  | 'working'
  | 'needs_you'
  | 'on'
  | 'drafting_only'
  | 'paused'
  | 'disconnected'
  | 'unknown'

export type HomeActivity = 'typing' | 'reading' | 'reviewing_photo' | 'thinking' | 'learning'

/** How much an agent's line asks of a person; `calm` is nothing to tell. */
export type HomeLevel = 'urgent' | 'note' | 'working' | 'good' | 'info' | 'calm'

/** The one thing an agent has to say right now. */
export interface HomeSays {
  level: HomeLevel
  text: string
  /** A little more, for who looks closer. */
  detail: string | null
  /** The item that needs a person, when that is what the line is about. */
  key: string | null
  deadline_at: string | null
}

export interface HomeAgent {
  property_id: string
  property_name: string
  city: string | null
  /** The bot's own name, or null when nobody has named it. */
  agent_name: string | null
  initial: string
  /** A face from the catalogue (`botFace`), or an uploaded picture. */
  avatar: string | null
  avatar_url: string | null
  /** The property's cover photo, small; null when it has none. */
  photo_url: string | null
  /** The colour it has everywhere on Home, settled as the room is read (`withColours`). */
  color: string | null
  state: HomeAgentState
  /** One short plain line for the state: "Writing to Maria G.", "Off". */
  state_label: string
  activity: HomeActivity | null
  since: string | null
  says: HomeSays
  /** How many items about this property need a person. */
  needs: number
}

export type HomeAttentionKind =
  | 'guest_waiting'
  | 'unchecked_arrival'
  | 'change_request'
  | 'agent_approval'
  | 'learning'
  | 'channel_error'
  | 'reviews'

export interface HomeAttention {
  /** Stable while the same thing needs a person; gone when it clears. */
  key: string
  kind: HomeAttentionKind
  /** `interrupt` comes forward; `quiet` waits in the list. */
  /** Somebody is waiting, or is about to be: red rather than orange. */
  urgent: boolean
  /** Null for something about the whole account, such as a connection. */
  property_id: string | null
  property_name: string | null
  agent_name: string | null
  photo_url: string | null
  /** "Kitchen photo still needs review". */
  title: string
  /** One or two sentences for the preview. */
  explanation: string
  /** When it has to be dealt with by, and that time in words in the property's own time. */
  deadline_at: string | null
  deadline_local: string | null
  since: string | null
  /** Duplicates folded in: 3 guests waiting at one property is one item of 3. */
  count: number
  /** The original screen. */
  href: string
}

export interface HomeBrief {
  /** One sentence from live records. */
  sentence: string
  tone: 'quiet' | 'good' | 'busy' | 'needs_you'
  /** A second, quieter line, when there is one worth having. */
  detail: string | null
  /** The day in figures; null for somebody who may not see bookings. */
  glance: { properties: number; arrivals: number; departures: number; staying: number } | null
  /** "Occupancy this week is 50%, down from 70%", when it slipped enough to say. */
  slip: string | null
}

export interface HomeChange {
  text: string
  tone: 'good' | 'info' | 'warning'
  property_id: string | null
}

export interface HomeRoom {
  workspace: {
    id: string
    name: string
    timezone: string
    /** "CET", "GMT-3": for the small print beside the date. */
    timezone_label: string
  }
  today: string
  brief: HomeBrief
  agents: HomeAgent[]
  attention: HomeAttention[]
  /** Null on the first visit of the day, or when nothing changed since. */
  since_last_visit: { at: string; changes: HomeChange[] } | null
  /** What could not be read, or is older than it should be. */
  stale: { label: string; message: string }[]
  /** Whether a live model answers open questions; false means they are simulated. */
  live_ai: boolean
  generated_at: string
}

// ---------------------------------------------------------------------------
// The conversation
// ---------------------------------------------------------------------------

export interface HomeMoney {
  amount: number
  currency: string
  formatted: string
}

export type HomeCellType = 'text' | 'number' | 'percent' | 'money' | 'date' | 'datetime'

export type HomeTone = 'neutral' | 'good' | 'warning' | 'danger'

/** A button that previews a change or asks a question; nothing runs on a click alone. */
export type HomeButton =
  | { kind: 'tool'; label: string; tool: string; arguments: Record<string, unknown>; property_ids: string[] }
  | { kind: 'ask'; label: string; message: string; mode: HomeMode; property_ids: string[]; record: HomeRecord | null }
  | { kind: 'link'; label: string; href: string }

export interface HomePicture {
  url: string | null
  taken_at: string | null
  taken_by: string | null
}

export type HomeBlock =
  | {
      type: 'figures'
      items: { label: string; value: string; hint: string | null; tone: HomeTone; href: string | null }[]
    }
  | {
      type: 'table'
      title: string | null
      columns: { key: string; label: string; type: HomeCellType }[]
      /** Cells by column key; `_href` opens the record behind the row. */
      rows: Record<string, string | number | HomeMoney | null>[]
      totals: Record<string, string | number | HomeMoney | null> | null
      href: string | null
      /** CSV downloads, for somebody who may export. */
      exports: { label: string; path: string; filename: string }[]
    }
  | {
      type: 'chart'
      title: string
      unit: 'percent' | 'money' | 'number'
      currency: string | null
      series: string[]
      /** One group per label, one value per series, already in display units. */
      points: { label: string; values: (number | null)[] }[]
    }
  | {
      type: 'records'
      title: string | null
      empty: string | null
      items: {
        title: string
        subtitle: string | null
        meta: string | null
        tone: HomeTone
        property_id: string | null
        buttons: HomeButton[]
      }[]
    }
  | {
      type: 'photos'
      photo_check_id: string
      href: string
      items: {
        title: string
        status: string
        status_label: string
        tone: HomeTone
        note: string | null
        submitted: HomePicture | null
        reference: HomePicture | null
      }[]
    }
  | {
      type: 'messages'
      conversation_id: string
      guest: string
      href: string
      items: { id: string; from: 'guest' | 'staff' | 'agent' | 'note'; author: string; body: string; at: string }[]
    }
  | {
      type: 'setting'
      property_id: string
      property_name: string
      setting: string
      label: string
      /** Exactly what it controls. */
      controls: string
      /** The actual value now, read when the entry is shown. */
      value: string | boolean | null
      value_label: string
      options: { value: string | boolean; label: string }[]
      editable: boolean
      why_not: string | null
      /** Why a switch that is on is not in effect, or null. */
      caveat: string | null
    }
  | { type: 'choices'; prompt: string; options: HomeButton[] }
  | { type: 'buttons'; items: HomeButton[] }
  | { type: 'notice'; tone: HomeTone; text: string }
  /** Something Habitat cannot finish: what is prepared, and the exact step left. */
  | { type: 'step'; text: string; label: string; href: string; external: boolean }
  /** Which properties were looked at, and where something is missing or old. */
  | {
      type: 'coverage'
      checked: { id: string; name: string }[]
      missing: { name: string; why: string }[]
      as_of: string
    }

export type HomeTargetStatus =
  | 'ready'
  | 'already'
  | 'ineligible'
  | 'unavailable'
  | 'pending'
  | 'succeeded'
  | 'failed'
  | 'unconfirmed'

export interface HomeTarget {
  id: string
  property_id: string | null
  property_name: string
  agent_name: string | null
  /** The record it is about, when it is not the property itself. */
  record_label: string | null
  status: HomeTargetStatus
  before: string | null
  after: string | null
  /** Why not, or what happened. */
  reason: string | null
}

export type HomeActionStatus =
  | 'awaiting'
  | 'running'
  | 'succeeded'
  | 'partial'
  | 'failed'
  | 'unconfirmed'
  | 'cancelled'
  | 'expired'

export interface HomeAction {
  id: string
  tool: string
  title: string
  /** What confirming does, exactly. */
  effect: string
  status: HomeActionStatus
  /** `guest_message` is the only kind that reaches a guest. */
  consequence: 'setting' | 'record' | 'guest_message' | 'channel'
  confirm_label: string
  /** A reason the person has to give, or null. */
  reason_prompt: string | null
  /** Something to tick before confirming, or null. */
  acknowledge: string | null
  /** The message as it would be sent, word for word. */
  message_preview: { to: string; via: string; body: string } | null
  targets: HomeTarget[]
  can_confirm: boolean
  can_cancel: boolean
  can_retry: boolean
  can_undo: boolean
  /** Why it cannot be undone, when it changed something and cannot. */
  undo_note: string | null
  can_apply_elsewhere: boolean
  expires_at: string | null
  confirmed_at: string | null
  confirmed_by: string | null
}

export interface HomeEntry {
  id: string
  /** The workspace day it belongs to. */
  date: string
  role: 'operator' | 'habitat' | 'agent'
  /** Who handled it. */
  author: {
    name: string
    property_id: string | null
    property_name: string | null
  }
  /** Who it was addressed to or is about. */
  mode: HomeMode
  properties: { id: string; name: string; agent_name: string | null }[]
  /** Markdown for Habitat and agents; plain text for the operator. */
  body: string | null
  blocks: HomeBlock[]
  status: 'pending' | 'done' | 'failed'
  /** Answered by a stand-in, not a live model. */
  simulated: string | null
  action: HomeAction | null
  reply_to_id: string | null
  /** Brought into today from an earlier day. */
  carried_from: { date: string; entry_id: string } | null
  /** An open item on a past day that can be brought into today. */
  can_carry: boolean
  /** Something the person may no longer see; the rest is blank. */
  hidden: string | null
  created_at: string
}

export interface HomeDaySummary {
  date: string
  messages: number
  decisions: number
}

export interface HomeDayView {
  date: string
  is_today: boolean
  read_only: boolean
  timezone: string
  focus: HomeFocus
  /** What was being typed, by scope key; the same on every device. */
  drafts: Record<string, { body: string; updated_at: string }>
  entries: HomeEntry[]
}

export interface HomeReply {
  data: HomeEntry[]
  meta: { day: string; focus: HomeFocus }
}

export const HOME_KEYS = {
  room: ['home', 'room'] as const,
  today: ['home', 'today'] as const,
  days: ['home', 'days'] as const,
  day: (date: string) => ['home', 'day', date] as const,
}

const unwrap = <T>(response: { data: T }): T => response.data

/**
 * For an agent nobody gave a colour. No red and no orange, which say that
 * something is wrong, and no green, which Home does not use at all.
 */
const COLOURS = ['#f4b928', '#4c7dff', '#a06bff', '#ff7fb0', '#27b4e6', '#c79a6b', '#5a5fd6', '#b4569e', '#7e95b3', '#e58fd8']

/** The colour somebody chose for it: its face's, else its property's. A green one is not used here. */
function chosenColour(agent: HomeAgent): string | null {
  const colour = botFace(agent.avatar)?.bg ?? agent.color

  return colour !== null && /^#[0-9a-f]{6}$/i.test(colour) && !isGreen(colour) ? colour : null
}

/**
 * One colour for each agent, the same everywhere on Home. Handed out in the
 * order the properties were added where nobody chose one: neighbours differ,
 * and a new property never recolours an old one.
 */
function withColours(room: HomeRoom): HomeRoom {
  const order = room.agents.map((agent) => agent.property_id).sort()

  return {
    ...room,
    agents: room.agents.map((agent) => ({ ...agent, color: chosenColour(agent) ?? COLOURS[order.indexOf(agent.property_id) % COLOURS.length] ?? null })),
  }
}

export const homeRoomQuery = () =>
  queryOptions({
    queryKey: HOME_KEYS.room,
    queryFn: () => api.get<{ data: HomeRoom }>('home/room').then(unwrap).then(withColours),
    staleTime: FRESH.live,
  })

export const homeTodayQuery = () =>
  queryOptions({
    queryKey: HOME_KEYS.today,
    queryFn: () => api.get<{ data: HomeDayView }>('home/today').then(unwrap),
    staleTime: FRESH.live,
  })

export const homeDaysQuery = () =>
  queryOptions({
    queryKey: HOME_KEYS.days,
    queryFn: () => api.get<{ data: HomeDaySummary[] }>('home/days').then(unwrap),
  })

export const homeDayQuery = (date: string) =>
  queryOptions({
    queryKey: HOME_KEYS.day(date),
    queryFn: () => api.get<{ data: HomeDayView }>(`home/days/${date}`).then(unwrap),
  })

/** Which draft belongs to which focus. */
export function draftKey(focus: Pick<HomeFocus, 'mode' | 'property_ids'>): string {
  return focus.mode === 'agent' ? `agent:${focus.property_ids[0] ?? ''}` : focus.mode
}

export const homeApi = {
  visit: () => api.post<unknown>('home/visit', {}),
  focus: (focus: HomeFocus) => api.put<{ data: HomeFocus }>('home/focus', focus).then(unwrap),
  draft: (scopeKey: string, body: string) =>
    api.put<{ data: { scope_key: string; body: string; updated_at: string } }>('home/drafts', {
      scope_key: scopeKey,
      body,
    }),
  send: (message: {
    body: string
    mode: HomeMode
    property_ids: string[]
    record: HomeRecord | null
    client_key: string
  }) => api.post<HomeReply>('home/messages', message),
  open: (attentionKey: string) => api.post<HomeReply>('home/open', { attention_key: attentionKey }),
  carry: (entryId: string) => api.post<HomeReply>('home/carry', { entry_id: entryId }),
  prepare: (request: {
    tool: string
    arguments: Record<string, unknown>
    property_ids: string[]
    client_key: string
  }) => api.post<HomeReply>('home/actions', request),
  confirm: (id: string, answer: { reason?: string; acknowledged?: boolean }) =>
    api.post<{ data: HomeEntry }>(`home/actions/${id}/confirm`, answer).then(unwrap),
  cancel: (id: string) => api.post<{ data: HomeEntry }>(`home/actions/${id}/cancel`, {}).then(unwrap),
  retry: (id: string) => api.post<{ data: HomeEntry }>(`home/actions/${id}/retry`, {}).then(unwrap),
  undo: (id: string) => api.post<HomeReply>(`home/actions/${id}/undo`, {}),
  elsewhere: (id: string, propertyIds: string[]) =>
    api.post<HomeReply>(`home/actions/${id}/elsewhere`, { property_ids: propertyIds }),
}
