import type { Conversation, Message, TagEvidence } from '@/api/types'
import { RELEASE_EVENT } from '@/lib/useStickToBottom'
import { FLAG_LOOKS, type FlagLine } from './topics'

/**
 * A thread's tags and where the guest's words behind them are: what
 * `FlaggedText` marks and the header's chips lead to. Kept apart from
 * the components so the rules can be read, and tested, on their own.
 */

/** A tag on the thread: its chip, why it is there, and what in the thread it rests on. */
export interface Flag {
  key: string
  label: string
  reason: string | null
  /** The chip's colour, which its marks wear too. */
  colour: string
  /** The line under its marked words, and under its chip's name: never colour alone. */
  line?: FlagLine
  evidence: TagEvidence | null
  /**
   * The same words again in the guest's other messages: each one marked too,
   * and visited in turn from the chip.
   */
  extra?: TagEvidence[]
}

/** One run of marked words in a message. The first flag is the one shown; any others overlapped it. */
export interface Mark {
  from: number
  to: number
  flags: [Flag, ...Flag[]]
}

export const NEEDS_HELP = 'needs_help'

/** The colours a chip can be, and so a mark. */
const COLOURS = ['emerald', 'amber', 'rose', 'sky', 'slate', 'zinc', 'indigo', 'orange']

/** How long a mark brought into view pulses, to be found. */
const PULSE_MS = 1600

/** At most this many more of a tag's words are marked, beyond the ones that filed it. */
const MORE_MARKS = 20


/**
 * The thread's tags in the order its header shows them: the hand-over first,
 * because a guest is waiting on it, then what the thread is about.
 */
export function threadFlags(conversation: Conversation | undefined): Flag[] {
  if (conversation === undefined) return []

  const flags: Flag[] = []
  const messages = conversation.messages ?? []

  if (conversation.needs_human != null) {
    flags.push({
      key: NEEDS_HELP,
      label: 'Needs help',
      reason: conversation.needs_human.reason,
      ...look(NEEDS_HELP),
      evidence: conversation.needs_human.evidence ?? null,
    })
  }

  for (const topic of conversation.topics ?? []) {
    const evidence = topic.evidence ?? null

    flags.push({
      key: topic.key,
      label: topic.label,
      reason: topic.reason,
      ...look(topic.key),
      evidence,
      extra: echoes(messages, evidence),
    })
  }

  return flags
}

function escapeRegExp(text: string): string {
  return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

function look(key: string): { colour: string; line: FlagLine } {
  return FLAG_LOOKS[key] ?? { colour: 'slate', line: 'solid' }
}

/**
 * The words that filed a tag, wherever else the guest wrote them: whole words,
 * in any case, in the guest's own messages. The span that filed it is left
 * out (it is the tag's evidence already).
 */
export function echoes(messages: Message[], evidence: TagEvidence | null): TagEvidence[] {
  const text = evidence?.kind === 'words' ? (evidence.text ?? '').trim() : ''

  if (evidence == null || text === '') return []

  // Never part of a longer word, as the server matches its rules.
  const pattern = new RegExp(`(?<![\\p{L}\\p{N}])${escapeRegExp(text)}(?![\\p{L}\\p{N}])`, 'giu')
  const found: TagEvidence[] = []

  for (const message of messages) {
    if (message.direction !== 'inbound' || message.is_internal_note) continue

    for (const match of message.body.matchAll(pattern)) {
      const start = Array.from(message.body.slice(0, match.index)).length

      if (message.id === evidence.message_id && start === evidence.start) continue

      found.push({ message_id: message.id, start, length: Array.from(match[0]).length, text: match[0], kind: 'words' })

      if (found.length >= MORE_MARKS) return found
    }
  }

  return found
}

/** The tags that have a mark somewhere in these messages, so their chips can lead to it. */
export function markedFlags(messages: Message[], flags: Flag[]): Set<string> {
  return new Set(flagCounts(messages, flags).keys())
}

/** How many marks each tag has in these messages: what its chip counts through. */
export function flagCounts(messages: Message[], flags: Flag[]): Map<string, number> {
  const counts = new Map<string, number>()
  const cited = new Set(flags.flatMap((flag) => spansOf(flag).map((span) => span.message_id)))

  for (const message of messages) {
    if (!cited.has(message.id)) continue

    const { words, whole } = marksIn(message, flags)

    words.forEach((mark) => mark.flags.forEach((flag) => counts.set(flag.key, (counts.get(flag.key) ?? 0) + 1)))
    if (whole !== null) counts.set(whole.key, (counts.get(whole.key) ?? 0) + 1)
  }

  return counts
}

/** Whether a tag points at a message that is not among these. */
export function pointsElsewhere(messages: Message[], flag: Flag): boolean {
  const id = flag.evidence?.message_id

  return id !== undefined && !messages.some((message) => message.id === id)
}

/**
 * The marks of a tag in the thread, in reading order: what its chip visits
 * one after another.
 */
export function marksOf(list: HTMLElement, key: string): HTMLElement[] {
  return Array.from(list.querySelectorAll<HTMLElement>(`[data-flags~="${key}"]`))
}

/**
 * Bring one of a tag's marks into view in the thread's own scrolling list
 * (never the page), make it pulse briefly so the eye finds it, and move focus
 * to it so a screen reader reads it. Smooth unless the reader has asked for
 * less motion. The list stops holding itself at the latest message first, so
 * it does not snap back.
 *
 * `index` counts through the tag's marks and wraps round; the answer says
 * which one was shown and of how many, or null when there is none to show.
 */
export function showFlag(from: HTMLElement, key: string, index = 0): { index: number; total: number } | null {
  const list = from.closest('.inbox__thread')?.querySelector<HTMLElement>('.inbox__messages')
  const marks = list == null ? [] : marksOf(list, key)
  const at = marks.length === 0 ? 0 : ((index % marks.length) + marks.length) % marks.length
  const mark = marks[at]

  if (list == null || mark === undefined) return null

  list.dispatchEvent(new CustomEvent(RELEASE_EVENT))

  // Taken off before the layout is read below, so putting it back restarts
  // the pulse when it is already running and a second click is seen too.
  marks.forEach((each) => each.classList.remove('flag-mark--pulse'))

  const box = mark.getBoundingClientRect()
  const frame = list.getBoundingClientRect()
  const top = Math.max(0, list.scrollTop + box.top - frame.top - (list.clientHeight - box.height) / 2)
  const still =
    typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches

  if (typeof list.scrollTo === 'function') {
    list.scrollTo({ top, behavior: still ? 'auto' : 'smooth' })
  } else {
    list.scrollTop = top
  }

  mark.classList.add('flag-mark--pulse')
  window.setTimeout(() => mark.classList.remove('flag-mark--pulse'), PULSE_MS)

  // Focus follows, without a second jump; Escape there comes back to the chip.
  if (!mark.hasAttribute('tabindex')) mark.setAttribute('tabindex', '-1')
  mark.focus({ preventScroll: true })
  const back = (event: KeyboardEvent) => {
    if (event.key !== 'Escape') return
    event.preventDefault()
    from.focus()
  }
  mark.addEventListener('keydown', back)
  mark.addEventListener('blur', () => mark.removeEventListener('keydown', back), { once: true })

  return { index: at, total: marks.length }
}

/** The marks in one message: runs of words, and the message as a whole. */
export function marksIn(message: Message, flags: Flag[]): { words: Mark[]; whole: Flag | null } {
  const spans: { from: number; to: number; flag: Flag; order: number }[] = []
  let whole: Flag | null = null

  for (const [order, flag] of flags.entries()) {
    for (const evidence of spansOf(flag)) {
      if (evidence.message_id !== message.id) continue

      if (evidence.kind !== 'words') {
        whole ??= flag
        continue
      }

      const at = locate(message.body, evidence)

      if (at !== null) spans.push({ from: at[0], to: at[1], flag, order })
    }
  }

  spans.sort((a, b) => a.from - b.from || a.order - b.order)

  const words: Mark[] = []

  for (const span of spans) {
    const last = words[words.length - 1]

    if (last !== undefined && span.from < last.to) {
      if (!last.flags.includes(span.flag)) last.flags.push(span.flag)
      continue
    }

    words.push({ from: span.from, to: span.to, flags: [span.flag] })
  }

  return { words, whole }
}

/** Everything of a tag's to mark: the words that filed it, then the same words elsewhere. */
function spansOf(flag: Flag): TagEvidence[] {
  return [...(flag.evidence === null ? [] : [flag.evidence]), ...(flag.extra ?? [])]
}

/**
 * Where the evidence's words are in the body, in the browser's own units, or
 * null if they are not there. The server counts characters as code points
 * and a JavaScript string counts UTF-16 units, so an emoji before the words
 * would otherwise shift the mark. If the words are not where they were said
 * to be (the message was edited), they are looked for once more by
 * themselves.
 */
function locate(body: string, evidence: TagEvidence): [number, number] | null {
  const { start, length, text } = evidence

  if (start === null || length === null || text === null || length <= 0 || text === '') return null

  const chars = Array.from(body)
  const from = chars.slice(0, start).join('').length
  const to = from + chars.slice(start, start + length).join('').length

  if (same(body.slice(from, to), text)) return [from, to]

  const found = body.toLowerCase().indexOf(text.toLowerCase())

  return found >= 0 && same(body.slice(found, found + text.length), text) ? [found, found + text.length] : null
}

function same(a: string, b: string): boolean {
  return a.toLowerCase() === b.toLowerCase()
}

export function colourOf(flag: Flag): string {
  return COLOURS.includes(flag.colour) ? flag.colour : 'slate'
}

export function lineOf(flag: Flag): FlagLine {
  return flag.line ?? 'solid'
}

/** A mark's classes: its tag's colour, and the line under it. */
export function markClass(flag: Flag): string {
  return `flag-mark flag-mark--${colourOf(flag)} flag-mark--line-${lineOf(flag)}`
}

/**
 * The name a mark starts with, drawn by the stylesheet so the guest's words
 * stay exactly as written (and copy as written): the first tag, and any
 * other on the same words.
 */
export function labelOf(flags: Flag[]): string {
  return flags.map((flag) => flag.label).join(' · ')
}


/** A tag's reason, as its mark's tooltip says it. */
export function describe(flag: Flag): string {
  const why = flag.reason ?? ''
  const lead: Record<TagEvidence['kind'], string | null> = {
    words: null,
    unsure: 'the agent was unsure about this message.',
    held: 'the agent held its reply to this message.',
    failed: 'the agent could not answer this message.',
  }
  const said = lead[flag.evidence?.kind ?? 'words']

  if (said !== null) return `${flag.label}: ${said}${why === '' ? '' : ` ${why}`}`

  return why === '' ? flag.label : `${flag.label}: ${why}`
}
