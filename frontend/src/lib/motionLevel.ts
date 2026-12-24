import { useSyncExternalStore } from 'react'
import { useDocumentHidden, useReducedMotion } from '@/lib/motionPreference'

/**
 * How much the interface moves on this device: everything, or only what says
 * something.
 *
 * "Full" is the default: the aurora drifts behind the workspace, a soft light
 * follows the pointer, panels materialise as they arrive and the theme changes
 * with a sweep of light. "Calm" keeps every transition that tells you
 * something happened (a dialog opening, a toast, a pill gliding to the link you
 * chose) and stills what is only atmosphere. A system that asks for less motion
 * stills everything, whatever this says.
 *
 * Kept in this browser, like the theme: a phone and a laptop can differ, and
 * there is nothing to save. Applied as `data-motion` on the root so the
 * stylesheet can follow it without any component knowing.
 */

export type MotionLevel = 'full' | 'calm'

const STORAGE_KEY = 'habitat.motion'

let level: MotionLevel = 'full'
const listeners = new Set<() => void>()

function read(): MotionLevel {
  try {
    return localStorage.getItem(STORAGE_KEY) === 'calm' ? 'calm' : 'full'
  } catch {
    return 'full'
  }
}

function apply() {
  document.documentElement.dataset.motion = level
  for (const listener of listeners) listener()
}

/** Called once at start-up, with the theme, so nothing moves that should not. */
export function initMotionLevel() {
  level = read()
  apply()
}

export function setMotionLevel(next: MotionLevel) {
  level = next
  try {
    if (next === 'full') localStorage.removeItem(STORAGE_KEY)
    else localStorage.setItem(STORAGE_KEY, next)
  } catch {
    // Not remembered, but still applied for this visit.
  }
  apply()
}

function subscribe(listener: () => void) {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

export function useMotionLevel(): MotionLevel {
  return useSyncExternalStore(subscribe, () => level, (): MotionLevel => 'full')
}

/**
 * Whether atmosphere may move right now: the level is Full, the system has not
 * asked for less motion, and the tab is in front.
 */
export function useLively(): boolean {
  const current = useMotionLevel()
  const reduced = useReducedMotion()
  const hidden = useDocumentHidden()

  return current === 'full' && !reduced && !hidden
}
