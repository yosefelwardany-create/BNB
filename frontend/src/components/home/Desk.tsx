import { useId, type CSSProperties } from 'react'
import type { HomeActivity, HomeAgent } from '@/api/home'
import { accentOf, outlineOf, type Outline } from '@/components/home/people'
import { BotAvatarGlyph } from '@/components/BotAvatarGlyph'
import { hasBotAvatar } from '@/lib/botAvatars'

/**
 * One agent at its desk, drawn as a single scene: a small lit alcove, the lamp
 * in the agent's own colour, the agent, its screen, and a framed photo of the
 * property on the wall.
 *
 * What the agent is doing is drawn only from its state. Hands move, a page is
 * read and a photo is held up only for somebody who is working right now; on,
 * drafting, paused, disconnected and unknown each sit still in a light of
 * their own. The caller says the state in words beside it.
 */
export function Desk({ agent, size = 104 }: { agent: HomeAgent; size?: number }) {
  const id = useId()
  const pose = poseOf(agent)
  const lit = LAMP[agent.state]
  const style = { '--desk-accent': accentOf(agent), '--desk-lamp': lit } as CSSProperties

  return (
    <svg
      className={`desk desk--${agent.state}${pose === null ? '' : ` desk--working desk--${pose}`}`}
      style={style}
      width={size}
      height={(size * 100) / 120}
      viewBox="0 0 120 100"
      aria-hidden="true"
      focusable="false"
    >
      <defs>
        <linearGradient id={`${id}-wall`} x1="0" y1="0" x2="0" y2="1">
          <stop offset="0" className="desk__wall-top" />
          <stop offset="1" className="desk__wall-foot" />
        </linearGradient>
        <radialGradient id={`${id}-glow`} cx="0.5" cy="0.5" r="0.5">
          <stop offset="0" className="desk__glow-heart" />
          <stop offset="1" className="desk__glow-rim" />
        </radialGradient>
        <linearGradient id={`${id}-beam`} x1="0.25" y1="0" x2="0.6" y2="1">
          <stop offset="0" className="desk__beam-near" />
          <stop offset="1" className="desk__beam-far" />
        </linearGradient>
        <clipPath id={`${id}-room`}>
          <path d={ALCOVE} />
        </clipPath>
        <clipPath id={`${id}-photo`}>
          <rect x="74" y="17" width="25" height="18" rx="1.2" />
        </clipPath>
        <clipPath id={`${id}-face`}>
          <circle cx="58" cy="43" r="13" />
        </clipPath>
      </defs>

      {/* The alcove, and the lamp's light on its wall. */}
      <path d={ALCOVE} fill={`url(#${id}-wall)`} />
      <g clipPath={`url(#${id}-room)`}>
        <g className="desk__light">
          <circle cx="38" cy="44" r="46" fill={`url(#${id}-glow)`} />
          <path d="M30 32 L18 76 L72 76 L42 30 Z" fill={`url(#${id}-beam)`} />
        </g>
      </g>
      <path d={ALCOVE} className="desk__rim" />

      {/* The property, framed on the wall. */}
      <g className="desk__frame">
        <rect x="72" y="15" width="29" height="22" rx="2" className="desk__frame-wood" />
        {agent.photo_url !== null ? (
          <image
            href={agent.photo_url}
            x="74"
            y="17"
            width="25"
            height="18"
            preserveAspectRatio="xMidYMid slice"
            clipPath={`url(#${id}-photo)`}
          />
        ) : (
          <g className="desk__frame-blank">
            <rect x="74" y="17" width="25" height="18" rx="1.2" />
            <path d="M80 31 V25.5 L86.5 21 L93 25.5 V31 Z" />
          </g>
        )}
      </g>

      {/* The agent: shoulders, then a face people already know. */}
      <g className="desk__agent">
        <path d="M37 78 C37 62 46 56 58 56 C70 56 79 62 79 78 Z" className="desk__body" />
        <path d="M37 78 C37 62 46 56 58 56" className="desk__body-edge" />
        <g className="desk__head">
          <Topper outline={outlineOf(agent)} />
          <circle cx="58" cy="43" r="14.4" className="desk__head-ring" />
          {hasBotAvatar(agent.avatar) ? (
            <g transform="translate(45 30)">
              <BotAvatarGlyph avatar={agent.avatar} size={26} />
            </g>
          ) : agent.avatar_url !== null ? (
            <image
              href={agent.avatar_url}
              x="45"
              y="30"
              width="26"
              height="26"
              preserveAspectRatio="xMidYMid slice"
              clipPath={`url(#${id}-face)`}
            />
          ) : (
            <>
              <circle cx="58" cy="43" r="13" className="desk__face" />
              <text x="58" y="47.6" textAnchor="middle" className="desk__initial">
                {agent.initial}
              </text>
            </>
          )}
        </g>
        {agent.state === 'needs_you' && (
          <g className="desk__hand">
            <path d="M76 70 C84 66 86 58 86 50" />
            <circle cx="86" cy="47" r="4" />
          </g>
        )}
      </g>

      <Work pose={pose} state={agent.state} />

      {/* The desk, wider than its alcove so it stands in front of it. */}
      <rect x="6" y="78" width="108" height="5.5" rx="2.4" className="desk__top" />
      <path d="M8 79.2 H112" className="desk__top-light" />
      <path d="M16 83.5 L13 97 M104 83.5 L107 97" className="desk__legs" />

      {/* The lamp. */}
      <g className="desk__lamp">
        <path d="M20 78 L16 55 L30 36" />
        <rect x="14" y="75.6" width="13" height="2.6" rx="1.3" className="desk__lamp-foot" />
        <path d="M24 37 L37 26 L44 35 L29 42 Z" className="desk__shade" />
        <ellipse cx="36.4" cy="38.6" rx="6.6" ry="2" transform="rotate(-25 36.4 38.6)" className="desk__bulb" />
      </g>
    </svg>
  )
}

/** What sits behind and above the face, so no two desks read alike from afar. */
function Topper({ outline }: { outline: Outline }) {
  return (
    <g className="desk__topper">
      {outline === 'antenna' && (
        <>
          <path d="M58 30 V20" className="desk__topper-line" />
          <circle cx="58" cy="18.4" r="3.2" />
        </>
      )}
      {outline === 'headphones' && (
        <>
          <path d="M42.4 44 C40 22 76 22 73.6 44" className="desk__topper-line" />
          <rect x="39.6" y="38" width="6" height="12" rx="3" />
          <rect x="70.4" y="38" width="6" height="12" rx="3" />
        </>
      )}
      {outline === 'cap' && <path d="M43 36 C43 20 73 20 73 36 L84 37.4 C86 37.8 85.6 40.4 83.6 40.4 H43 Z" />}
      {outline === 'bun' && <circle cx="58" cy="25.4" r="6.6" />}
      {outline === 'beret' && <path d="M41 35 C38 22 62 18 74 27 C80 31.6 78 37 74 36.4 L42.6 37.4 Z" />}
      {outline === 'ears' && <path d="M44 38 L44.6 22 L56 30.4 Z M72 38 L71.4 22 L60 30.4 Z" />}
    </g>
  )
}

/** An arched alcove, like a lit window. */
const ALCOVE = 'M14 80 V46 C14 20 33 6 60 6 C87 6 106 20 106 46 V80 Z'

/** How much of the lamp is on. Off means off: nobody is at work there. */
const LAMP: Record<HomeAgent['state'], number> = {
  working: 1,
  needs_you: 0.95,
  on: 0.62,
  drafting_only: 0.4,
  paused: 0,
  disconnected: 0,
  unknown: 0.12,
}

type Pose = 'typing' | 'reading' | 'photo' | 'thinking'

const POSES: Record<HomeActivity, Pose> = {
  typing: 'typing',
  reading: 'reading',
  learning: 'reading',
  reviewing_photo: 'photo',
  thinking: 'thinking',
}

function poseOf(agent: HomeAgent): Pose | null {
  if (agent.state !== 'working') return null

  // Working on something the record does not name: at the desk, thinking.
  return agent.activity === null ? 'thinking' : POSES[agent.activity]
}

/** What is on the desk in front of the agent. */
function Work({ pose, state }: { pose: Pose | null; state: HomeAgent['state'] }) {
  if (pose === 'reading') {
    return (
      <g className="desk__page">
        <path d="M46 66 L58 69 L70 66 V78 L58 81 L46 78 Z" className="desk__paper" />
        <path d="M49.5 69.6 L55.5 71 M49.5 72.8 L55.5 74.2 M60.5 71 L66.5 69.6 M60.5 74.2 L66.5 72.8" className="desk__ink" />
      </g>
    )
  }

  if (pose === 'photo') {
    return (
      <g className="desk__print">
        <rect x="47" y="59" width="22" height="18" rx="1.4" className="desk__paper" />
        <rect x="49" y="61" width="18" height="11.6" className="desk__print-sky" />
        <path d="M49 72.6 L54.6 66.4 L58.6 70 L62 67.4 L67 72.6 Z" className="desk__print-hill" />
      </g>
    )
  }

  return (
    <g className="desk__monitor">
      <rect x="76" y="53" width="27" height="19" rx="2" className="desk__screen-case" />
      <rect x="78" y="55" width="23" height="15" rx="1" className="desk__screen" />
      <path d="M89.5 72 V78 M84 78 H95" className="desk__screen-foot" />
      {pose === 'typing' && (
        <>
          <path d="M80.5 58.6 H95 M80.5 62 H98 M80.5 65.4 H90" className="desk__lines" />
          <g className="desk__typing">
            <ellipse cx="50" cy="76.4" rx="4.2" ry="2.6" className="desk__palm desk__palm--left" />
            <ellipse cx="66" cy="76.4" rx="4.2" ry="2.6" className="desk__palm desk__palm--right" />
          </g>
        </>
      )}
      {pose === 'thinking' && (
        <g className="desk__dots">
          <circle cx="85" cy="62.6" r="1.6" />
          <circle cx="89.5" cy="62.6" r="1.6" />
          <circle cx="94" cy="62.6" r="1.6" />
        </g>
      )}
      {state === 'on' && <path d="M80.5 58.6 H88" className="desk__lines" />}
      {state === 'needs_you' && <path d="M89.5 57.6 V63.6 M89.5 66.4 V67" className="desk__call" />}
      {state === 'unknown' && (
        <text x="89.5" y="66.6" textAnchor="middle" className="desk__question">
          ?
        </text>
      )}
      {state === 'disconnected' && <path d="M84 58 L95 67 M95 58 L84 67" className="desk__cut" />}
      {state === 'drafting_only' && (
        <g className="desk__drafts">
          <rect x="44" y="73.4" width="18" height="2" rx="0.6" className="desk__paper" />
          <rect x="45" y="71" width="18" height="2" rx="0.6" className="desk__paper" />
          <path d="M64 77 L71 70.4" className="desk__pencil" />
        </g>
      )}
      {state === 'disconnected' && <path d="M103 78 C110 78 108 90 114 90" className="desk__cable" />}
    </g>
  )
}
