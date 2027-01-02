import { EyeOff } from 'lucide-react'
import { useState } from 'react'
import { homeApi, type HomeEntry } from '@/api/home'
import { AgentAvatar } from '@/components/AgentAvatar'
import { AgentReply } from '@/components/AgentReply'
import { BrandMark } from '@/components/BrandMark'
import { ActionCard } from '@/components/home/ActionCard'
import { EntryBlocks } from '@/components/home/EntryBlocks'
import { useHomeTools } from '@/components/home/HomeContext'
import { accentOf, agentsCount, fullNameOf, listed, speaker } from '@/components/home/people'
import { messageOf } from '@/components/home/useConversation'
import { formatClock, formatDay } from '@/lib/datetime'

/** One thing said or done today, by the operator, Habitat or an agent. */
export function EntryView({ entry }: { entry: HomeEntry }) {
  const { timezone, readOnly, openDay } = useHomeTools()
  const time = formatClock(entry.created_at, { timeZone: timezone })

  if (entry.role === 'operator') {
    return (
      <article className="home-entry home-entry--operator" aria-label={`You, ${time}`}>
        <p className="home-entry__to">
          {sentTo(entry)} <time dateTime={entry.created_at}>{time}</time>
        </p>
        {entry.hidden !== null ? <Hidden text={entry.hidden} /> : <div className="home-entry__words">{entry.body}</div>}
      </article>
    )
  }

  return (
    <article className={`home-entry home-entry--${entry.role}`} aria-label={`${speaker(entry)}, ${time}`}>
      <Face entry={entry} />
      <div className="home-entry__main">
        <p className="home-entry__who">
          <strong>{entry.author.name}</strong>
          {entry.author.property_name !== null && <span>{entry.author.property_name}</span>}
          <time dateTime={entry.created_at}>{time}</time>
          {entry.simulated !== null && (
            <span className="home-entry__simulated" title={entry.simulated}>
              Simulated
              <span className="sr-only">: {entry.simulated}</span>
            </span>
          )}
        </p>

        {entry.carried_from !== null && (
          <p className="home-entry__carried small">
            Brought in from{' '}
            <button type="button" className="link-button" onClick={() => openDay(entry.carried_from?.date ?? entry.date)}>
              {formatDay(entry.carried_from.date)}
            </button>
          </p>
        )}

        {entry.hidden !== null ? (
          <Hidden text={entry.hidden} />
        ) : (
          <>
            {entry.status === 'pending' && <Pending entry={entry} />}
            {entry.status === 'failed' && (
              <p className="home-error" role="note">
                This was not finished.
              </p>
            )}
            {entry.body !== null && entry.body !== '' && <AgentReply text={entry.body} />}
            <EntryBlocks blocks={entry.blocks} />
            {entry.action !== null && <ActionCard action={entry.action} />}
          </>
        )}
        {readOnly && entry.can_carry && <Carry entry={entry} />}
      </div>
    </article>
  )
}

/** "To Alex, Alfama Terrace", "To 3 agents: …"; nothing when it was Habitat, as it usually is. */
function sentTo(entry: HomeEntry): string {
  if (entry.mode === 'habitat' || entry.properties.length === 0) return 'To Habitat'

  const names = entry.properties.map((property) => fullNameOf({ agent_name: property.agent_name, property_name: property.name }))

  if (entry.mode === 'agent') return `To ${names[0] ?? 'one agent'}`

  return names.length > 4
    ? `To ${agentsCount(names.length)}: ${entry.properties.map((property) => property.name).join(', ')}`
    : `To ${listed(names.map((name) => name.replace(', ', ' at ')))}`
}

function Face({ entry }: { entry: HomeEntry }) {
  const { agents } = useHomeTools()
  if (entry.role === 'habitat') {
    return (
      <span className="home-entry__face">
        <BrandMark size={24} />
      </span>
    )
  }

  const agent = agents.find((known) => known.property_id === entry.author.property_id)

  return (
    <span className="home-entry__face" style={{ '--desk-accent': accentOf(agent) } as React.CSSProperties}>
      <AgentAvatar
        avatar={agent?.avatar}
        url={agent?.avatar_url}
        initial={agent?.initial ?? entry.author.name.charAt(0).toUpperCase()}
        size={30}
      />
    </span>
  )
}

function Hidden({ text }: { text: string }) {
  return (
    <p className="home-entry__hidden">
      <EyeOff size={15} aria-hidden /> {text}
    </p>
  )
}

function Pending({ entry }: { entry: HomeEntry }) {
  return (
    <p className="home-entry__pending">
      <span className="home-entry__dots" aria-hidden="true">
        <i />
        <i />
        <i />
      </span>
      {entry.author.name} is answering
    </p>
  )
}

/** An item still open on an earlier day, brought into today as a fresh preview. */
function Carry({ entry }: { entry: HomeEntry }) {
  const { keepReply } = useHomeTools()
  const [state, setState] = useState<'ready' | 'moving' | 'moved'>('ready')
  const [error, setError] = useState<string | null>(null)

  const carry = async () => {
    setState('moving')
    setError(null)
    try {
      await keepReply(await homeApi.carry(entry.id))
      setState('moved')
    } catch (failure) {
      setState('ready')
      setError(messageOf(failure, 'It could not be brought into today. Try again in a moment.'))
    }
  }

  return (
    <div className="home-entry__carry">
      {state === 'moved' ? (
        <p className="small" role="status">
          Now in today’s conversation.
        </p>
      ) : (
        <button type="button" className="btn btn--sm" disabled={state === 'moving'} onClick={() => void carry()}>
          Bring into today
        </button>
      )}
      {error !== null && (
        <p className="home-error" role="alert">
          {error}
        </p>
      )}
    </div>
  )
}
