import { useEffect, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import type { Conversation, ConversationWhatsApp } from '@/api/types'
import { isWindowClosedError } from '@/api/whatsapp'
import { formatClock, formatDayShort } from '@/lib/datetime'

/**
 * WhatsApp's 24-hour customer service window, as the composer reads it.
 *
 * Free text may go only within 24 hours of the guest's latest message;
 * outside it, only approved templates (and our own internal notes, which never
 * leave Habitat). The server says whether the window is open and when it
 * closes; the screen keeps time from there, so a window that closes while the
 * thread is open closes on screen too.
 */
export interface WhatsAppWindow {
  open: boolean
  /** When free text stops; null when the guest has never written. */
  closesAt: string | null
  /** How long is left while it is open, when the server said when it closes. */
  leftMs: number | null
  /** The moment this was worked out at. */
  at: number
}

/** Half a minute: the countdown is read in minutes. */
const TICK_MS = 30_000

/** The longest a browser timer can wait; a window is never this far off anyway. */
const LONGEST_TIMER_MS = 2_147_483_647

/** The window at a moment. A refusal from the server closes it whatever the data said. */
export function windowState(whatsapp: ConversationWhatsApp, now: number, refused = false): WhatsAppWindow {
  const closesAt = whatsapp.window_closes_at
  const end = closesAt === null ? Number.NaN : Date.parse(closesAt)
  const open = !refused && whatsapp.window_open && (Number.isNaN(end) || end > now)

  return { open, closesAt, leftMs: open && !Number.isNaN(end) ? end - now : null, at: now }
}

/** "3 h 12 min", "45 min", "2 h", "under 1 min". */
export function timeLeftText(ms: number): string {
  const minutes = Math.floor(ms / 60_000)
  if (minutes < 1) return 'under 1 min'

  const hours = Math.floor(minutes / 60)
  const rest = minutes % 60
  if (hours === 0) return `${rest} min`

  return rest === 0 ? `${hours} h` : `${hours} h ${rest} min`
}

/** The closing time on this person's own clock, with the day when it is not today. */
export function untilText(closesAt: string, now: number): string {
  const end = new Date(closesAt)
  const sameDay = new Date(now).toDateString() === end.toDateString()

  return sameDay ? formatClock(end) : `${formatDayShort(end)}, ${formatClock(end)}`
}

/**
 * The opened thread's window, or null for a thread that is not on WhatsApp.
 *
 * `send` is the composer's send: when the server refuses free text because
 * the window is closed, the window reads closed at once and the thread is read
 * again, so what the server now says takes over from there.
 */
export function useWhatsAppWindow(
  conversation: Conversation | undefined,
  send: { error: unknown; submittedAt: number },
  thread: { dataUpdatedAt: number },
): WhatsAppWindow | null {
  const client = useQueryClient()
  const whatsapp = conversation?.whatsapp ?? null
  const conversationId = conversation?.id ?? null
  const open = whatsapp?.window_open === true
  const closesAt = whatsapp?.window_closes_at ?? null
  const [now, setNow] = useState(() => Date.now())

  // The clock: at once for the thread just opened, every half minute for the
  // countdown, and on the moment the window closes.
  useEffect(() => {
    if (!open) return

    const tick = () => setNow(Date.now())
    const end = closesAt === null ? Number.NaN : Date.parse(closesAt)
    const soon = window.setTimeout(tick, 0)
    const every = window.setInterval(tick, TICK_MS)
    const closing = Number.isNaN(end)
      ? null
      : window.setTimeout(tick, Math.min(LONGEST_TIMER_MS, Math.max(0, end - Date.now()) + 250))

    return () => {
      window.clearTimeout(soon)
      window.clearInterval(every)
      if (closing !== null) window.clearTimeout(closing)
    }
  }, [open, closesAt])

  // Refused for the window: read the thread again, whose window now says so.
  const error = send.error
  useEffect(() => {
    if (conversationId !== null && isWindowClosedError(error)) {
      void client.invalidateQueries({ queryKey: ['conversation', conversationId] })
    }
  }, [client, conversationId, error])

  if (whatsapp === null) return null

  // Until the thread has been read again after the refusal.
  const refused = isWindowClosedError(error) && thread.dataUpdatedAt < send.submittedAt

  return windowState(whatsapp, now, refused)
}
