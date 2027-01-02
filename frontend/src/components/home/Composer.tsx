import { forwardRef, useId } from 'react'
import { ArrowLeft, Plus, SendHorizontal, Users, X } from 'lucide-react'
import type { HomeAgent, HomeFocus } from '@/api/home'
import { AgentAvatar } from '@/components/AgentAvatar'
import { accentOf, agentsCount, fullNameOf } from '@/components/home/people'

/** On a phone's keyboard Return makes a new line; the Send button sends. */
function returnMakesNewLine(): boolean {
  return typeof window.matchMedia === 'function' && window.matchMedia('(pointer: coarse)').matches
}

/**
 * Where everything is asked and told from, and who exactly hears it.
 *
 * Who a message goes to is always written above the box: the one agent, or a
 * chip for each of a group. It changes only when the person changes it.
 */
export const Composer = forwardRef<
  HTMLTextAreaElement,
  {
    focus: HomeFocus
    agents: HomeAgent[]
    text: string
    sending: boolean
    /** Why the last message did not go; its text is back in the box. */
    unsent: string | null
    onType: (text: string) => void
    onSend: () => void
    onFocus: (focus: HomeFocus) => void
    onAddAgents: () => void
    /** Start choosing several agents, from Habitat. */
    onChoose: () => void
  }
>(function Composer({ focus, agents, text, sending, unsent, onType, onSend, onFocus, onAddAgents, onChoose }, box) {
  const id = useId()
  const nobody = focus.mode === 'group' && focus.property_ids.length === 0
  const { label, placeholder } = wording(focus, agents)

  return (
    <form
      className={`home-composer home-composer--${focus.mode}`}
      aria-label="Speak to Habitat"
      onSubmit={(event) => {
        event.preventDefault()
        onSend()
      }}
    >
      <Audience focus={focus} agents={agents} onFocus={onFocus} onAddAgents={onAddAgents} onChoose={onChoose} />

      <div className="home-composer__box">
        <label className="sr-only" htmlFor={id}>
          {label}
        </label>
        <textarea
          id={id}
          ref={box}
          rows={2}
          value={text}
          placeholder={placeholder}
          aria-describedby={`${id}-private`}
          onChange={(event) => onType(event.target.value)}
          onKeyDown={(event) => {
            // Enter sends and Shift+Enter makes a new line, at a desk. A word
            // still being composed (an accent, Japanese) is not sent.
            if (event.key !== 'Enter' || event.shiftKey || event.nativeEvent.isComposing || returnMakesNewLine()) return
            event.preventDefault()
            onSend()
          }}
        />
        <button
          type="submit"
          className="btn btn--primary home-composer__send"
          disabled={text.trim() === '' || sending || nobody}
          aria-busy={sending}
        >
          <SendHorizontal size={17} aria-hidden />
          <span>Send</span>
        </button>
      </div>

      {unsent !== null && (
        <p className="home-error" role="alert">
          Not sent. {unsent} Your text is still here.{' '}
          <button type="submit" className="link-button" disabled={sending}>
            Try again
          </button>
        </p>
      )}
      <p className="home-composer__private" id={`${id}-private`}>
        Private to staff. Nothing reaches a guest unless you confirm it.
      </p>
    </form>
  )
})

function wording(focus: HomeFocus, agents: HomeAgent[]): { label: string; placeholder: string } {
  if (focus.mode === 'habitat') {
    return { label: 'Message to Habitat', placeholder: 'Ask Habitat or tell it what to do…' }
  }

  if (focus.mode === 'agent') {
    const agent = agents.find((one) => one.property_id === focus.property_ids[0])
    if (agent === undefined) return { label: 'Message to this agent', placeholder: 'Ask or tell this agent…' }

    return { label: `Message to ${fullNameOf(agent)}`, placeholder: `Ask or tell ${agent.agent_name ?? 'the agent'} about ${agent.property_name}…` }
  }

  const count = focus.property_ids.length

  return {
    label: `Message to ${agentsCount(count)}`,
    placeholder: count === 0 ? 'Choose the agents first…' : count === 1 ? 'Ask or tell this agent…' : `Ask or tell these ${count} agents…`,
  }
}

/** Who hears this, and the ways to change it. */
function Audience({
  focus,
  agents,
  onFocus,
  onAddAgents,
  onChoose,
}: {
  focus: HomeFocus
  agents: HomeAgent[]
  onFocus: (focus: HomeFocus) => void
  onAddAgents: () => void
  onChoose: () => void
}) {
  const back = (
    <button
      type="button"
      className="btn btn--sm btn--ghost"
      onClick={() => onFocus({ mode: 'habitat', property_ids: [], record: null })}
    >
      <ArrowLeft size={14} aria-hidden /> Back to Habitat
    </button>
  )
  const add = (
    <button type="button" className="btn btn--sm btn--ghost" onClick={onAddAgents}>
      <Plus size={14} aria-hidden /> Add agents
    </button>
  )
  const record = focus.record !== null && (
    <span className="home-audience__record">
      About {focus.record.label}
      <button type="button" aria-label={`Stop talking about ${focus.record.label}`} onClick={() => onFocus({ ...focus, record: null })}>
        <X size={13} aria-hidden />
      </button>
    </span>
  )

  if (focus.mode === 'habitat') {
    if (agents.length < 2) return record === false ? null : <div className="home-audience">{record}</div>

    return (
      <div className="home-audience home-audience--habitat" role="group" aria-label="Who you are talking to">
        <span>
          To <strong>Habitat</strong>, for all {agents.length} properties
        </span>
        {record}
        <span className="home-audience__ways">
          <button type="button" className="btn btn--sm btn--ghost" onClick={onChoose}>
            <Users size={14} aria-hidden /> Choose several agents
          </button>
        </span>
      </div>
    )
  }

  const people = focus.property_ids.map((id) => ({ id, agent: agents.find((one) => one.property_id === id) }))

  if (focus.mode === 'agent') {
    const agent = people[0]?.agent

    return (
      <div
        className="home-audience"
        role="group"
        aria-label="Who you are talking to"
        style={{ '--desk-accent': accentOf(agent) } as React.CSSProperties}
      >
        {agent !== undefined && <AgentAvatar avatar={agent.avatar} url={agent.avatar_url} initial={agent.initial} size={28} />}
        <span className="home-audience__who">
          <strong>{agent?.agent_name ?? 'Agent'}</strong>
          <span>{agent?.property_name ?? 'No longer available to you'}</span>
        </span>
        {record}
        <span className="home-audience__ways">
          {add}
          {back}
        </span>
      </div>
    )
  }

  const count = people.length

  return (
    <div className="home-audience home-audience--group" role="group" aria-label="Who you are talking to">
      {count > 0 && (
        <ul className="home-audience__chips" aria-label="Chosen agents">
          {people.map(({ id, agent }) => (
            <li key={id} style={{ '--desk-accent': accentOf(agent) } as React.CSSProperties}>
              <span>
                <strong>{agent?.agent_name ?? agent?.property_name ?? 'Agent'}</strong>
                {agent === undefined ? ' no longer available to you' : agent.agent_name !== null && ` ${agent.property_name}`}
              </span>
              <button
                type="button"
                aria-label={`Remove ${agent === undefined ? 'this agent' : fullNameOf(agent)}`}
                onClick={() => onFocus({ ...focus, record: null, property_ids: focus.property_ids.filter((other) => other !== id) })}
              >
                <X size={13} aria-hidden />
              </button>
            </li>
          ))}
        </ul>
      )}
      <p className="home-audience__line" aria-live="polite">
        {count === 0
          ? 'Nobody is chosen yet. Pick desks, or add agents.'
          : count === 1
            ? 'Only this agent gets this.'
            : `Only these ${count} agents get this.`}
      </p>
      {record}
      <span className="home-audience__ways">
        {add}
        {back}
      </span>
    </div>
  )
}
