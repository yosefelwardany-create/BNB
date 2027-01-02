import type { CSSProperties } from 'react'

/** Points along the sweep of colour across the screen. */
const POINTS = 13

/** How far two colours fade towards white where they meet, in percent: halfway between yellow and blue is mud. */
const FADE = 42

/**
 * The colours of whoever is being spoken to, as one soft sweep.
 *
 * The sweep ends on the colour it began with, so every side of the screen has
 * some of each, and each colour melts into the next instead of meeting it at a
 * line. One agent is that colour alone; nobody chosen is no colour at all.
 */
export function auraOf(colours: string[]): CSSProperties {
  return Object.fromEntries(
    Array.from({ length: POINTS }, (_, point) => [`--aura-${point + 1}`, colourAt(colours, point / (POINTS - 1))]),
  )
}

function colourAt(colours: string[], along: number): string {
  const [first = 'transparent'] = colours
  if (colours.length < 2) return first

  const at = along * colours.length
  const from = colours[Math.floor(at) % colours.length] ?? first
  const to = colours[(Math.floor(at) + 1) % colours.length] ?? first
  const way = at % 1
  if (way < 0.01) return from

  const fade = Math.round(FADE * (1 - Math.abs(2 * way - 1)))

  return `color-mix(in oklab, color-mix(in oklab, ${from}, ${to} ${Math.round(way * 100)}%), #fff ${fade}%)`
}
