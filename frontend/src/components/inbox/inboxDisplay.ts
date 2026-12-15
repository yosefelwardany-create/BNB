import { useCallback, useState } from 'react'
import type { Message } from '@/api/types'
import { useAuth } from '@/lib/auth'

/**
 * How one person likes the inbox drawn: whether the replies the agent held
 * back are folded out of the way, and which extra details the thread header
 * always shows.
 *
 * Both are kept on the account with the other display choices (Settings >
 * Display), so they follow the person to another device. Each chat can show
 * or hide its held replies for itself; that choice is remembered per person
 * in this browser, as the guest sidebar's open or closed is, and only where
 * it differs from the account's.
 */

export type HeaderDetail = 'channel' | 'code' | 'nights' | 'guests' | 'language' | 'money' | 'local_time'

/** The header's optional details, in the order it shows them. Matches the server's list. */
export const HEADER_DETAILS: { value: HeaderDetail; label: string; hint: string }[] = [
  { value: 'channel', label: 'Booking channel', hint: 'Airbnb, Booking.com, direct…' },
  { value: 'code', label: 'Confirmation code', hint: 'The channel’s reference for the booking' },
  { value: 'nights', label: 'Nights', hint: 'How long the stay is' },
  { value: 'guests', label: 'Guests', hint: 'How many are in the party' },
  { value: 'language', label: 'Language and country', hint: 'What the guest writes in, and where from' },
  { value: 'money', label: 'Total and payout', hint: 'What the booking is worth and pays out' },
  { value: 'local_time', label: 'Local time', hint: 'The time at the property now, and its time zone' },
]

/**
 * The property's clock to begin with: the essentials alone would leave the
 * header without saying which clock the thread's times are read on.
 */
export const DEFAULT_HEADER_DETAILS: HeaderDetail[] = ['local_time']

export interface InboxDisplay {
  /** Start every chat with its held replies folded away. */
  hideHeldReplies: boolean
  /** The extra details the thread header always shows, in its order. */
  headerDetails: HeaderDetail[]
}

export function useInboxDisplay(): InboxDisplay {
  const { session } = useAuth()
  const display = session?.user.display
  const stored = display?.inbox_header_details

  return {
    hideHeldReplies: display?.inbox_hide_held_replies === true,
    headerDetails: Array.isArray(stored)
      ? HEADER_DETAILS.map((detail) => detail.value).filter((key) => stored.includes(key))
      : DEFAULT_HEADER_DETAILS,
  }
}

/**
 * A language or country by its English name ("Portuguese", "Portugal"), or
 * its code when the browser cannot name it; null without one.
 */
export function placeName(code: string | null | undefined, type: 'language' | 'region'): string | null {
  if (code == null || code === '') return null
  try {
    return new Intl.DisplayNames(['en'], { type }).of(type === 'region' ? code.toUpperCase() : code) ?? code
  } catch {
    return code.toUpperCase()
  }
}

/**
 * A note that keeps a reply the agent held, not yet dismissed with its X.
 * Dismissed ones are never drawn, whatever the toggle says.
 */
export function isHeldReply(message: Message): boolean {
  return message.held_draft !== undefined && message.held_draft.dismissed !== true
}

export const HELD_REPLIES_KEY = 'habitat.inbox.held-replies'

/** Enough chats for anybody's recent ones; the oldest choice drops off first. */
const MAX_REMEMBERED = 200

type Overrides = Record<string, 'shown' | 'hidden'>

function readOverrides(key: string): Overrides {
  try {
    const parsed: unknown = JSON.parse(localStorage.getItem(key) ?? '{}')
    return parsed !== null && typeof parsed === 'object' ? (parsed as Overrides) : {}
  } catch {
    // Private mode, or something unreadable: nothing remembered.
    return {}
  }
}

/**
 * Whether this chat's held replies are hidden: the chat's own choice if it
 * made one, else the account's. Choosing what the account already says
 * forgets the chat's choice, so changing the account's later changes it.
 */
export function useHeldRepliesHidden(
  userId: string | undefined,
  conversationId: string | null,
  hiddenByDefault: boolean,
): { hidden: boolean; toggle: () => void } {
  const key = `${HELD_REPLIES_KEY}:${userId ?? 'signed-out'}`
  const [overrides, setOverrides] = useState<{ key: string; value: Overrides }>(() => ({ key, value: readOverrides(key) }))
  const current = overrides.key === key ? overrides.value : readOverrides(key)
  const own = conversationId !== null ? current[conversationId] : undefined
  const hidden = own === undefined ? hiddenByDefault : own === 'hidden'

  const toggle = useCallback(() => {
    if (conversationId === null) return
    const next: Overrides = { ...current }
    delete next[conversationId]
    if (!hidden !== hiddenByDefault) next[conversationId] = hidden ? 'shown' : 'hidden'
    const kept = Object.fromEntries(Object.entries(next).slice(-MAX_REMEMBERED))
    try {
      localStorage.setItem(key, JSON.stringify(kept))
    } catch {
      // Private mode: the choice lasts as long as the page does.
    }
    setOverrides({ key, value: kept })
  }, [conversationId, current, hidden, hiddenByDefault, key])

  return { hidden, toggle }
}
