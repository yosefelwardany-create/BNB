import { currentAuth } from '@/api/client'

/*
 * What a page load needs before the session has loaded: the account, its time
 * zone, what this person may see and which page is their homepage, as the last
 * session said. Only used when the account selected now is the one it
 * describes; the session check that runs alongside still decides what is drawn.
 */
const HINT_KEY = 'habitat.session-hint'

export interface SessionHint {
  organizationId: string
  timezone: string
  /** Null for somebody who may see everything. */
  permissions: string[] | null
  /** Whether "/" is Habitat Home rather than the dashboard. */
  home?: boolean
}

export function writeHint(hint: SessionHint | null): void {
  try {
    if (hint === null) localStorage.removeItem(HINT_KEY)
    else localStorage.setItem(HINT_KEY, JSON.stringify(hint))
  } catch {
    // A head start, nothing more.
  }
}

/** The last session's answers, when it was about the account selected now. */
export function readHint(): SessionHint | null {
  try {
    const auth = currentAuth()
    const raw = localStorage.getItem(HINT_KEY)
    if (raw === null || !auth?.token || auth.organizationId === null) return null

    const hint = JSON.parse(raw) as SessionHint
    return hint.organizationId === auth.organizationId ? hint : null
  } catch {
    return null
  }
}
