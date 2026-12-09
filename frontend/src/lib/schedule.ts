import type { ScheduledMessage } from '@/api/types'
import type { ScheduleTimingRule } from '@/api/scheduling'

/**
 * Small pieces of scheduling the screens share: a relative rule as the server
 * reads it, and which scheduled messages show in the conversation.
 */

export type Unit = 'days' | 'hours'
export type Direction = 'before' | 'after'

export interface Rule {
  amount: number
  unit: Unit
  direction: Direction
  anchor: 'check_in' | 'check_out'
  time: string
}

export const DEFAULT_RULE: Rule = { amount: 2, unit: 'days', direction: 'before', anchor: 'check_in', time: '10:00' }

/** The rule as the server reads it. A time of day only with whole days. */
export function ruleTiming(rule: Rule): ScheduleTimingRule {
  const minutes = rule.amount * (rule.unit === 'days' ? 1440 : 60)

  return {
    anchor: rule.anchor,
    offset_minutes: rule.direction === 'before' ? -minutes : minutes,
    time: rule.unit === 'days' && rule.time !== '' ? rule.time : null,
    at: null,
  }
}

/** How far ahead a scheduled message shows in the conversation itself. */
export const GHOST_WINDOW_MS = 3 * 24 * 60 * 60 * 1000

/**
 * Which scheduled messages show in the thread, where they will appear, and
 * which stay in the list below it.
 *
 * Anything due within three days is shown as a ghost at the end of the
 * conversation; one that failed recently is shown there too, with why.
 * Further ahead, or long past, it stays in the list only.
 */
export function splitScheduled(
  items: ScheduledMessage[],
  now: Date,
): { ghosts: ScheduledMessage[]; later: ScheduledMessage[] } {
  const ghosts: ScheduledMessage[] = []
  const later: ScheduledMessage[] = []

  for (const item of items) {
    if (item.status !== 'pending' && item.status !== 'sending' && item.status !== 'failed') continue

    const due = new Date(item.send_at).getTime() - now.getTime()
    const near =
      due <= GHOST_WINDOW_MS && (item.status !== 'failed' || due >= -GHOST_WINDOW_MS)

    ;(near ? ghosts : later).push(item)
  }

  ghosts.sort((a, b) => new Date(a.send_at).getTime() - new Date(b.send_at).getTime())

  return { ghosts, later }
}
