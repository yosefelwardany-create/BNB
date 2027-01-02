import { useState, type CSSProperties } from 'react'
import type { HomeAgent, HomeAttention, HomeLevel } from '@/api/home'
import { BrandMark } from '@/components/BrandMark'
import { Bot } from '@/components/home/Bot'
import { accentOf, byWeight, listed } from '@/components/home/people'
import { Due } from '@/components/home/PropertyCard'

/**
 * How things stand, one short line from each agent in its own colour.
 *
 * Who needs somebody speaks first. Agents with nothing to tell are named in
 * one line at the end instead of each saying so.
 */
export function Lines({
  agents,
  attention,
  slip,
  most,
  onAgent,
  onItem,
}: {
  agents: HomeAgent[]
  attention: HomeAttention[]
  /** What Habitat itself has to say about the whole account. */
  slip: string | null
  /** As many as there is height for before the rest wait behind a press. */
  most: number
  onAgent: (propertyId: string) => void
  onItem: (item: HomeAttention) => void
}) {
  const [all, setAll] = useState(false)
  const ordered = byWeight(agents)
  const telling = ordered.filter((agent) => agent.says.level !== 'calm')
  const quiet = ordered.filter((agent) => agent.says.level === 'calm')
  // Alone, an agent is named above, and tells everything that waits at its
  // property rather than only the first.
  const alone = agents.length === 1
  const others = alone ? attention.filter((item) => item.property_id !== null && item.key !== agents[0]?.says.key) : []
  const account = attention.filter((item) => item.property_id === null)
  const own = account.length + (slip === null ? 0 : 1)
  const room = Math.max(1, most - own)
  const shown = all || alone ? ordered : telling.slice(0, room)
  const waiting = telling.length - telling.slice(0, room).length

  return (
    <div className="home-lines">
      <ul aria-label="What your agents say">
        {shown.map((agent) => {
          const item = attention.find((one) => one.key === agent.says.key)

          return (
            <li key={agent.property_id}>
              <button
                type="button"
                className={`home-line home-line--${agent.says.level}${alone ? ' home-line--plain' : ''}`}
                style={{ '--agent': accentOf(agent) } as CSSProperties}
                onClick={() => (item === undefined ? onAgent(agent.property_id) : onItem(item))}
              >
                {!alone && (
                  <>
                    <Bot agent={agent} size={34} />
                    <span className="home-line__who">
                      <strong>{agent.agent_name ?? agent.property_name}</strong>
                      {agent.agent_name !== null && <span>{agent.property_name}</span>}
                    </span>
                  </>
                )}
                <span className="home-line__says">
                  {agent.says.text}
                  <Due says={agent.says} />
                </span>
                <Mark level={agent.says.level} />
              </button>
            </li>
          )
        })}
        {others.map((item) => (
          <li key={item.key}>
            <button
              type="button"
              className="home-line home-line--plain"
              style={{ '--agent': accentOf(agents[0]) } as CSSProperties}
              onClick={() => onItem(item)}>
              <span className="home-line__says">
                {item.title}
                <Due says={item} />
              </span>
              <Mark level={item.severity === 'interrupt' ? 'urgent' : 'note'} />
            </button>
          </li>
        ))}
        {account.map((item) => (
          <li key={item.key}>
            <button type="button" className="home-line home-line--note" onClick={() => onItem(item)}>
              <HabitatFace />
              <span className="home-line__who">
                <strong>Habitat</strong>
                <span>Your account</span>
              </span>
              <span className="home-line__says">{item.title}</span>
              <Mark level="note" />
            </button>
          </li>
        ))}
        {slip !== null && (
          <li className="home-line home-line--info">
            <HabitatFace />
            <span className="home-line__who">
              <strong>Habitat</strong>
              <span>All properties</span>
            </span>
            <span className="home-line__says">{slip}</span>
          </li>
        )}
      </ul>
      {!alone && (waiting > 0 || quiet.length > 0) && (
        <p className="home-lines__rest">
          {!all && rest(waiting, quiet)}{' '}
          <button type="button" className="link-button" aria-expanded={all} onClick={() => setAll(!all)}>
            {all ? 'Show less' : `Show all ${agents.length}`}
          </button>
        </p>
      )}
    </div>
  )
}

/** "2 more have something to say. Gil and Iris have nothing new." */
function rest(waiting: number, quiet: HomeAgent[]): string {
  const names = quiet.map((agent) => agent.agent_name ?? agent.property_name)

  return [
    waiting > 0 && `${waiting} more ${waiting === 1 ? 'has' : 'have'} something to say.`,
    names.length > 3
      ? `${names.length} have nothing new.`
      : names.length > 0 && `${listed(names)} ${names.length === 1 ? 'has' : 'have'} nothing new.`,
  ]
    .filter(Boolean)
    .join(' ')
}

function HabitatFace() {
  return (
    <span className="home-line__habitat">
      <BrandMark size={26} />
    </span>
  )
}

const SAID: Partial<Record<HomeLevel, string>> = { urgent: 'Urgent', note: 'To look at', working: 'At work' }

function Mark({ level }: { level: HomeLevel }) {
  const said = SAID[level]

  return said === undefined ? null : <span className={`home-mark home-mark--${level}`}>{said}</span>
}
