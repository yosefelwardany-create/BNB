import { useSyncExternalStore } from 'react'

/**
 * Two things decoration has to listen to, as hooks that follow changes live.
 *
 * Whether the person has asked their system for less motion (it can be
 * switched while the app is open), and whether this tab is out of sight,
 * when nothing decorative should be moving at all.
 */

const REDUCED_MOTION = '(prefers-reduced-motion: reduce)'

function reducedMotionQuery(): MediaQueryList | null {
  if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return null
  return window.matchMedia(REDUCED_MOTION)
}

function subscribeReducedMotion(listener: () => void) {
  const query = reducedMotionQuery()
  query?.addEventListener('change', listener)
  return () => query?.removeEventListener('change', listener)
}

/** True when the system asks for less motion. */
export function useReducedMotion(): boolean {
  return useSyncExternalStore(
    subscribeReducedMotion,
    () => reducedMotionQuery()?.matches ?? false,
    () => false,
  )
}

function subscribeVisibility(listener: () => void) {
  document.addEventListener('visibilitychange', listener)
  return () => document.removeEventListener('visibilitychange', listener)
}

/** True while this tab is hidden (another tab in front, the window minimised). */
export function useDocumentHidden(): boolean {
  return useSyncExternalStore(
    subscribeVisibility,
    () => document.hidden,
    () => false,
  )
}
