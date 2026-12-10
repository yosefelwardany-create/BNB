import type { Conversation, Message, TagEvidence } from '@/api/types'
import { TOPIC_COLOURS } from './topics'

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
  evidence: TagEvidence | null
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

/**
 * The thread's tags in the order its header shows them: the hand-over first,
 * because a guest is waiting on it, then what the thread is about.
 */
export function threadFlags(conversation: Conversation | undefined): Flag[] {
  if (conversation === undefined) return []

  const flags: Flag[] = []

  if (conversation.needs_human != null) {
    flags.push({
      key: NEEDS_HELP,
      label: 'Needs help',
      reason: conversation.needs_human.reason,
      colour: 'rose',
      evidence: conversation.needs_human.evidence ?? null,
    })
  }

  for (const topic of conversation.topics ?? []) {
    flags.push({
      key: topic.key,
      label: topic.label,
      reason: topic.reason,
      colour: TOPIC_COLOURS[topic.key] ?? 'slate',
      evidence: topic.evidence ?? null,
    })
  }

  return flags
}

/** The tags that have a mark somewhere in these messages, so their chips can lead to it. */
export function markedFlags(messages: Message[], flags: Flag[]): Set<string> {
  const keys = new Set<string>()
  const cited = new Set(flags.map((flag) => flag.evidence?.message_id))

  for (const message of messages) {
    if (!cited.has(message.id)) continue

    const { words, whole } = marksIn(message, flags)

    words.forEach((mark) => mark.flags.forEach((flag) => keys.add(flag.key)))
    if (whole !== null) keys.add(whole.key)
  }

  return keys
}

/**
 * Bring a tag's mark into view in the thread's own scrolling list (never the
 * page), and make it pulse briefly so the eye finds it. Smooth unless the
 * reader has asked for less motion.
 */
export function showFlag(from: HTMLElement, key: string) {
  const list = from.closest('.inbox__thread')?.querySelector<HTMLElement>('.inbox__messages')
  const mark = list?.querySelector<HTMLElement>(`[data-flags~="${key}"]`)

  if (list == null || mark == null) return

  // Taken off before the layout is read below, so putting it back restarts
  // the pulse when it is already running and a second click is seen too.
  mark.classList.remove('flag-mark--pulse')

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
}

/** The marks in one message: runs of words, and the message as a whole. */
export function marksIn(message: Message, flags: Flag[]): { words: Mark[]; whole: Flag | null } {
  const spans: { from: number; to: number; flag: Flag; order: number }[] = []
  let whole: Flag | null = null

  for (const [order, flag] of flags.entries()) {
    const evidence = flag.evidence

    if (evidence == null || evidence.message_id !== message.id) continue

    if (evidence.kind !== 'words') {
      whole ??= flag
      continue
    }

    const at = locate(message.body, evidence)

    if (at !== null) spans.push({ from: at[0], to: at[1], flag, order })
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
