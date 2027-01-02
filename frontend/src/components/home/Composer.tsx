import { forwardRef, useId, type CSSProperties } from 'react'
import { ArrowUp, Plus, Users, X } from 'lucide-react'
import type { HomeAgent, HomeFocus } from '@/api/home'
import { Bot } from '@/components/home/Bot'
import { accentOf, agentsCount, fullNameOf, HABITAT } from '@/components/home/people'

/** On a phone's keyboard Return makes a new line; the Send button sends. */
function returnMakesNewLine(): boolean {
  return typeof window.matchMedia === 'function' && window.matchMedia('(pointer: coarse)').matches
}

/**
 * Where everything is asked and told from, and who exactly hears it.
 *
 * Who a message goes to is always written in the box itself: Habitat, or a
 * chip for each agent. It changes only when the person changes it.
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
    /** Start choosing several agents, or go on choosing. */
    onAddAgents: () => void
    /** Somebody pressed into the box to write. */
    onStart: () => void
  }
>(function Composer({ focus, agents, text, sending, unsent, onType, onSend, onFocus, onAddAgents, onStart }, box) {
  const id = useId()
  const nobody = focus.mode === 'group' && focus.property_ids.length === 0
  const { label, placeholder } = wording(focus, agents)

  return (
    <form
      className="home-composer"
      aria-label="Speak to Habitat"
      onSubmit={(event) => {
        event.preventDefault()
        onSend()
      }}
    >
      <div className="home-composer__box">
        <Audience focus={focus} agents={agents} onFocus={onFocus} />

        <label className="sr-only" htmlFor={id}>
          {label}
        </label>
        <textarea
          id={id}
          ref={box}
          rows={1}
          value={text}
          placeholder={placeholder}
          aria-describedby={`${id}-private`}
          onPointerDown={onStart}
          onChange={(event) => onType(event.target.value)}
          onKeyDown={(event) => {
            // Enter sends and Shift+Enter makes a new line, at a desk. A word
            // still being composed (an accent, Japanese) is not sent.
            if (event.key !== 'Enter' || event.shiftKey || event.nativeEvent.isComposing || returnMakesNewLine()) return
            event.preventDefault()
            onSend()
          }}
        />

        <div className="home-composer__foot">
          {agents.length > 1 && (
            <button type="button" className="home-quiet" onClick={onAddAgents}>
              {focus.mode === 'habitat' ? <Users size={15} aria-hidden /> : <Plus size={15} aria-hidden />}
              {focus.mode === 'habitat' ? 'Choose agents' : 'Add agents'}
            </button>
          )}
          {focus.mode !== 'habitat' && (
            <button type="button" className="home-quiet" onClick={() => onFocus(HABITAT)}>
              Back to Habitat
            </button>
          )}
          <button
            type="submit"
            className="home-send"
            aria-label="Send"
            disabled={text.trim() === '' || sending || nobody}
            aria-busy={sending}
          >
            <ArrowUp size={19} strokeWidth={2.4} aria-hidden />
          </button>
        </div>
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

    return { label: `Message to ${fullNameOf(agent)}`, placeholder: `Ask or tell ${agent.agent_name ?? 'the agent'}…` }
  }

  const count = focus.property_ids.length

  return {
    label: `Message to ${agentsCount(count)}`,
    placeholder: count === 0 ? 'Choose the agents first…' : count === 1 ? 'Ask or tell this agent…' : `Ask or tell these ${count} agents…`,
  }
}

/** Who hears this, and a way to take each of them out. */
function Audience({ focus, agents, onFocus }: { focus: HomeFocus; agents: HomeAgent[]; onFocus: (focus: HomeFocus) => void }) {
  const count = focus.property_ids.length

  return (
    <div className="home-audience" role="group" aria-label="Who you are talking to">
      {focus.mode === 'habitat' ? (
        <span className="home-audience__habitat">
          To <strong>Habitat</strong>
          {agents.length > 1 && `, for all ${agents.length} properties`}
        </span>
      ) : (
        <ul className="home-audience__chips" aria-label="Chosen agents">
          {focus.property_ids.map((id) => {
            const agent = agents.find((one) => one.property_id === id)

            return (
              <li key={id} className="home-chip" style={{ '--agent': accentOf(agent) } as CSSProperties}>
                {agent !== undefined && <Bot agent={agent} size={25} still />}
                <span>
                  <strong>{agent?.agent_name ?? agent?.property_name ?? 'Agent'}</strong>
                  {agent === undefined ? ' no longer available to you' : agent.agent_name !== null && ` ${agent.property_name}`}
                </span>
                {focus.mode === 'group' && (
                  <button
                    type="button"
                    className="home-x"
                    aria-label={`Remove ${agent === undefined ? 'this agent' : fullNameOf(agent)}`}
                    onClick={() => onFocus({ ...focus, record: null, property_ids: focus.property_ids.filter((other) => other !== id) })}
                  >
                    <X size={13} aria-hidden />
                  </button>
                )}
              </li>
            )
          })}
        </ul>
      )}
      {focus.record !== null && (
        <span className="home-chip home-chip--record">
          About {focus.record.label}
          <button
            type="button"
            className="home-x"
            aria-label={`Stop talking about ${focus.record.label}`}
            onClick={() => onFocus({ ...focus, record: null })}
          >
            <X size={13} aria-hidden />
          </button>
        </span>
      )}
      {focus.mode === 'group' && (
        <p className="home-audience__line" aria-live="polite">
          {count === 0
            ? 'Nobody is chosen yet. Press the bots you want.'
            : count === 1
              ? 'Only this agent gets this.'
              : `Only these ${count} agents get this.`}
        </p>
      )}
    </div>
  )
}
