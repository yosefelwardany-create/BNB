import type { KeyboardEvent } from 'react'

/**
 * The web the desks hang on, as geometry: threads out from an open centre and
 * the strands between them, in a square that the page stretches to its shape.
 */

/** The web's own square runs from -100 to 100. */
export const WEB = 100

/** Where the open centre ends and the threads begin. */
const HOLLOW = 34

const point = (angle: number, radius: number): string =>
  `${(Math.cos(angle) * radius).toFixed(2)} ${(Math.sin(angle) * radius).toFixed(2)}`

/** An even turn for each desk, starting at the upper left so none begins under the brief. */
export function seatAngles(count: number): number[] {
  const offset = -Math.PI / 2 - Math.PI / Math.max(3, count)

  return Array.from({ length: count }, (_, index) => offset + (index * 2 * Math.PI) / Math.max(1, count))
}

/** One path for every thread, so the web is one shape to draw. */
export function webPath(count: number): { threads: string; strands: string } {
  // A web with one or two agents is still a web: the spare threads stay bare.
  const spokes = Math.max(7, count)
  const angles =
    count >= 7
      ? seatAngles(count)
      : Array.from({ length: spokes }, (_, index) => (seatAngles(count)[0] ?? 0) + (index * 2 * Math.PI) / spokes)

  const threads = angles.map((angle) => `M${point(angle, HOLLOW)} L${point(angle, WEB)}`).join(' ')

  // Each strand sags towards the centre, as a real one does.
  const strands = [48, 62, 77, 91]
    .map((radius) =>
      angles
        .map((angle, index) => {
          const next = angles[(index + 1) % angles.length] ?? angle
          const far = next > angle ? next : next + 2 * Math.PI
          const middle = (angle + far) / 2

          return `${index === 0 ? `M${point(angle, radius)}` : ''} Q${point(middle, radius * (1 - 0.9 / spokes))} ${point(far, radius)}`
        })
        .join(''),
    )
    .join(' ')

  return { threads, strands }
}

/**
 * One tab stop for a whole set of desks, with the arrows, Home and End moving
 * between them: a dozen desks must not stand between the keyboard and the
 * composer.
 */
export function moveBetweenDesks(event: KeyboardEvent<HTMLElement>): void {
  const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[event.key]
  if (step === undefined && event.key !== 'Home' && event.key !== 'End') return

  const desks = [...event.currentTarget.querySelectorAll<HTMLElement>('.home-desk')]
  const at = desks.indexOf(document.activeElement as HTMLElement)
  if (at < 0) return

  event.preventDefault()
  const next = event.key === 'Home' ? 0 : event.key === 'End' ? desks.length - 1 : (at + (step ?? 0) + desks.length) % desks.length
  desks[next]?.focus()
}
