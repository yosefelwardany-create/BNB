import { useId, useState } from 'react'
import { SlidersHorizontal } from 'lucide-react'
import type { AgentRef, BoardFilters as Filters } from '@/api/operationsBoard'
import type { Option } from '@/lib/options'

/**
 * Narrowing the board: by property, label or bot, and by words in a card.
 *
 * On a phone the three pickers fold away behind Filters, which says how many
 * are on, so the board starts near the top of the screen.
 */
export function BoardFilters({
  filters,
  properties,
  labels,
  agents,
  onChange,
}: {
  filters: Filters
  properties: Option[]
  labels: string[]
  agents: AgentRef[]
  onChange: (filters: Filters) => void
}) {
  const [open, setOpen] = useState(false)
  const searchId = useId()
  const propertyId = useId()
  const labelId = useId()
  const botId = useId()
  const moreId = useId()

  const picked = [filters.property_id, filters.label, filters.agent_id].filter(Boolean).length
  const anything = picked > 0 || Boolean(filters.q)

  // The chosen label or bot stays offered even when no card has it now.
  const labelOptions = filters.label && !labels.includes(filters.label) ? [filters.label, ...labels] : labels
  const agentOptions =
    filters.agent_id && !agents.some((agent) => agent.id === filters.agent_id)
      ? [{ id: filters.agent_id, name: 'The chosen bot', property_name: null }, ...agents]
      : agents

  function set(change: Partial<Filters>) {
    onChange({ ...filters, ...change })
  }

  return (
    <div className="filters ops-filters" role="search" aria-label="Filter the board">
      <div className="field ops-filters__search">
        <label className="field__label" htmlFor={searchId}>
          Search
        </label>
        <input
          id={searchId}
          type="search"
          value={filters.q ?? ''}
          placeholder="Search cards"
          autoComplete="off"
          onChange={(event) => set({ q: event.target.value })}
        />
      </div>

      <button
        type="button"
        className="btn ops-filters__toggle"
        aria-expanded={open}
        aria-controls={moreId}
        onClick={() => setOpen((now) => !now)}
      >
        <SlidersHorizontal size={15} aria-hidden />
        Filters{picked > 0 && <span className="ops-filters__count">{picked}</span>}
      </button>

      <div className="ops-filters__more" id={moreId} data-open={open}>
        <div className="field">
          <label className="field__label" htmlFor={propertyId}>
            Property
          </label>
          <select id={propertyId} value={filters.property_id ?? ''} onChange={(event) => set({ property_id: event.target.value || undefined })}>
            <option value="">All properties</option>
            {properties.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>
        </div>

        <div className="field">
          <label className="field__label" htmlFor={labelId}>
            Label
          </label>
          <select id={labelId} value={filters.label ?? ''} onChange={(event) => set({ label: event.target.value || undefined })}>
            <option value="">All labels</option>
            {labelOptions.map((label) => (
              <option key={label} value={label}>
                {label}
              </option>
            ))}
          </select>
        </div>

        <div className="field">
          <label className="field__label" htmlFor={botId}>
            Bot
          </label>
          <select id={botId} value={filters.agent_id ?? ''} onChange={(event) => set({ agent_id: event.target.value || undefined })}>
            <option value="">All bots</option>
            {agentOptions.map((agent) => (
              <option key={agent.id} value={agent.id}>
                {agent.property_name ? `${agent.name} (${agent.property_name})` : agent.name}
              </option>
            ))}
          </select>
        </div>

        {anything && (
          <button type="button" className="btn btn--ghost btn--sm ops-filters__clear" onClick={() => onChange({})}>
            Clear filters
          </button>
        )}
      </div>
    </div>
  )
}
