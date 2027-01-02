import { Check } from 'lucide-react'
import type { HomeAgent } from '@/api/home'
import { Desk } from '@/components/home/Desk'
import { fullNameOf } from '@/components/home/people'

export interface DeskActions {
  /** Who is being spoken to: one agent, or the chosen group. */
  selected: string[]
  /** Choosing several: a desk is added or taken away rather than opened. */
  choosing: boolean
  onPick: (propertyId: string, several: boolean) => void
  /** Pointing at a desk, or leaving it. Never changes who is spoken to. */
  onPreview: (propertyId: string | null) => void
}

/** A desk somebody can walk up to: the scene, who it is, and its state in words. */
export function DeskButton({
  agent,
  size,
  tabIndex,
  actions,
}: {
  agent: HomeAgent
  size?: number
  tabIndex?: number
  actions: DeskActions
}) {
  const { selected, choosing, onPick, onPreview } = actions
  const chosen = selected.includes(agent.property_id)
  const needs = agent.needs > 0 ? `, ${agent.needs} ${agent.needs === 1 ? 'thing needs' : 'things need'} you` : ''

  return (
    <button
      type="button"
      className={`home-desk${chosen ? ' is-chosen' : ''}`}
      data-property={agent.property_id}
      tabIndex={tabIndex}
      aria-pressed={choosing ? chosen : undefined}
      aria-current={!choosing && chosen ? true : undefined}
      aria-label={`${choosing ? '' : 'Talk to '}${fullNameOf(agent)}: ${agent.state_label}${needs}`}
      onClick={(event) => onPick(agent.property_id, choosing || event.shiftKey || event.metaKey || event.ctrlKey)}
      onPointerEnter={(event) => {
        if (event.pointerType !== 'touch') onPreview(agent.property_id)
      }}
      onPointerLeave={() => onPreview(null)}
      onFocus={() => onPreview(agent.property_id)}
      onBlur={() => onPreview(null)}
    >
      <Desk agent={agent} size={size} />
      <span className="home-desk__who">
        <strong>{agent.agent_name ?? agent.property_name}</strong>
        {agent.agent_name !== null && <span className="home-desk__place">{agent.property_name}</span>}
      </span>
      <span className={`home-desk__state home-desk__state--${agent.state}`}>{agent.state_label}</span>
      {agent.needs > 0 && (
        <span className="home-desk__needs" aria-hidden="true">
          {agent.needs}
        </span>
      )}
      {chosen && (
        <span className="home-desk__tick" aria-hidden="true">
          <Check size={12} />
        </span>
      )}
    </button>
  )
}
