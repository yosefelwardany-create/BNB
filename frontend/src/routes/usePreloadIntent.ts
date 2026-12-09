import { useEffect, useRef } from 'react'

/** How long the pointer rests on a link before its data is asked for too. */
const DATA_INTENT_MS = 90

/**
 * Handlers that get a link's screen ready before it is clicked.
 *
 * The code is fetched the moment the pointer arrives: it is a static file and
 * cached for good. The screen's first request waits until the pointer has
 * rested a moment, because sweeping across the sidebar must not send a burst
 * of slow requests nobody wanted. Focus and a press are definite enough to do
 * both at once.
 */
export function usePreloadIntent(preload: ((withData: boolean) => void) | undefined) {
  const timer = useRef<number | undefined>(undefined)

  useEffect(() => () => window.clearTimeout(timer.current), [])

  if (preload === undefined) return {}

  return {
    onPointerEnter: () => {
      preload(false)
      window.clearTimeout(timer.current)
      timer.current = window.setTimeout(() => preload(true), DATA_INTENT_MS)
    },
    onPointerLeave: () => window.clearTimeout(timer.current),
    onFocus: () => preload(true),
    onPointerDown: () => preload(true),
  }
}
