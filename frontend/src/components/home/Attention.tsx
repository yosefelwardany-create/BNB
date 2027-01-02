import { BellRing, Plug, X } from 'lucide-react'
import type { HomeAgent, HomeAttention } from '@/api/home'
import { AgentDialog } from '@/components/AgentGroups'
import { Desk } from '@/components/home/Desk'
import { accentOf } from '@/components/home/people'
import { formatCountdown } from '@/lib/datetime'
import { useNow } from '@/lib/useNow'

/**
 * What needs a person.
 *
 * The urgent few come forward: the desk rises at the edge of the screen with a
 * thread to a short notice. Everything, urgent or not, stays in the list
 * behind "Needs you" until the records say it is dealt with. Looking at one,
 * or putting it away, settles nothing.
 */

export interface AttentionActions {
  /** Pointing at a notice, or leaving it: an explanation and a tint, nothing more. */
  onPreview: (item: HomeAttention | null) => void
  onOpen: (item: HomeAttention) => void
}

function who(item: HomeAttention): string {
  return [item.agent_name, item.property_name].filter(Boolean).join(' · ') || 'Your account'
}

/** "in 2 h 10 min (15:00 in Lisbon)", or how late it already is. */
function Deadline({ item }: { item: HomeAttention }) {
  const now = useNow(30_000)
  if (item.deadline_at === null) return null

  const late = Date.parse(item.deadline_at) < now.getTime()
  const when = formatCountdown(item.deadline_at, now)

  return (
    <span className={`home-alert__deadline${late ? ' is-late' : ''}`}>
      {late ? `Was due ${when}` : `Due ${when}`}
      {item.deadline_local !== null && <span className="faint"> ({item.deadline_local})</span>}
    </span>
  )
}

function Photo({ item }: { item: HomeAttention }) {
  return item.photo_url === null ? (
    <span className="home-alert__photo home-alert__photo--none" aria-hidden="true">
      {item.property_id === null ? <Plug size={18} /> : (item.property_name ?? '?').charAt(0)}
    </span>
  ) : (
    <img className="home-alert__photo" src={item.photo_url} alt="" loading="lazy" />
  )
}

/** The few that come forward, each with its desk at the edge of the screen. */
export function Alerts({
  items,
  waiting,
  agents,
  previewed,
  withDesks,
  actions,
  onPutAway,
  onAll,
}: {
  items: HomeAttention[]
  /** Urgent ones beyond those drawn here. */
  waiting: number
  agents: HomeAgent[]
  previewed: string | null
  withDesks: boolean
  actions: AttentionActions
  onPutAway: (key: string) => void
  onAll: () => void
}) {
  const { onPreview, onOpen } = actions

  return (
    <aside className="home-alerts" aria-label="Needs you now">
      <ul>
        {items.map((item, index) => {
          const agent = agents.find((known) => known.property_id === item.property_id)
          const first = items.findIndex((other) => other.property_id === item.property_id) === index
          const style = { '--desk-accent': accentOf(agent) } as React.CSSProperties

          return (
            <li key={item.key} className={`home-alert${previewed === item.key ? ' is-previewed' : ''}`} style={style}>
              <div className="home-alert__card">
                <button
                  type="button"
                  className="home-alert__open"
                  aria-describedby={previewed === item.key ? `why-${item.key}` : undefined}
                  onClick={() => onOpen(item)}
                  onPointerEnter={(event) => {
                    if (event.pointerType !== 'touch') onPreview(item)
                  }}
                  onPointerLeave={() => onPreview(null)}
                  onFocus={() => onPreview(item)}
                  onBlur={() => onPreview(null)}
                >
                  <Photo item={item} />
                  <span className="home-alert__text">
                    <span className="home-alert__who">{who(item)}</span>
                    <strong>
                      {item.title}
                      {item.count > 1 && <span className="home-alert__count"> ({item.count})</span>}
                    </strong>
                    <Deadline item={item} />
                  </span>
                </button>
                <button
                  type="button"
                  className="home-alert__away"
                  aria-label={`Put away for now: ${item.title}, ${who(item)}`}
                  title="Put away for now. It stays under Needs you."
                  onClick={() => onPutAway(item.key)}
                >
                  <X size={14} aria-hidden />
                </button>
                {previewed === item.key && (
                  <p className="home-alert__why" id={`why-${item.key}`}>
                    {item.explanation}
                  </p>
                )}
              </div>
              {withDesks && agent !== undefined && first && (
                <span className="home-alert__desk" aria-hidden="true">
                  <svg className="home-alert__thread" viewBox="0 0 40 24" preserveAspectRatio="none">
                    <path d="M0 6 C14 6 18 18 40 18" />
                  </svg>
                  <Desk agent={agent} size={92} />
                </span>
              )}
            </li>
          )
        })}
      </ul>
      {waiting > 0 && (
        <button type="button" className="btn btn--sm btn--ghost" onClick={onAll}>
          {waiting} more {waiting === 1 ? 'needs' : 'need'} you
        </button>
      )}
    </aside>
  )
}

/** Everything that needs a person, whether it came forward, was put away, or never interrupted. */
export function NeedsYouDialog({
  items,
  onOpen,
  onClose,
}: {
  items: HomeAttention[]
  onOpen: (item: HomeAttention) => void
  onClose: () => void
}) {
  return (
    <AgentDialog
      title="Needs you"
      description="Each stays here until it is dealt with."
      className="home-needs"
      onClose={onClose}
    >
      {items.length === 0 ? (
        <>
          <p>Nothing needs you right now.</p>
          <div className="row row--end">
            <button type="button" className="btn" onClick={onClose}>
              Close
            </button>
          </div>
        </>
      ) : (
        <ul className="home-needs__list">
          {items.map((item) => (
            <li key={item.key}>
              <button type="button" className="home-needs__item" onClick={() => onOpen(item)}>
                <Photo item={item} />
                <span className="home-alert__text">
                  <span className="home-alert__who">{who(item)}</span>
                  <strong>
                    {item.title}
                    {item.count > 1 && <span className="home-alert__count"> ({item.count})</span>}
                  </strong>
                  <span>{item.explanation}</span>
                  <Deadline item={item} />
                </span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </AgentDialog>
  )
}

export function NeedsYouButton({ count, urgent, onClick }: { count: number; urgent: boolean; onClick: () => void }) {
  return (
    <button type="button" className={`btn btn--sm home-needs-button${urgent ? ' is-urgent' : ''}`} onClick={onClick}>
      <BellRing size={15} aria-hidden />
      Needs you ({count})
    </button>
  )
}
