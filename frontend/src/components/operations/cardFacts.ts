import { ApiError } from '@/api/client'
import { columnLabel, type BoardCard, type CardChange } from '@/api/operationsBoard'
import { formatClock, formatDayShort, formatMoment, fromZonedInput, toZonedInput, zoneLabel } from '@/lib/datetime'
import { addCalendarDays, dateInTimezone } from '@/lib/format'

/**
 * What a card says about itself, worked out once for the card, the detail
 * panel and the history: how its deadline reads, what colour a label wears,
 * and what a change did in words.
 */

/** Narrower than this the board shows one column at a time. */
export const PHONE_QUERY = '(max-width: 640px)'

export type DeadlineTone = 'overdue' | 'today' | 'upcoming' | 'done'

export interface Deadline {
  tone: DeadlineTone
  /** What the chip says: "Due today 14:00", "Overdue since 12 Dec". */
  text: string
  /** The whole moment and its zone, for the tooltip and screen readers. */
  full: string
}

function browserZone(): string {
  return Intl.DateTimeFormat().resolvedOptions().timeZone
}

/** A day in a zone, or in the browser's when the zone is not one Intl knows. */
function dayIn(date: Date, timeZone: string | null): string {
  try {
    return dateInTimezone(date, timeZone ?? browserZone())
  } catch {
    return dateInTimezone(date, browserZone())
  }
}

/** The property's zone, which is the clock a deadline is set and read on. */
export function cardZone(card: Pick<BoardCard, 'property'>): string | null {
  return card.property?.timezone ?? null
}

/**
 * How a card's deadline reads now: overdue in red, due today in amber, later
 * plainly. A finished card's deadline is history, not a warning.
 */
export function deadlineOf(card: Pick<BoardCard, 'due_at' | 'column' | 'property'>, now: Date): Deadline | null {
  if (!card.due_at) return null

  const due = new Date(card.due_at)
  if (Number.isNaN(due.getTime())) return null

  const timeZone = cardZone(card)
  const full = `${formatMoment(due, { timeZone })}, ${zoneLabel(timeZone, due)}`
  const time = formatClock(due, { timeZone })
  const dueDay = dayIn(due, timeZone)
  const today = dayIn(now, timeZone)

  if (card.column === 'done') {
    return { tone: 'done', text: `Was due ${formatDayShort(due, { timeZone })}`, full }
  }

  if (due.getTime() < now.getTime()) {
    return {
      tone: 'overdue',
      text: dueDay === today ? `Overdue since ${time}` : `Overdue since ${formatDayShort(due, { timeZone })}`,
      full,
    }
  }

  if (dueDay === today) return { tone: 'today', text: `Due today ${time}`, full }
  if (dueDay === addCalendarDays(today, 1)) return { tone: 'upcoming', text: `Due tomorrow ${time}`, full }

  return { tone: 'upcoming', text: `Due ${formatDayShort(due, { timeZone })}, ${time}`, full }
}

/** The time a deadline gets when only its day is picked. */
export const DEFAULT_TIME = '12:00'

/** A deadline as the day and time boxes show it, on the property's clock. */
export function deadlineInputs(dueAt: string | null, timeZone: string | null): { date: string; time: string } {
  if (!dueAt) return { date: '', time: '' }

  const due = new Date(dueAt)
  if (Number.isNaN(due.getTime())) return { date: '', time: '' }

  const local = toZonedInput(due, timeZone)

  return { date: local.slice(0, 10), time: local.slice(11, 16) }
}

/** The instant a day and time name on the property's clock, or null when no day is picked. */
export function deadlineFrom(date: string, time: string, timeZone: string | null): string | null {
  if (date === '') return null

  return fromZonedInput(`${date}T${time || DEFAULT_TIME}`, timeZone).toISOString()
}

/**
 * A label's colour. The ones the bots use most have their own, and "overdue"
 * and "urgent" are the only red ones; any other label always gets the same
 * colour from its name.
 */
const KNOWN_TONES: Record<string, string> = {
  overdue: 'rose',
  urgent: 'rose',
  'guest request': 'indigo',
  maintenance: 'orange',
  cleaning: 'sky',
  wifi: 'sky',
  keys: 'slate',
  supplies: 'emerald',
}

const OTHER_TONES = ['sky', 'indigo', 'emerald', 'orange', 'slate', 'zinc']

export function labelTone(label: string): string {
  const key = normaliseLabel(label).toLowerCase()
  const known = KNOWN_TONES[key]
  if (known !== undefined) return known

  let hash = 0
  for (const character of key) hash = (hash * 31 + character.charCodeAt(0)) >>> 0

  return OTHER_TONES[hash % OTHER_TONES.length] ?? 'slate'
}

/** The longest label kept, so a chip stays a chip, and how many a card holds. */
export const LABEL_MAX = 40
export const LABELS_PER_CARD = 12

/**
 * A label as the server keeps it: lower case, no outer spaces, single spaces
 * inside, not too long.
 */
export function normaliseLabel(label: string): string {
  return label.trim().replace(/\s+/g, ' ').toLowerCase().slice(0, LABEL_MAX).trim()
}

/** The labels with one more, unless it is empty, already there, or one too many. */
export function withLabel(labels: string[], label: string): string[] {
  const added = normaliseLabel(label)
  if (added === '' || labels.length >= LABELS_PER_CARD) return labels
  if (labels.some((existing) => existing.toLowerCase() === added)) return labels

  return [...labels, added]
}

export function withoutLabel(labels: string[], label: string): string[] {
  return labels.filter((existing) => existing !== label)
}

// ---------------------------------------------------------------------------
// Changes, in words

export interface ChangeRow {
  field: string
  before: string
  after: string
}

const FIELD_NAMES: Record<string, string> = {
  column: 'Column',
  status: 'Status',
  labels: 'Labels',
  due_at: 'Deadline',
  priority: 'Priority',
  property_id: 'Property',
  property: 'Property',
  title: 'Title',
  description: 'Notes',
  removed_at: 'Removed',
  assigned_to_id: 'Assignee',
  responsible_agents: 'Bots',
}

function fieldName(key: string): string {
  const known = FIELD_NAMES[key]
  if (known !== undefined) return known

  const words = key.replace(/_id$/, '').replace(/_/g, ' ')

  return words.charAt(0).toUpperCase() + words.slice(1)
}

function shorten(text: string, length = 90): string {
  return text.length > length ? `${text.slice(0, length - 3)}...` : text
}

export interface ChangeWords {
  /** The zone deadlines are read in: the card's property's. */
  timeZone?: string | null
  propertyName?: (id: string) => string | undefined
  /** A bot's name from its id, for "Bots" changes. */
  agentName?: (id: string) => string | undefined
}

/** A value from a change as text: itself, its name, or failing those its JSON. */
function plain(value: unknown): string {
  if (typeof value === 'string') return value
  if (typeof value === 'number' || typeof value === 'bigint' || typeof value === 'boolean') return String(value)

  const named = typeof value === 'object' && value !== null ? (value as { name?: unknown }).name : undefined
  if (typeof named === 'string') return named

  return JSON.stringify(value) ?? ''
}

function valueText(key: string, value: unknown, options: ChangeWords): string {
  if (value === null || value === undefined || value === '') return 'none'

  if (Array.isArray(value)) {
    if (value.length === 0) return 'none'

    return value
      .map((item: unknown) => (key === 'responsible_agents' ? (options.agentName?.(plain(item)) ?? 'a bot') : plain(item)))
      .join(', ')
  }

  if (typeof value === 'boolean') return value ? 'yes' : 'no'
  if (typeof value === 'object') return shorten(plain(value))

  const text = plain(value)

  switch (key) {
    case 'column':
      return columnLabel(text)
    case 'status':
    case 'priority':
      return text.charAt(0).toUpperCase() + text.slice(1).replace(/_/g, ' ')
    case 'due_at':
      return formatMoment(text, { timeZone: options.timeZone ?? null })
    case 'removed_at':
      return 'removed'
    case 'property_id':
      return options.propertyName?.(text) ?? 'another property'
    default:
      return shorten(text)
  }
}

/** What a change did, field by field, before and after. Unchanged fields are left out. */
export function changeRows(change: Pick<CardChange, 'before' | 'after'>, options: ChangeWords = {}): ChangeRow[] {
  const before = change.before ?? {}
  const after = change.after ?? {}
  const keys = [...new Set([...Object.keys(before), ...Object.keys(after)])]

  return keys
    .filter((key) => JSON.stringify(before[key] ?? null) !== JSON.stringify(after[key] ?? null))
    .map((key) => ({
      field: fieldName(key),
      before: valueText(key, before[key], options),
      after: valueText(key, after[key], options),
    }))
}

/**
 * Whether the focus on an element came from the keyboard. Elements that
 * cannot say are treated as focused by keyboard, which only opens a preview.
 */
export function isFocusVisible(element: Element): boolean {
  try {
    return element.matches(':focus-visible')
  } catch {
    return true
  }
}

/**
 * Why the server refused a change, in its own words: the first field error
 * of a validation failure, else its message, with what is blocking a card
 * from Done (outstanding checklist items) when it says.
 */
export function describeFailure(error: unknown, fallback = 'That change could not be saved.'): { message: string; blockers: string[] } {
  if (!(error instanceof ApiError)) return { message: fallback, blockers: [] }

  const payload = error.payload as { blockers?: unknown } | null
  const blockers = Array.isArray(payload?.blockers) ? payload.blockers.filter((item): item is string => typeof item === 'string') : []
  const firstFieldError = Object.values(error.errors)[0]?.[0]

  return { message: firstFieldError ?? error.message, blockers }
}
