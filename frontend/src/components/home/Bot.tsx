import type { CSSProperties } from 'react'
import type { HomeAgent } from '@/api/home'
import { MARK_ANTENNA, MARK_BODY, MARK_EARS, MARK_EYES, MARK_VIEWBOX } from '@/components/brandArt'
import { accentOf, lightOf } from '@/components/home/people'

/**
 * One agent: the robot from the logo, in the agent's own colour.
 *
 * It glows in that colour while all is well, in orange for something to look
 * at and in red for something urgent. Switched off, its eyes are shut; not
 * known, they are dim; at work on something real, they look about. The caller
 * says the same in words beside it.
 */
export function Bot({
  agent,
  size = 64,
  still = false,
}: {
  agent: Pick<HomeAgent, 'color' | 'state' | 'says'>
  size?: number
  /** Without its light, where it only says who something is from. */
  still?: boolean
}) {
  const light = lightOf(agent)

  return (
    <span
      className={`bot bot--${light}${agent.state === 'working' ? ' bot--working' : ''}${still ? ' bot--still' : ''}`}
      style={{ '--agent': accentOf(agent), '--bot': `${size}px` } as CSSProperties}
      aria-hidden="true"
    >
      <svg viewBox={MARK_VIEWBOX} focusable="false">
        <rect className="bot__visor" x="18" y="42" width="60" height="38" rx="14" />
        <path className="bot__body" fillRule="evenodd" d={MARK_BODY} />
        <path className="bot__trim" d={MARK_EARS} />
        <path className="bot__trim" d={MARK_ANTENNA} />
        {agent.state === 'paused' ? (
          <path className="bot__shut" d="M34 62h9M53 62h9" />
        ) : (
          <path className="bot__eyes" d={MARK_EYES} />
        )}
      </svg>
    </span>
  )
}
