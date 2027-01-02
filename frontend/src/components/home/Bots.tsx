import type { CSSProperties, KeyboardEvent } from 'react'
import type { HomeAgent } from '@/api/home'
import { BotButton, type BotActions } from '@/components/home/BotButton'
import { PropertyCard } from '@/components/home/PropertyCard'

const CARD = 'home-property-card'

/** Width one bot takes with its name, and the width of a property's card. */
const SEAT = 104
const CARD_WIDTH = 340

/**
 * The agents, floating in a row over the chat. Pointing at one shows the
 * property it looks after; pressing it is what speaks to it.
 */
export function Bots({
  agents,
  width,
  small,
  looked,
  actions,
}: {
  agents: HomeAgent[]
  /** What the row has to itself. */
  width: number
  /** Out of the way, while the chat has the page. */
  small: boolean
  /** The property whose agent is being pointed at. */
  looked: string | null
  actions: BotActions
}) {
  const shown = agents.find((agent) => agent.property_id === looked)
  const middle = (agents.length - 1) / 2
  const first = Math.max(0, agents.findIndex((agent) => actions.selected.includes(agent.property_id)))
  const under = width / 2 + (shown === undefined ? 0 : agents.indexOf(shown) - middle) * Math.min(SEAT, width / agents.length)

  return (
    <div className="home-bots" data-chosen={actions.selected.length > 0 ? true : undefined} style={{ '--seat': `${SEAT}px` } as CSSProperties}>
      <div className="home-bots__row" role="group" aria-label="Agents" onKeyDown={moveBetweenBots}>
        {agents.map((agent, index) => (
          <BotButton
            key={agent.property_id}
            agent={agent}
            size={small ? 42 : 62}
            tabIndex={index === first ? 0 : -1}
            describedBy={agent === shown ? CARD : undefined}
            // A shallow arch: the further from the middle, the lower.
            style={{ '--turn': index, '--dip': middle === 0 ? 0 : ((index - middle) / middle) ** 2 } as CSSProperties}
            actions={actions}
          />
        ))}
      </div>
      {shown !== undefined && (
        <PropertyCard
          key={shown.property_id}
          id={CARD}
          agent={shown}
          style={{ left: Math.max(0, Math.min(width - CARD_WIDTH, under - CARD_WIDTH / 2)) }}
        />
      )}
    </div>
  )
}

/**
 * One tab stop for all the bots, with the arrows, Home and End moving between
 * them: a dozen bots must not stand between the keyboard and the composer.
 */
function moveBetweenBots(event: KeyboardEvent<HTMLElement>): void {
  const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[event.key]
  if (step === undefined && event.key !== 'Home' && event.key !== 'End') return

  const bots = [...event.currentTarget.querySelectorAll<HTMLElement>('.home-bot')]
  const at = bots.indexOf(document.activeElement as HTMLElement)
  if (at < 0) return

  event.preventDefault()
  const next = event.key === 'Home' ? 0 : event.key === 'End' ? bots.length - 1 : (at + (step ?? 0) + bots.length) % bots.length
  bots[next]?.focus()
}
