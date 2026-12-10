import { useEffect, useId, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { MessageCircle } from 'lucide-react'
import type { AgentHubEntry } from '@/api/types'
import { AgentAvatar } from '@/components/AgentAvatar'

/**
 * A property's agent, as a face and a name, that opens a private chat.
 *
 * Pointing at it or tabbing to it says what it does; pressing it opens the
 * chat. On a touch screen there is no pointing, so the press opens the chat
 * straight away.
 *
 * The hint floats over the page rather than inside whatever holds the chip,
 * so a table that scrolls sideways or a card that clips its corners cannot
 * cut it off. It sits above the chip, or below it near the top of the window,
 * and goes away when the page scrolls under it.
 */
export function AgentChip({
  agent,
  label,
  hint,
  detail = 'A private chat. Nothing is sent to the guest.',
  compact = false,
  onAsk,
}: {
  agent: AgentHubEntry
  /** The button's name, which says what pressing it does. */
  label: string
  /** The hint's first line. */
  hint: string
  detail?: string
  /** Smaller, for a row in a table. */
  compact?: boolean
  onAsk: () => void
}) {
  const [at, setAt] = useState<Placement | null>(null)
  const button = useRef<HTMLButtonElement>(null)
  const id = useId()

  function show() {
    setAt(placeFor(button.current))
  }

  function hide() {
    setAt(null)
  }

  // A hint left floating where the chip used to be, after the page moved
  // under it, would point at somebody else's row.
  useEffect(() => {
    if (at === null) return

    const away = () => setAt(null)
    window.addEventListener('scroll', away, true)
    window.addEventListener('resize', away)

    return () => {
      window.removeEventListener('scroll', away, true)
      window.removeEventListener('resize', away)
    }
  }, [at])

  return (
    <span className={compact ? 'res-agent agent-chip--compact' : 'res-agent'} onMouseEnter={show} onMouseLeave={hide}>
      <button
        ref={button}
        type="button"
        className="res-agent__button"
        aria-haspopup="dialog"
        aria-label={label}
        aria-describedby={at === null ? undefined : id}
        onFocus={show}
        onBlur={hide}
        onKeyDown={(event) => {
          if (event.key === 'Escape') hide()
        }}
        onClick={() => {
          hide()
          onAsk()
        }}
      >
        <AgentAvatar avatar={agent.avatar} url={agent.avatar_url} initial={agent.initial} size={compact ? 24 : 28} />
        <span className="res-agent__name">{agent.name ?? 'Agent'}</span>
        <MessageCircle size={compact ? 13 : 14} aria-hidden className="res-agent__icon" />
      </button>

      {at !== null &&
        createPortal(
          <span
            role="tooltip"
            id={id}
            className={at.below ? 'agent-hint agent-hint--below' : 'agent-hint'}
            style={{ left: at.left, top: at.top }}
          >
            <strong>{hint}</strong>
            <span className="small faint">{detail}</span>
          </span>,
          document.body,
        )}
    </span>
  )
}

interface Placement {
  left: number
  top: number
  /** Under the chip, because there is no room above it. */
  below: boolean
}

/** The widest the hint gets, and the gap it keeps from the window's edge. */
const HINT_WIDTH = 260
const EDGE = 8

function placeFor(element: HTMLElement | null): Placement {
  const box = element?.getBoundingClientRect()

  if (box === undefined) return { left: EDGE, top: EDGE, below: true }

  const below = box.top < 96
  const room = typeof window === 'undefined' ? HINT_WIDTH : window.innerWidth

  return {
    left: Math.max(EDGE, Math.min(box.left, room - HINT_WIDTH - EDGE)),
    top: below ? box.bottom + EDGE : box.top - EDGE,
    below,
  }
}
