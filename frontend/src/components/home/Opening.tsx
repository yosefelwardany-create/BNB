import { useState } from 'react'
import { X } from 'lucide-react'
import type { HomeAgent, HomeFocus, HomeRoom } from '@/api/home'
import { accentOf, headlineFor, type SinceLastVisit } from '@/components/home/people'
import { PropertyPhoto } from '@/components/home/PropertyCard'
import { formatCompact } from '@/lib/datetime'

/** The headline, and the day in figures. */
export function Opening({ room, agents, focus }: { room: HomeRoom | undefined; agents: HomeAgent[]; focus: HomeFocus }) {
  if (room === undefined) return <span className="skeleton home-opening__loading" aria-label="Reading your properties" role="status" />

  const one = focus.mode === 'agent' ? agents.find((agent) => agent.property_id === focus.property_ids[0]) : undefined
  const glance = focus.mode === 'habitat' ? room.brief.glance : null

  return (
    <div className="home-opening">
      <p className="home-opening__line">{headlineFor(room.brief, agents, focus)}</p>
      {one !== undefined && one.agent_name !== null && (
        <p className="home-opening__place">
          <PropertyPhoto agent={one} /> {one.property_name}
        </p>
      )}
      {glance !== null && (
        <ul className="home-glance" aria-label="Today in figures">
          <Figure count={glance.arrivals} label="arriving" />
          <Figure count={glance.departures} label="leaving" />
          <Figure count={glance.staying} label="staying tonight" />
        </ul>
      )}
    </div>
  )
}

function Figure({ count, label }: { count: number; label: string }) {
  return (
    <li>
      <strong>{count}</strong> {label}
    </li>
  )
}

/** How many changes are read at a glance before the rest are asked for. */
const AT_A_GLANCE = 3

/** What moved while nobody was looking. */
export function Since({
  since,
  agents,
  timezone,
  settled = false,
  onDismiss,
}: {
  since: SinceLastVisit | null
  agents: HomeAgent[]
  timezone: string
  /** Only what is not waiting for anybody, where the page already says what is. */
  settled?: boolean
  /** Over a conversation it can be put away once it is read. */
  onDismiss?: () => void
}) {
  const [all, setAll] = useState(false)
  const changes = since?.changes.filter((change) => !settled || change.tone !== 'warning') ?? []
  if (since === null || changes.length === 0) return null

  const shown = all ? changes : changes.slice(0, AT_A_GLANCE)
  const rest = changes.length - shown.length

  return (
    <section className="home-since" aria-label="Since your last visit">
      <h2>Since you were here, {formatCompact(since.at, { timeZone: timezone })}</h2>
      <ul>
        {shown.map((change, index) => (
          <li
            key={`${change.text}-${index}`}
            style={{ '--agent': accentOf(agents.find((agent) => agent.property_id === change.property_id)) } as React.CSSProperties}
          >
            {change.text}
          </li>
        ))}
        {rest > 0 && (
          <li className="home-since__more">
            <button type="button" className="link-button" onClick={() => setAll(true)}>
              {rest} more
            </button>
          </li>
        )}
      </ul>
      {onDismiss !== undefined && (
        <button type="button" className="home-x" aria-label="Put away what changed" onClick={onDismiss}>
          <X size={14} aria-hidden />
        </button>
      )}
    </section>
  )
}

/** What could not be read, and whether open questions are answered by a live model. Never left out. */
export function Caveats({ room }: { room: HomeRoom | undefined }) {
  if (room === undefined || (room.stale.length === 0 && room.live_ai)) return null

  return (
    <div className="home-caveats">
      {room.stale.map((item) => (
        <p key={item.label} className="home-caveats__stale">{`${item.label}: ${item.message}`}</p>
      ))}
      {!room.live_ai && <p>No live AI model is connected. Records are real; answers to open questions are simulated and marked.</p>}
    </div>
  )
}
