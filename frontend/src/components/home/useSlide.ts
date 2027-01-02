import { useLayoutEffect, useRef, type RefObject } from 'react'

const SLIDE: KeyframeAnimationOptions = { duration: 520, easing: 'cubic-bezier(0.22, 1, 0.36, 1)' }

/**
 * Lets an element slide to its new place when the layout moves it, instead of
 * jumping there. The element itself stays the same one, so whoever is typing
 * in it goes on typing.
 */
export function useSlide(element: RefObject<HTMLElement | null>, place: string, lively: boolean): void {
  const last = useRef<{ place: string; top: number } | null>(null)

  useLayoutEffect(() => {
    const moving = element.current
    if (moving === null) return

    const top = moving.getBoundingClientRect().top
    const from = last.current
    last.current = { place, top }
    if (from === null || from.place === place || !lively || Math.abs(from.top - top) < 2) return

    moving.animate?.([{ transform: `translateY(${from.top - top}px)` }, { transform: 'none' }], SLIDE)
  })
}
