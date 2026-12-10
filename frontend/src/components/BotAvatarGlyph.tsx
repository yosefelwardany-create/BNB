import { botFace, type Face } from '@/lib/botAvatars'

/**
 * One face, at whatever size the caller needs.
 *
 * Returns null for a key with no drawing so the caller can fall back rather than
 * render an empty circle, which would read as an agent that is there but broken.
 */
export function BotAvatarGlyph({
  avatar,
  size = 32,
  className,
}: {
  avatar?: string | null
  size?: number
  className?: string
}) {
  const face = botFace(avatar)

  if (face === undefined) return null

  return (
    <svg
      className={className}
      width={size}
      height={size}
      viewBox="0 0 64 64"
      role="presentation"
      aria-hidden="true"
      focusable="false"
    >
      <circle cx="32" cy="32" r="32" fill={face.bg} />
      {device(face)}
    </svg>
  )
}

function device(face: Face) {
  const { fg, bg } = face

  switch (face.device) {
    case 'dots':
      return (
        <g fill={fg}>
          <circle cx="23" cy="28" r="5" />
          <circle cx="41" cy="28" r="5" />
          <rect x="24" y="41" width="16" height="4" rx="2" />
        </g>
      )

    case 'visor':
      return (
        <g>
          <rect x="13" y="23" width="38" height="16" rx="8" fill={fg} />
          <circle cx="25" cy="31" r="3" fill={bg} />
          <circle cx="39" cy="31" r="3" fill={bg} />
        </g>
      )

    case 'cyclops':
      return (
        <g>
          <circle cx="32" cy="29" r="12" fill={fg} />
          <circle cx="32" cy="29" r="5" fill={bg} />
          <rect x="25" y="45" width="14" height="3.5" rx="1.75" fill={fg} />
        </g>
      )

    case 'square':
      return (
        <g fill={fg}>
          <rect x="19" y="22" width="11" height="13" rx="3.5" />
          <rect x="34" y="22" width="11" height="13" rx="3.5" />
          <rect x="24" y="42" width="16" height="4" rx="2" />
        </g>
      )

    case 'arc':
      // Closed, upturned eyes. The friendliest of the set.
      return (
        <g stroke={fg} strokeWidth="4" strokeLinecap="round" fill="none">
          <path d="M17 31 q6 -8 12 0" />
          <path d="M35 31 q6 -8 12 0" />
          <path d="M24 41 q8 7 16 0" />
        </g>
      )

    case 'antenna':
      return (
        <g fill={fg}>
          <rect x="30.5" y="8" width="3" height="9" rx="1.5" />
          <circle cx="32" cy="7" r="4" />
          <circle cx="24" cy="32" r="4.5" />
          <circle cx="40" cy="32" r="4.5" />
          <rect x="25" y="44" width="14" height="3.5" rx="1.75" />
        </g>
      )

    case 'headphones':
      return (
        <g fill={fg}>
          <rect x="6" y="24" width="8" height="17" rx="4" />
          <rect x="50" y="24" width="8" height="17" rx="4" />
          <circle cx="25" cy="30" r="4.5" />
          <circle cx="39" cy="30" r="4.5" />
          <rect x="25" y="42" width="14" height="3.5" rx="1.75" />
        </g>
      )

    case 'oval':
      return (
        <g fill={fg}>
          <ellipse cx="24" cy="30" rx="4.5" ry="8" />
          <ellipse cx="40" cy="30" rx="4.5" ry="8" />
          <rect x="26" y="45" width="12" height="3.5" rx="1.75" />
        </g>
      )

    case 'bolt':
      // No eyes at all — the one silhouette nobody confuses with another.
      return <path d="M36 10 L19 36 h10 l-3 18 L45 28 H35 Z" fill={fg} />

    case 'grid':
      return (
        <g fill={fg}>
          <rect x="18" y="20" width="11" height="11" rx="2.5" />
          <rect x="35" y="20" width="11" height="11" rx="2.5" />
          <rect x="18" y="35" width="11" height="11" rx="2.5" />
          <rect x="35" y="35" width="11" height="11" rx="2.5" />
        </g>
      )

    case 'smile':
      return (
        <g>
          <circle cx="24" cy="27" r="4" fill={fg} />
          <circle cx="40" cy="27" r="4" fill={fg} />
          <path d="M21 38 q11 11 22 0" stroke={fg} strokeWidth="4" strokeLinecap="round" fill="none" />
        </g>
      )

    case 'wink':
      return (
        <g>
          <path d="M19 28 q5 -5 10 0" stroke={fg} strokeWidth="4" strokeLinecap="round" fill="none" />
          <circle cx="40" cy="27" r="4" fill={fg} />
          <path d="M23 40 q9 8 18 0" stroke={fg} strokeWidth="4" strokeLinecap="round" fill="none" />
        </g>
      )

    case 'glasses':
      return (
        <g>
          <g stroke={fg} strokeWidth="3.5" fill="none">
            <circle cx="23" cy="30" r="7" />
            <circle cx="41" cy="30" r="7" />
            <path d="M30 30 h4" strokeLinecap="round" />
          </g>
          <rect x="27" y="44" width="10" height="3" rx="1.5" fill={fg} />
        </g>
      )

    case 'cat':
      return (
        <g fill={fg}>
          <path d="M14 22 L18 8 L28 16 Z" />
          <path d="M50 22 L46 8 L36 16 Z" />
          <ellipse cx="24" cy="32" rx="3.5" ry="5" />
          <ellipse cx="40" cy="32" rx="3.5" ry="5" />
          <path d="M28.5 41 h7 l-3.5 3.5 Z" />
        </g>
      )

    case 'bear':
      return (
        <g>
          <circle cx="17" cy="15" r="7" fill={fg} />
          <circle cx="47" cy="15" r="7" fill={fg} />
          <circle cx="25" cy="30" r="3.5" fill={fg} />
          <circle cx="39" cy="30" r="3.5" fill={fg} />
          <ellipse cx="32" cy="42" rx="8" ry="6" fill={fg} />
          <circle cx="32" cy="40" r="2.5" fill={bg} />
        </g>
      )

    case 'star':
      return (
        <path
          d="M32 13 L37 26.1 L51 26.8 L40.1 35.6 L43.8 49.2 L32 41.5 L20.2 49.2 L23.9 35.6 L13 26.8 L27 26.1 Z"
          fill={fg}
          strokeLinejoin="round"
        />
      )

    case 'heart':
      return (
        <path
          d="M32 50 C14 38 12 24 22 19 C28 16 32 21 32 24 C32 21 36 16 42 19 C52 24 50 38 32 50 Z"
          fill={fg}
        />
      )

    case 'leaf':
      return (
        <g>
          <path d="M18 46 C18 26 30 16 48 16 C48 36 38 48 18 46 Z" fill={fg} />
          <path d="M21 43 L40 24" stroke={bg} strokeWidth="2.5" strokeLinecap="round" />
        </g>
      )

    case 'moon':
      return (
        <g>
          <circle cx="30" cy="32" r="16" fill={fg} />
          <circle cx="38" cy="26" r="14" fill={bg} />
        </g>
      )

    case 'sun':
      return (
        <g>
          <circle cx="32" cy="32" r="9" fill={fg} />
          <g stroke={fg} strokeWidth="3.5" strokeLinecap="round">
            {[0, 45, 90, 135, 180, 225, 270, 315].map((angle) => (
              <path key={angle} d="M32 18 V13" transform={`rotate(${angle} 32 32)`} />
            ))}
          </g>
        </g>
      )

    case 'crown':
      return (
        <g fill={fg}>
          <path d="M16 40 L18 21 L26 30 L32 17 L38 30 L46 21 L48 40 Z" strokeLinejoin="round" />
          <rect x="16" y="43" width="32" height="5" rx="2" />
        </g>
      )

    case 'chat':
      return (
        <g>
          <rect x="14" y="16" width="36" height="26" rx="8" fill={fg} />
          <path d="M22 40 L20 50 L31 41 Z" fill={fg} />
          <circle cx="24" cy="29" r="2.6" fill={bg} />
          <circle cx="32" cy="29" r="2.6" fill={bg} />
          <circle cx="40" cy="29" r="2.6" fill={bg} />
        </g>
      )

    case 'key':
      return (
        <g>
          <circle cx="23" cy="32" r="8.5" stroke={fg} strokeWidth="5" fill="none" />
          <g fill={fg}>
            <rect x="30" y="29.5" width="21" height="5" rx="2" />
            <rect x="44" y="33" width="4" height="7" rx="1" />
            <rect x="38" y="33" width="4" height="5" rx="1" />
          </g>
        </g>
      )

    case 'house':
      return (
        <g>
          <path d="M14 32 L32 16 L50 32" stroke={fg} strokeWidth="5" strokeLinecap="round" strokeLinejoin="round" fill="none" />
          <rect x="20" y="30" width="24" height="18" rx="2" fill={fg} />
          <rect x="29" y="37" width="6" height="11" rx="1" fill={bg} />
        </g>
      )
  }
}
