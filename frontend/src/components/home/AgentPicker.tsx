import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Check } from 'lucide-react'
import type { HomeAgent } from '@/api/home'
import { AgentDialog } from '@/components/AgentGroups'
import { Bot } from '@/components/home/Bot'
import { accentOf, agentsCount, byWeight, fullNameOf, lightOf } from '@/components/home/people'
import { PropertyPhoto } from '@/components/home/PropertyCard'
import { agentGroupsQuery } from '@/lib/agentGroups'

/** More agents than this and a search box earns its place. */
const SEARCH_FROM = 9

/**
 * Every agent, as a list: one tap to talk to one, or several at once.
 *
 * The same list chooses where a decision goes next, so an agent looks and is
 * picked the same way in both places.
 */
export function AgentPicker({
  title,
  description,
  className = '',
  agents,
  picked = [],
  several: startSeveral,
  confirmLabel,
  onClose,
  onDone,
  onOne,
}: {
  title: string
  description?: string
  className?: string
  agents: HomeAgent[]
  picked?: string[]
  several: boolean
  confirmLabel: (count: number) => string
  onClose: () => void
  onDone: (ids: string[]) => void
  /** Talking to one agent at a time; without it, only several can be chosen. */
  onOne?: (id: string) => void
}) {
  const [several, setSeveral] = useState(startSeveral || onOne === undefined)
  const [chosen, setChosen] = useState<string[]>(picked)
  const [search, setSearch] = useState('')
  const wanted = search.trim().toLowerCase()
  const shown =
    wanted === ''
      ? agents
      : agents.filter((agent) =>
          `${agent.agent_name ?? ''} ${agent.property_name} ${agent.city ?? ''}`.toLowerCase().includes(wanted),
        )

  const toggle = (id: string) =>
    setChosen((current) => (current.includes(id) ? current.filter((other) => other !== id) : [...current, id]))

  return (
    <AgentDialog title={title} description={description} className={`home-picker ${className}`} onClose={onClose}>
      {onOne !== undefined && agents.length > 1 && (
        <label className="home-picker__several">
          <input
            type="checkbox"
            role="switch"
            className="switch"
            checked={several}
            onChange={(event) => setSeveral(event.target.checked)}
          />
          <span>Choose several and talk to them together</span>
        </label>
      )}

      {agents.length >= SEARCH_FROM && (
        <input
          type="search"
          className="input"
          aria-label="Find an agent or property"
          placeholder="Find an agent or property"
          value={search}
          onChange={(event) => setSearch(event.target.value)}
        />
      )}

      {several && <Presets agents={agents} chosen={chosen} onPick={setChosen} />}

      {shown.length === 0 ? (
        <p className="small muted">{agents.length === 0 ? 'There are no other agents to choose.' : 'No agent matches that.'}</p>
      ) : (
        <ul className="home-picker__list" aria-label="Agents">
          {byWeight(shown).map((agent) => {
            const on = several && chosen.includes(agent.property_id)

            return (
              <li key={agent.property_id}>
                <button
                  type="button"
                  className={`home-picker__agent${on ? ' is-on' : ''}`}
                  style={{ '--agent': accentOf(agent) } as React.CSSProperties}
                  aria-pressed={several ? on : undefined}
                  aria-label={`${fullNameOf(agent)}: ${agent.says.text}`}
                  onClick={() => (several ? toggle(agent.property_id) : onOne?.(agent.property_id))}
                >
                  <PropertyPhoto agent={agent} />
                  <Bot agent={agent} size={34} />
                  <span className="home-picker__who">
                    <strong>{agent.agent_name ?? agent.property_name}</strong>
                    {agent.agent_name !== null && <span>{agent.property_name}</span>}
                    <span className={`home-picker__says is-${lightOf(agent)}`}>{agent.says.text}</span>
                  </span>
                  {several && (
                    <span className="home-picker__mark" aria-hidden="true">
                      <Check size={13} />
                    </span>
                  )}
                </button>
              </li>
            )
          })}
        </ul>
      )}

      {several && (
        <div className="home-picker__foot">
          <span className="small muted" aria-live="polite">
            {agentsCount(chosen.length)} chosen
          </span>
          <button
            type="button"
            className="btn btn--primary"
            disabled={chosen.length === 0}
            onClick={() => onDone(agents.filter((agent) => chosen.includes(agent.property_id)).map((agent) => agent.property_id))}
          >
            {confirmLabel(chosen.length)}
          </button>
        </div>
      )}
    </AgentDialog>
  )
}

/** The groups saved on the Agents page, as one-click starts. Picking one only chooses. */
function Presets({ agents, chosen, onPick }: { agents: HomeAgent[]; chosen: string[]; onPick: (ids: string[]) => void }) {
  const groups = useQuery({ ...agentGroupsQuery(), retry: false })
  const all = agents.map((agent) => agent.property_id)
  const sets = [
    { id: 'all', name: 'All agents', ids: all },
    ...(groups.data ?? []).map((group) => ({
      id: group.id,
      name: group.name,
      ids: all.filter((id) => group.property_ids.includes(id)),
    })),
  ].filter((set) => set.ids.length > 0)

  return (
    <div className="agent-presets" role="group" aria-label="Choose a saved group">
      {sets.map((set) => (
        <button
          key={set.id}
          type="button"
          className="agent-preset"
          aria-pressed={set.ids.length === chosen.length && set.ids.every((id) => chosen.includes(id))}
          onClick={() => onPick(set.ids)}
        >
          {set.name} <span className="agent-preset__count">{set.ids.length}</span>
        </button>
      ))}
    </div>
  )
}
