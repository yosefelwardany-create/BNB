import { useLayoutEffect, type CSSProperties } from 'react'
import { useDocumentHidden, useReducedMotion } from '@/lib/motionPreference'
import { useTheme } from '@/lib/theme'

/**
 * A quiet living backdrop behind the workspace: a few leaves and motes of
 * light drifting through a sunlit, green-tinted morning in the light theme;
 * fireflies blinking above a line of trees at night in the dark one.
 *
 * Built to cost next to nothing. Pure CSS: a dozen or so small elements, each
 * on its own compositor layer with one animation of transform and opacity
 * only, so the browser never lays out or repaints anything for it once it is
 * drawn. Nothing large moves: the sunlight and the trees are painted once.
 * It sits under the whole shell (behind the sidebar, the cards and the
 * text), takes no pointer events and is faint enough that nothing written
 * over it reads any differently. It keeps clear of the top bar, whose
 * frosted glass would otherwise have to be redrawn as things moved behind it.
 *
 * It stops while the tab is hidden, holds perfectly still for anybody who has
 * asked their system for less motion, follows the light and dark theme as it
 * changes, and is not drawn at all when the person has switched it off in
 * Settings > Display.
 */
export function AmbientBackground() {
  const { theme } = useTheme()
  const still = useReducedMotion()
  const hidden = useDocumentHidden()

  // The page's own background moves to this layer while it is drawn; the
  // body's would otherwise be painted over it.
  useLayoutEffect(() => {
    const root = document.documentElement
    root.classList.add('ambient-on')
    return () => root.classList.remove('ambient-on')
  }, [])

  const classes = ['ambient', `ambient--${theme}`]
  if (still) classes.push('ambient--still')

  return (
    <div className={classes.join(' ')} data-paused={hidden ? 'true' : undefined} aria-hidden="true">
      <div className="ambient__field">
        {theme === 'dark' ? <Night /> : <Day />}
      </div>
    </div>
  )
}

type Placed = CSSProperties & Record<`--${string}`, string>

/** Where each thing starts, how big it is and how long its slow loop takes. */
function place(x: number, y: number, size: number, seconds: number, delay: number): Placed {
  return {
    left: `${x}%`,
    top: `${y}%`,
    '--size': `${size}px`,
    '--loop': `${seconds}s`,
    '--delay': `${-delay}s`,
  }
}

// Fixed positions rather than random ones: the same calm scene each visit,
// and nothing for a test or a screenshot to be surprised by.
const LEAVES = [
  place(8, 12, 34, 46, 3),
  place(26, 64, 26, 52, 17),
  place(44, 22, 40, 58, 31),
  place(63, 74, 30, 49, 9),
  place(78, 34, 44, 61, 24),
  place(91, 60, 28, 55, 40),
  place(55, 46, 22, 64, 12),
]

const MOTES = [
  place(18, 34, 5, 19, 4),
  place(33, 70, 4, 23, 12),
  place(52, 30, 5, 21, 7),
  place(68, 58, 4, 25, 16),
  place(84, 40, 5, 20, 2),
  place(42, 88, 4, 24, 10),
]

const FIREFLIES = [
  place(6, 58, 4, 21, 2),
  place(14, 30, 3, 26, 9),
  place(22, 72, 4, 23, 15),
  place(31, 44, 3, 28, 5),
  place(39, 80, 4, 24, 19),
  place(47, 26, 3, 30, 11),
  place(56, 64, 4, 22, 7),
  place(63, 38, 3, 27, 22),
  place(71, 76, 4, 25, 3),
  place(79, 50, 3, 29, 17),
  place(86, 28, 4, 23, 13),
  place(93, 68, 3, 26, 25),
]

function Day() {
  return (
    <>
      {MOTES.map((style, index) => (
        <span key={`mote-${index}`} className="ambient__mote" style={style} />
      ))}
      {LEAVES.map((style, index) => (
        <span key={`leaf-${index}`} className={`ambient__leaf ambient__leaf--${(index % 3) + 1}`} style={style} />
      ))}
    </>
  )
}

function Night() {
  return (
    <>
      {FIREFLIES.map((style, index) => (
        <span key={`firefly-${index}`} className={`ambient__firefly ambient__firefly--${(index % 3) + 1}`} style={style} />
      ))}
      <span className="ambient__trees" />
    </>
  )
}
