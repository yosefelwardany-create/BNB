import type { MouseEvent } from 'react'
import { toggleTheme } from '@/lib/theme'
import { prefersReducedMotion } from '@/lib/interactions'

type ViewTransitionDocument = Document & {
  startViewTransition?: (update: () => void) => { finished: Promise<void> }
}

/**
 * Light or dark, in one press.
 *
 * Where the browser can, the new theme is revealed through a circle of light
 * that widens from the switch itself (a view transition; future/motion.css).
 * Elsewhere, on Calm motion, or for anybody who asked for less motion, the
 * theme simply changes.
 */
export function switchTheme(event?: MouseEvent<HTMLElement>) {
  const doc = document as ViewTransitionDocument
  const root = document.documentElement
  const calm = root.dataset.motion === 'calm'

  if (typeof doc.startViewTransition !== 'function' || calm || prefersReducedMotion()) {
    toggleTheme()
    return
  }

  const rect = event?.currentTarget.getBoundingClientRect()
  const x = rect === undefined ? window.innerWidth - 40 : rect.left + rect.width / 2
  const y = rect === undefined ? 32 : rect.top + rect.height / 2
  // Far enough to reach the furthest corner of the window from the switch.
  const radius = Math.hypot(Math.max(x, window.innerWidth - x), Math.max(y, window.innerHeight - y))

  root.style.setProperty('--reveal-x', `${x}px`)
  root.style.setProperty('--reveal-y', `${y}px`)
  root.style.setProperty('--reveal-r', `${Math.ceil(radius)}px`)
  root.dataset.themeSwitching = 'true'

  const transition = doc.startViewTransition(() => toggleTheme())
  void transition.finished.finally(() => {
    delete root.dataset.themeSwitching
  })
}
