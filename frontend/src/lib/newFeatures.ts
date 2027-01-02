import { useCallback, useMemo, useSyncExternalStore } from 'react'
import { api } from '@/api/client'
import { useAuth } from '@/lib/auth'

/**
 * The small "New" labels on what the last few rounds added.
 *
 * Each label is a key here, with the day its feature reached people. It shows
 * for {@link NEW_FOR_DAYS} days from then, and goes away sooner for a person
 * who puts it away or uses the feature: that is kept on their account
 * (`display.seen_features`), so it stays gone on their other devices too.
 *
 * The server only ever adds to that list, so two tabs each putting a
 * different label away never bring one back. A save that fails costs nothing
 * worse than the label coming back on another device: it is also remembered
 * in this browser, and it lapses on its own in any case. So there is no error
 * toast for it.
 */

export interface NewFeature {
  /** What the label is on, for a screen reader's "put away" button. */
  label: string
  /** The day it reached people (YYYY-MM-DD, the account's own calendar is close enough). */
  since: string
}

export const NEW_FOR_DAYS = 14

export const NEW_FEATURES = {
  // Round 4
  'reservation-cards': { label: 'Reservation cards and agent chat', since: '2026-12-10' },
  'agent-permission-cards': { label: 'What the agent may do', since: '2026-12-10' },
  'agent-answer-test': { label: 'Test against saved answers', since: '2026-12-10' },
  'reviews-property-table': { label: 'Review properties and bot replies', since: '2026-12-10' },
  // Round 5
  'held-draft-send': { label: 'Send drafts in one click', since: '2026-12-10' },
  'flag-highlights': { label: 'Highlighted flagged text', since: '2026-12-10' },
  'guest-agents': { label: 'Ask the agent about a guest', since: '2026-12-10' },
  'agent-faces': { label: 'More agent faces', since: '2026-12-10' },
  'pricing-redesign': { label: 'The new Pricing page', since: '2026-12-10' },
  'pinned-nav': { label: 'Pinned pages', since: '2026-12-10' },
  // Round 6
  'inbox-translation': { label: 'Translated guest messages', since: '2026-12-11' },
  'strategy-night-strips': { label: 'Night-by-night strategy previews', since: '2026-12-11' },
  'manual-price-on-the-spot': { label: 'Manual prices changed on the spot', since: '2026-12-11' },
  'reports-charts': { label: 'Charts and comparisons in reports', since: '2026-12-11' },
  'inbox-agent-pause': { label: 'Pausing the agent for one guest', since: '2026-12-11' },
  'inquiry-auto-preapprove': { label: 'Agent pre-approval of inquiries', since: '2026-12-11' },
  'inbox-special-offer': { label: 'Special offer in the conversation header', since: '2026-12-11' },
  'inbox-attachments': { label: 'Photos and files in replies', since: '2026-12-11' },
  'inbox-row-room-agent': { label: 'Room and agent on each conversation', since: '2026-12-11' },
  // Round 7
  'inbox-booking-link': { label: 'Copy the Airbnb booking link', since: '2026-12-12' },
  'inbox-suggest-listing': { label: 'Suggest another listing', since: '2026-12-12' },
  'inbox-reservation-panel': { label: 'Reservation details and per-chat translation', since: '2026-12-12' },
  'inbox-guest-review': { label: 'Reviewing a guest from the chat', since: '2026-12-12' },
  'inbox-flag-jump': { label: 'Labelled flags that jump to the words', since: '2026-12-12' },
  'calendar-months': { label: 'The month-by-month calendar', since: '2026-12-12' },
  'agent-bulk-more': { label: 'More settings for several agents', since: '2026-12-12' },
  'agent-quick-actions': { label: 'Quick actions for one agent', since: '2026-12-12' },
  'learning-sharing': { label: 'Sharing a learning with other agents', since: '2026-12-12' },
  'dashboard-redesign': { label: 'The new dashboard', since: '2026-12-12' },
  'ambient-background': { label: 'Background animation', since: '2026-12-12' },
  // Round 8
  'turnovers': { label: "Today's turnovers", since: '2026-12-12' },
  'change-requests': { label: 'Change requests in the chat and the bell', since: '2026-12-12' },
  'guest-sidebar': { label: 'Guest details beside the chat', since: '2026-12-12' },
  'needs-attention': { label: 'The Needs attention queue', since: '2026-12-12' },
  'stay-offers': { label: 'Extra-night and late-checkout offers', since: '2026-12-12' },
  'composer-snippets': { label: 'Snippets filled in for the booking', since: '2026-12-12' },
  'stay-presets': { label: 'Ready-made stay messages', since: '2026-12-12' },
  'fees-and-claims': { label: 'Fees and claims', since: '2026-12-12' },
  // Round 9
  'learning-listings': { label: 'Saving a learning to several listings', since: '2026-12-13' },
  'turnovers-platform': { label: 'Turnovers: schedule, cleaners and checklists', since: '2026-12-13' },
  'cleaner-accounts': { label: 'Cleaner accounts and who cleans where', since: '2026-12-13' },
  'view-as-cleaner': { label: 'Viewing Turnovers as one of your cleaners', since: '2026-12-13' },
  'inbox-currently-hosting': { label: 'The Currently hosting filter', since: '2026-12-13' },
  'unit-colors': { label: 'Property and room colours', since: '2026-12-15' },
  // Round 10: pricing, theme and calendar display
  'pricing-bulk-nights': { label: 'Editing and bulk-editing nights on Pricing', since: '2026-12-15' },
  'dark-brightness': { label: 'Dark theme brightness', since: '2026-12-15' },
  'calendar-display-options': { label: 'Calendar display options', since: '2026-12-15' },
  // Round 10: the inbox's held replies, header and reservation sidebar
  'inbox-held-replies': { label: 'Hiding and dismissing held bot replies', since: '2026-12-15' },
  'inbox-header-details': { label: 'Choosing what the chat header shows', since: '2026-12-15' },
  // Round 10: agents' learnings, activity log and picking several agents
  'learning-revise': { label: 'Putting a turned-down learning right', since: '2026-12-15' },
  'agent-sent-messages': { label: 'Messages each agent sent, day by day', since: '2026-12-15' },
  'agent-toggle-picker': { label: 'Picking agents with toggle buttons', since: '2026-12-15' },
  // The interface from the future: motion on this device
  'motion-level': { label: 'Choosing how much the interface moves', since: '2026-12-24' },
  // Round 11: WhatsApp conversations in their own inbox
  'whatsapp-inbox': { label: 'The WhatsApp Inbox', since: '2026-12-18' },
  // Round 11: the pricing bot on the Pricing page
  'pricing-bot': { label: 'The pricing bot', since: '2026-12-18' },
  // Round 12: photo checks of each clean, and damage found by photo
  'photo-checks': { label: 'Photo checks', since: '2026-12-28' },
  // Habitat Home
  'habitat-home': { label: 'Habitat Home', since: '2027-01-02' },
  'menu-folds': { label: 'Folding the menu away on Home', since: '2027-01-02' },
} satisfies Record<string, NewFeature>

export type NewFeatureKey = keyof typeof NEW_FEATURES

const DAY = 86_400_000

/** Whether a label is still within its days, whoever is looking. */
export function isFresh(key: NewFeatureKey, now: number = Date.now()): boolean {
  const since = Date.parse(`${NEW_FEATURES[key].since}T00:00:00`)

  if (Number.isNaN(since)) return false

  return now >= since && now < since + NEW_FOR_DAYS * DAY
}

// Put away in this browser: shown as gone at once, before (or without) the
// account saying so, and kept across reloads in case the save never landed.
const STORAGE_KEY = 'habitat.seen-features'
const listeners = new Set<() => void>()
let local: ReadonlySet<string> = readStored()

function readStored(): ReadonlySet<string> {
  try {
    const parsed: unknown = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '[]')

    return new Set(Array.isArray(parsed) ? parsed.filter((key): key is string => typeof key === 'string') : [])
  } catch {
    return new Set()
  }
}

function remember(key: string): void {
  if (local.has(key)) return

  local = new Set([...local, key])

  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify([...local]))
  } catch {
    // Private windows and full storage: the account still keeps it.
  }

  listeners.forEach((listener) => listener())
}

function subscribe(listener: () => void): () => void {
  listeners.add(listener)

  return () => listeners.delete(listener)
}

function snapshot(): ReadonlySet<string> {
  return local
}

/** For tests: every label put away, so a screen reads as it will once they lapse. */
export function putAllAway(): void {
  local = new Set(Object.keys(NEW_FEATURES))
  listeners.forEach((listener) => listener())
}

/** For tests: forget what this browser put away. */
export function resetSeenFeatures(): void {
  local = new Set()

  try {
    localStorage.removeItem(STORAGE_KEY)
  } catch {
    // Nothing to forget.
  }

  listeners.forEach((listener) => listener())
}

const NONE: string[] = []

export interface NewFeatureState {
  /** Whether the label is on screen for this person now. */
  show: boolean
  /** Put the label away for good: on first use, or when dismissed. */
  markSeen: () => void
}

export function useNewFeature(key: NewFeatureKey): NewFeatureState {
  const { session } = useAuth()
  const seenOnAccount = session?.user.display?.seen_features ?? NONE
  const seenHere = useSyncExternalStore(subscribe, snapshot, snapshot)
  const signedIn = session !== null

  const show = useMemo(
    () => signedIn && isFresh(key) && !seenOnAccount.includes(key) && !seenHere.has(key),
    [key, seenHere, seenOnAccount, signedIn],
  )

  const markSeen = useCallback(() => {
    if (!show) return

    remember(key)

    // The answer is not taken as the new session: a pin saved at the same
    // moment may answer later or sooner, and either order must leave the pin
    // on screen. This browser already knows; the account is for the next one.
    api.patch('auth/profile', { display: { seen_features: [key] } }).catch(() => {
      // Remembered in this browser, and it lapses on its own: see above.
    })
  }, [key, show])

  return { show, markSeen }
}
