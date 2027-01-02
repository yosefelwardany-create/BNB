import { Building2 } from 'lucide-react'
import type { CSSProperties } from 'react'
import type { HomeAgent } from '@/api/home'
import { accentOf, lightOf, type Light } from '@/components/home/people'
import { formatCountdown } from '@/lib/datetime'
import { useNow } from '@/lib/useNow'

/** The property an agent looks after, and how it stands there, while its bot is pointed at. */
export function PropertyCard({ id, agent, style }: { id: string; agent: HomeAgent; style?: CSSProperties }) {
  const light = lightOf(agent)

  return (
    <div className="home-card" id={id} role="tooltip" style={{ ...style, '--agent': accentOf(agent) } as CSSProperties}>
      <PropertyPhoto agent={agent} />
      <div className="home-card__text">
        <strong>{agent.property_name}</strong>
        <span className="home-card__who">
          {agent.agent_name === null ? '' : `${agent.agent_name}, `}
          {IN_WORDS[light]}
        </span>
        <p>{agent.says.text}</p>
        {agent.says.detail !== null && <p className="home-card__more">{agent.says.detail}</p>}
        <Due says={agent.says} />
      </div>
    </div>
  )
}

const IN_WORDS: Record<Light, string> = {
  good: 'all good',
  note: 'something to look at',
  urgent: 'needs you now',
  off: 'switched off',
  unknown: 'not known just now',
}

export function PropertyPhoto({ agent }: { agent: Pick<HomeAgent, 'photo_url' | 'color'> }) {
  return agent.photo_url === null ? (
    <span className="home-photo-of home-photo-of--none" style={{ '--agent': accentOf(agent) } as CSSProperties}>
      <Building2 size={26} aria-hidden />
    </span>
  ) : (
    <img className="home-photo-of" src={agent.photo_url} alt="" />
  )
}

/** How long is left, with the property's own clock where that is known, or how late it already is. */
export function Due({ says }: { says: { deadline_at: string | null; deadline_local?: string | null } }) {
  const now = useNow(30_000)
  if (says.deadline_at === null) return null

  const late = Date.parse(says.deadline_at) < now.getTime()

  return (
    <span className={`home-due${late ? ' is-late' : ''}`}>
      {late ? 'Was due' : 'Due'} {formatCountdown(says.deadline_at, now)}
      {says.deadline_local != null && ` (${says.deadline_local})`}
    </span>
  )
}
