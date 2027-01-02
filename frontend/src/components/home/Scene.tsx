import { useEffect, useMemo, useRef, useState, type CSSProperties, type RefObject } from 'react'
import type { HomeAgent } from '@/api/home'
import { DeskButton, type DeskActions } from '@/components/home/DeskButton'
import { moveBetweenDesks, seatAngles, WEB, webPath } from '@/components/home/web'

/** One slow turn of the web. */
const TURN_MS = 260_000

/**
 * The room before anybody has spoken: desks hung on a web of light round an
 * open centre, turning slowly when nothing asks for stillness.
 *
 * The web is a circle stretched to the page's shape. Each desk is turned back
 * and unstretched by exactly as much, so the desks travel and never lean.
 * Only transforms move, and they run off the main thread.
 */
export function Scene({
  agents,
  width,
  height,
  turning,
  away,
  actions,
}: {
  agents: HomeAgent[]
  width: number
  height: number
  turning: boolean
  /** Desks that have come forward with something to say: their place is kept. */
  away: string[]
  actions: DeskActions
}) {
  const root = useRef<HTMLDivElement>(null)
  const [stop, setStop] = useState<string | null>(null)
  const size = height < 640 || width < 860 ? 84 : 104
  const ry = Math.max(150, height / 2 - size * 0.62)
  const rx = Math.max(ry, width / 2 - size * 0.66)
  const { threads, strands } = useMemo(() => webPath(agents.length), [agents.length])
  const angles = seatAngles(agents.length)
  const here = agents.filter((agent) => !away.includes(agent.property_id))
  const tabStop = here.some((agent) => agent.property_id === stop) ? stop : (here[0]?.property_id ?? null)

  useTurning(root, turning, agents.map((agent) => `${agent.property_id}${away.includes(agent.property_id) ? '-' : ''}`).join())

  const style = { '--web-stretch': (rx / ry).toFixed(4), '--web-size': `${Math.round(ry * 2)}px` } as CSSProperties

  return (
    <div className={`home-web${turning ? ' is-turning' : ''}`} ref={root} style={style}>
      <div className="home-web__stretch">
        <div className="home-web__ring" data-turn="1">
          <svg className="home-web__threads" viewBox={`${-WEB} ${-WEB} ${WEB * 2} ${WEB * 2}`} aria-hidden="true">
            <path d={strands} className="home-web__strands" />
            <path d={threads} className="home-web__spokes" />
          </svg>
          <div
            role="group"
            aria-label="Agents at their desks"
            className="home-web__seats"
            onKeyDown={moveBetweenDesks}
            onFocus={(event) => {
              const desk = (event.target as HTMLElement).closest<HTMLElement>('[data-property]')
              if (desk?.dataset.property !== undefined) setStop(desk.dataset.property)
            }}
          >
            {agents.map((agent, index) => {
              const angle = angles[index] ?? 0
              const seat = { '--seat-x': `${Math.cos(angle) * ry}px`, '--seat-y': `${Math.sin(angle) * ry}px`, '--seat-order': index } as CSSProperties

              return (
                <div key={agent.property_id} className="home-web__seat" style={seat}>
                  <div className="home-web__upright" data-turn="-1">
                    <div className="home-web__unstretch">
                      {away.includes(agent.property_id) ? (
                        <span className="home-web__knot" aria-hidden="true" />
                      ) : (
                        <DeskButton
                          agent={agent}
                          size={size}
                          tabIndex={agent.property_id === tabStop ? 0 : -1}
                          actions={actions}
                        />
                      )}
                    </div>
                  </div>
                </div>
              )
            })}
          </div>
        </div>
      </div>
    </div>
  )
}

/**
 * Turn the ring one way and every desk on it the other, in step.
 *
 * A desk that joins later starts where the ring already is, and a pause keeps
 * the angle, so nothing ever jumps back to the start.
 */
function useTurning(root: RefObject<HTMLDivElement | null>, turning: boolean, seats: string) {
  const running = useRef(new Map<Element, Animation>())

  useEffect(() => {
    const parts = [...(root.current?.querySelectorAll('[data-turn]') ?? [])]
    const animations = running.current
    const ring = parts[0]
    // Nothing has ever moved and nothing should: leave the still web alone.
    if (ring === undefined || typeof ring.animate !== 'function' || (!turning && animations.size === 0)) return

    const at = animations.get(ring)?.currentTime ?? 0
    for (const element of [...animations.keys()]) if (!parts.includes(element)) animations.delete(element)

    for (const part of parts) {
      const way = part.getAttribute('data-turn') === '1' ? 1 : -1
      const animation =
        animations.get(part) ??
        part.animate([{ transform: 'rotate(0deg)' }, { transform: `rotate(${way * 360}deg)` }], {
          duration: TURN_MS,
          iterations: Infinity,
        })

      animations.set(part, animation)
      animation.currentTime = at
      if (turning) animation.play()
      else animation.pause()
    }
  }, [root, turning, seats])
}
