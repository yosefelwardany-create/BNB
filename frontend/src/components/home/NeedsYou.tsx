import { Plug } from 'lucide-react'
import type { HomeAgent, HomeAttention } from '@/api/home'
import { AgentDialog } from '@/components/AgentGroups'
import { Mark } from '@/components/home/Mark'
import { Due, PropertyPhoto } from '@/components/home/PropertyCard'

/**
 * Everything that needs a person, in a drawer that opens when it is asked for.
 * Looking at one settles nothing: it stays until the records say it is done.
 */
export function NeedsYou({
  items,
  agents,
  onOpen,
  onClose,
}: {
  items: HomeAttention[]
  agents: HomeAgent[]
  onOpen: (item: HomeAttention) => void
  onClose: () => void
}) {
  return (
    <AgentDialog title="Needs you" description="Each stays here until it is dealt with." className="home-drawer" onClose={onClose}>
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
        <ul className="home-needs">
          {items.map((item) => (
            <li key={item.key}>
              <button type="button" className="home-need" onClick={() => onOpen(item)}>
                {item.property_id === null ? (
                  <span className="home-photo-of home-photo-of--none">
                    <Plug size={20} aria-hidden />
                  </span>
                ) : (
                  <PropertyPhoto
                    agent={{
                      photo_url: item.photo_url,
                      color: agents.find((agent) => agent.property_id === item.property_id)?.color ?? null,
                    }}
                  />
                )}
                <span className="home-need__text">
                  <span className="home-need__who">
                    <span>{who(item)}</span>
                    <Mark level={item.urgent ? 'urgent' : 'note'} />
                  </span>
                  <strong>
                    {item.title}
                    {item.count > 1 && ` (${item.count})`}
                  </strong>
                  <span className="home-need__why">{item.explanation}</span>
                  <Due says={item} />
                </span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </AgentDialog>
  )
}

function who(item: HomeAttention): string {
  return [item.agent_name, item.property_name].filter(Boolean).join(', ') || 'Your account'
}
