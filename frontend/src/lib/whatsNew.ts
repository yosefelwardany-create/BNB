/**
 * What this browser has put away of "What's New" (components/WhatsNew), per
 * person, and a way to open its history from anywhere.
 *
 * Kept here as well as on the account so a reload while the "seen" request is
 * on its way, or after one that failed, never opens the popup again.
 */

const STORAGE_PREFIX = 'habitat.whats-new.seen.'
export const OPEN_EVENT = 'habitat:whats-new'

/** Open the history from anywhere (the command palette). */
export function openWhatsNew(): void {
  window.dispatchEvent(new Event(OPEN_EVENT))
}

// What this browser has put away, per person: a set of release ids.
const listeners = new Set<() => void>()
const cache = new Map<string, ReadonlySet<string>>()
export const EMPTY: ReadonlySet<string> = new Set()

export function readSeen(userId: string): ReadonlySet<string> {
  const known = cache.get(userId)
  if (known !== undefined) return known

  let seen: ReadonlySet<string> = EMPTY
  try {
    const parsed: unknown = JSON.parse(localStorage.getItem(STORAGE_PREFIX + userId) ?? '[]')
    if (Array.isArray(parsed)) seen = new Set(parsed.filter((id): id is string => typeof id === 'string'))
  } catch {
    // Private windows and blocked storage: the account still remembers.
  }

  cache.set(userId, seen)

  return seen
}

export function rememberSeen(userId: string, ids: string[]): void {
  const next = new Set([...readSeen(userId), ...ids])
  cache.set(userId, next)

  try {
    // The newest are what matter; the list never grows without end.
    localStorage.setItem(STORAGE_PREFIX + userId, JSON.stringify([...next].slice(-100)))
  } catch {
    // Kept for this visit; the account keeps it for good.
  }

  listeners.forEach((listener) => listener())
}

export function subscribe(listener: () => void): () => void {
  listeners.add(listener)

  return () => listeners.delete(listener)
}

/** For tests: forget what this browser put away. */
export function resetWhatsNewSeen(): void {
  cache.clear()
  try {
    for (const key of Object.keys(localStorage)) {
      if (key.startsWith(STORAGE_PREFIX)) localStorage.removeItem(key)
    }
  } catch {
    // Nothing to forget.
  }
  listeners.forEach((listener) => listener())
}

