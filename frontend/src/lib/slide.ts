import { useLayoutEffect, useRef } from 'react'
import { prefersReducedMotion } from '@/lib/interactions'

/**
 * A highlight that glides from the option it left to the one it lands on: the
 * active nav pill, a segmented control's thumb, the command palette's row.
 *
 * This used to be framer-motion's shared layout animation, which put 133 KB of
 * animation library in front of every screen for three sliding rectangles.
 * The same effect is a few lines with the Web Animations API: when the
 * highlight unmounts from one option its position is noted, and when it mounts
 * in the next one it starts from there and slides home (the "FLIP" technique).
 *
 * The note is only honoured for a moment, so a highlight mounting much later
 * (the same control on a screen opened again) appears in place instead of
 * flying in from wherever the last one was. Nothing moves for anybody who has
 * asked their system for less motion.
 */

const SETTLE_MS = 100
const DURATION_MS = 280
const EASING = 'cubic-bezier(0.22, 1, 0.36, 1)'

const departed = new Map<string, { rect: DOMRect; at: number }>()

export function useSlideBetween<T extends HTMLElement>(id: string) {
  const ref = useRef<T>(null)

  useLayoutEffect(() => {
    const element = ref.current
    if (element === null) return

    const from = departed.get(id)
    departed.delete(id)

    if (
      from !== undefined &&
      performance.now() - from.at < SETTLE_MS &&
      typeof element.animate === 'function' &&
      !prefersReducedMotion()
    ) {
      const to = element.getBoundingClientRect()
      const dx = from.rect.left - to.left
      const dy = from.rect.top - to.top

      if (to.width > 0 && to.height > 0 && (Math.abs(dx) > 0.5 || Math.abs(dy) > 0.5)) {
        const scaleX = from.rect.width / to.width
        const scaleY = from.rect.height / to.height

        element.animate(
          [
            { transformOrigin: '0 0', transform: `translate(${dx}px, ${dy}px) scale(${scaleX}, ${scaleY})` },
            { transformOrigin: '0 0', transform: 'none' },
          ],
          { duration: DURATION_MS, easing: EASING },
        )
      }
    }

    // Runs while the element is still in the document, before the next
    // highlight's effect: the hand-over is within one commit.
    return () => {
      departed.set(id, { rect: element.getBoundingClientRect(), at: performance.now() })
    }
  }, [id])

  return ref
}
