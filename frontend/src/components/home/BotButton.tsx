import { Check } from 'lucide-react'
import type { CSSProperties } from 'react'
import type { HomeAgent } from '@/api/home'
import { Bot } from '@/components/home/Bot'
import { fullNameOf } from '@/components/home/people'

export interface BotActions {
  /** Who is being spoken to: one agent, or the chosen group. */
  selected: string[]
  /** Choosing several: a bot is added or taken away rather than spoken to. */
  choosing: boolean
  onPick: (propertyId: string, several: boolean) => void
  /** Pointing at a bot, or leaving it. Never changes who is spoken to. */
  onPreview: (propertyId: string | null) => void
}

/** A bot somebody can speak to. */
export function BotButton({
  agent,
  size,
  tabIndex,
  style,
  describedBy,
  actions,
}: {
  agent: HomeAgent
  size: number
  tabIndex?: number
  style?: CSSProperties
  /** What is shown while it is pointed at. */
  describedBy?: string
  actions: BotActions
}) {
  const { selected, choosing, onPick, onPreview } = actions
  const chosen = selected.includes(agent.property_id)
  const more = agent.needs > 1 ? `, ${agent.needs} things need you` : ''

  return (
    <button
      type="button"
      className={`home-bot${chosen ? ' is-chosen' : ''}`}
      style={style}
      tabIndex={tabIndex}
      aria-pressed={choosing ? chosen : undefined}
      aria-current={!choosing && chosen ? true : undefined}
      aria-describedby={describedBy}
      aria-label={`${choosing ? '' : 'Talk to '}${fullNameOf(agent)}: ${agent.says.text}${more}`}
      onClick={(event) => onPick(agent.property_id, choosing || event.shiftKey || event.metaKey || event.ctrlKey)}
      onPointerEnter={(event) => {
        if (event.pointerType !== 'touch') onPreview(agent.property_id)
      }}
      onPointerLeave={() => onPreview(null)}
      onFocus={(event) => {
        // From the keyboard. A tap is for speaking to it, and the card would cover the page.
        if (event.currentTarget.matches(':focus-visible')) onPreview(agent.property_id)
      }}
      onBlur={() => onPreview(null)}
    >
      <span className="home-bot__float">
        <Bot agent={agent} size={size} />
        {agent.state === 'working' && (
          <span className="home-bot__busy" aria-hidden="true">
            <i />
            <i />
            <i />
          </span>
        )}
        {choosing && chosen && (
          <span className="home-bot__tick" aria-hidden="true">
            <Check size={12} strokeWidth={3} />
          </span>
        )}
      </span>
      <span className="home-bot__who">
        <strong>{agent.agent_name ?? agent.property_name}</strong>
        {agent.agent_name !== null && <span>{agent.property_name}</span>}
      </span>
    </button>
  )
}
