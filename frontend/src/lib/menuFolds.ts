import { useSyncExternalStore } from 'react'

/**
 * Whether the menu on the left folds away to its icons on Home (Settings >
 * Display).
 *
 * On, the default: Home opens with the menu folded, and pointing at the icons
 * brings the whole menu out. Off: the menu stays open on Home too. Every other
 * page has its own Collapse button, which this does not touch.
 *
 * Kept in this browser, like the theme and the motion level: a laptop and a
 * wide monitor can differ.
 */

const STORAGE_KEY = 'habitat.menu'

const listeners = new Set<() => void>()

function read(): boolean {
  try {
    return localStorage.getItem(STORAGE_KEY) !== 'open'
  } catch {
    return true
  }
}

let folds = read()

export function setMenuFolds(next: boolean) {
  folds = next
  try {
    if (next) localStorage.removeItem(STORAGE_KEY)
    else localStorage.setItem(STORAGE_KEY, 'open')
  } catch {
    // Not remembered, but still applied for this visit.
  }
  for (const listener of listeners) listener()
}

function subscribe(listener: () => void) {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

export function useMenuFolds(): boolean {
  return useSyncExternalStore(subscribe, () => folds, () => true)
}
