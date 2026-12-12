import { useSyncExternalStore } from 'react'
import type { UnfilledVariable } from '@/api/snippets'

/**
 * Variables in a reply: `{{ name }}`, `{{ group.name }}`, an optional
 * `| modifier` — the same pattern the server fills. One still written in a
 * reply was not filled in, and the reply is not sent as it is.
 */
export const PLACEHOLDER = /\{\{\s*([a-z_]+(?:\.[a-z_]+)?)\s*(?:\|\s*[a-z_]+\s*)?\}\}/gi

/** The placeholders still written in a text, in order, once each. */
export function placeholdersIn(text: string): string[] {
  const names: string[] = []
  for (const match of text.matchAll(PLACEHOLDER)) {
    const name = (match[1] ?? '').toLowerCase()
    if (name !== '' && !names.includes(name)) names.push(name)
  }
  return names
}

/** Whether a reply still has a `{{ … }}` in it: not one to send as it is. */
export function hasUnfilledPlaceholders(text: string): boolean {
  return placeholdersIn(text).length > 0
}

// Why each was left unfilled, per conversation. The snippet picker learns the
// reasons from the server; the list under the reply shows them. Kept outside
// React so the two can sit apart in the composer.

const reasons = new Map<string, Record<string, string>>()
const listeners = new Set<() => void>()
const NONE: Record<string, string> = {}

export function rememberUnfilled(conversationId: string, unfilled: UnfilledVariable[]) {
  const known = { ...(reasons.get(conversationId) ?? {}) }
  for (const entry of unfilled) known[entry.name] = entry.reason
  reasons.set(conversationId, known)
  listeners.forEach((listener) => listener())
}

function subscribe(listener: () => void) {
  listeners.add(listener)
  return () => {
    listeners.delete(listener)
  }
}

export function useUnfilledReasons(conversationId: string): Record<string, string> {
  return useSyncExternalStore(
    subscribe,
    () => reasons.get(conversationId) ?? NONE,
    () => NONE,
  )
}

/** For tests: forget every remembered reason. */
export function forgetUnfilledReasons() {
  reasons.clear()
  listeners.forEach((listener) => listener())
}
