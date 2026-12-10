import { useEffect, useId, useRef, useState, type KeyboardEvent, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Lock, Send, ShieldAlert, X } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { AgentAnswer, AgentHubEntry } from '@/api/types'
import { AgentAvatar } from '@/components/AgentAvatar'
import { AgentReply } from '@/components/AgentReply'

/**
 * A small, private chat with a property's agent about one thing: a booking,
 * from its card, or a guest, from the Guests list.
 *
 * The owner asks; the agent answers from what the server puts together for a
 * manager's question that names its subject (a booking's dates and thread, or
 * a guest's stays, messages and notes), so this only has to name the subject.
 *
 * Nothing here reaches the guest, and the panel says so where it cannot be
 * missed: the same endpoint answers guests' questions elsewhere, and a person
 * looking at a guest's words beside a reply box will reasonably wonder.
 *
 * Focus moves into the box when it opens, Tab stays inside, Escape closes it
 * and focus goes back to whatever opened it. On a phone it is a sheet from the
 * bottom of the screen.
 */

/** What the chat is about, exactly as the ask endpoint takes it. */
export type AgentChatSubject = { reservation_id: string } | { guest_id: string }

export function AgentChat({
  agent,
  propertyId,
  subject,
  title,
  subtitle,
  intro,
  waiting,
  placeholder,
  suggestions,
  simulated,
  onClose,
}: {
  agent: AgentHubEntry
  propertyId: string
  subject: AgentChatSubject
  /** The dialog's name: "Ask Clara about Marta’s booking". */
  title: string
  subtitle: ReactNode
  /** Said before the first question: what the agent reads to answer. */
  intro: string
  /** Said while an answer is on its way. */
  waiting: string
  placeholder: string
  suggestions: string[]
  /** The property's connection, when it is a demo whose replies are simulated. */
  simulated?: { is_simulated?: boolean; connection_message?: string | null } | null
  onClose: () => void
}) {
  const queryClient = useQueryClient()
  const heading = useId()

  const [question, setQuestion] = useState('')
  const [thread, setThread] = useState<Turn[]>([])

  const panel = useRef<HTMLElement>(null)
  const input = useRef<HTMLTextAreaElement>(null)
  const end = useRef<HTMLDivElement>(null)

  // Into the box, because the only reason to open this is to type in it; and
  // back to whatever opened it when it closes, so a keyboard user carries on
  // from the card or row they were on.
  useEffect(() => {
    const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null
    input.current?.focus()

    return () => opener?.focus()
  }, [])

  // Escape closes, like every other overlay in the product.
  useEffect(() => {
    function onKey(event: globalThis.KeyboardEvent) {
      if (event.key === 'Escape') onClose()
    }

    document.addEventListener('keydown', onKey)

    return () => document.removeEventListener('keydown', onKey)
  }, [onClose])

  const ask = useMutation({
    mutationFn: (asked: string) =>
      api.post<{ data: { answer: AgentAnswer; was_sent: false } }>(`properties/${propertyId}/agent/ask`, {
        question: asked,
        audience: 'operator',
        ...subject,
        history: historyOf(thread),
      }),
    onSuccess: (result, asked) => {
      // A manager's question is kept as a note for later chats about the
      // property, which the property's full chat lists.
      void queryClient.invalidateQueries({ queryKey: ['agent-memories', propertyId] })
      void queryClient.invalidateQueries({ queryKey: ['agent-actions', propertyId] })
      setThread((current) => [...current, { you: asked, answer: result.data.answer }])
      setQuestion('')
    },
  })

  useEffect(() => {
    end.current?.scrollIntoView?.({ block: 'end' })
  }, [thread.length, ask.isPending])

  function send(asked = question.trim()) {
    if (asked.length < 2 || ask.isPending) return

    ask.mutate(asked)
  }

  // Tab stays inside while it is open; the page behind is covered.
  function keepFocusInside(event: KeyboardEvent) {
    if (event.key !== 'Tab') return

    const stops = Array.from(
      panel.current?.querySelectorAll<HTMLElement>('a[href], button:not([disabled]), textarea:not([disabled])') ?? [],
    )
    const first = stops[0]
    const last = stops[stops.length - 1]

    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault()
      last?.focus()
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault()
      first?.focus()
    }
  }

  return createPortal(
    <div className="res-chat-backdrop" role="presentation" onClick={onClose}>
      <aside
        ref={panel}
        className="res-chat"
        role="dialog"
        aria-modal="true"
        aria-labelledby={heading}
        onClick={(event) => event.stopPropagation()}
        onKeyDown={keepFocusInside}
      >
        <header className="res-chat__header">
          <AgentAvatar avatar={agent.avatar} url={agent.avatar_url} initial={agent.initial} size={36} />
          <div className="res-chat__heading">
            <h2 id={heading} className="res-chat__title">
              {title}
            </h2>
            <div className="small faint res-chat__subtitle">{subtitle}</div>
          </div>
          <button type="button" className="btn btn--sm btn--ghost" onClick={onClose} aria-label="Close">
            <X size={16} aria-hidden />
          </button>
        </header>

        <p className="res-chat__private">
          <Lock size={14} aria-hidden /> Only you see this; nothing is sent to the guest.
        </p>

        <div className="res-chat__body chat" aria-live="polite">
          {simulated?.is_simulated === true && (
            <p className="notice notice--warning" role="status">
              {simulated.connection_message ?? 'Demo mode: replies are simulated.'}
            </p>
          )}

          {thread.length === 0 && !ask.isPending && (
            <div className="res-chat__intro small muted">
              <p>{intro}</p>
              <div className="res-chat__suggestions">
                {suggestions.map((suggestion) => (
                  <button key={suggestion} type="button" className="res-chat__suggestion" onClick={() => send(suggestion)}>
                    {suggestion}
                  </button>
                ))}
              </div>
            </div>
          )}

          {thread.map((turn, index) => (
            <div key={index} className="stack">
              <p className="chat__you">{turn.you}</p>
              <div className="chat__them">
                <AgentReply text={turn.answer.reply} />
                {turn.answer.is_simulated && <p className="small muted">Simulated reply</p>}
                {turn.answer.held_because !== null && (
                  <p className="small muted">
                    <ShieldAlert size={13} aria-hidden /> {turn.answer.held_because}
                  </p>
                )}
              </div>
            </div>
          ))}

          {ask.isPending && (
            <div className="stack">
              <p className="chat__you">{ask.variables}</p>
              <p className="chat__them chat__them--waiting small muted" role="status">
                {waiting}
              </p>
            </div>
          )}

          {ask.error !== null && (
            <p className="field__error small" role="alert">
              {ask.error instanceof ApiError ? ask.error.message : 'That could not be asked.'}
            </p>
          )}

          <div ref={end} />
        </div>

        <footer className="res-chat__footer">
          <form
            className="chat__composer row"
            onSubmit={(event) => {
              event.preventDefault()
              send()
            }}
          >
            <textarea
              ref={input}
              rows={2}
              value={question}
              maxLength={2000}
              placeholder={placeholder}
              aria-label={`Your question for ${agent.name ?? 'the agent'}`}
              onChange={(event) => setQuestion(event.target.value)}
              // Enter sends, Shift+Enter makes a new line, as in every chat box.
              onKeyDown={(event) => {
                if (event.key === 'Enter' && !event.shiftKey) {
                  event.preventDefault()
                  send()
                }
              }}
            />
            <button
              type="submit"
              className="btn btn--primary"
              disabled={ask.isPending || question.trim().length < 2}
              aria-label="Send"
            >
              <Send size={16} aria-hidden />
            </button>
          </form>
          <Link className="small faint" to={`/agent?property=${encodeURIComponent(propertyId)}`}>
            {agent.name === null ? 'Agent settings' : `${agent.name}’s settings`}
          </Link>
        </footer>
      </aside>
    </div>,
    document.body,
  )
}

interface Turn {
  you: string
  answer: AgentAnswer
}

/**
 * Both halves of every earlier turn, so a follow-up ("and what did we tell
 * her?") means what it says. The server takes at most twenty entries.
 */
function historyOf(thread: Turn[]): { role: 'guest' | 'host'; body: string }[] {
  return thread.slice(-10).flatMap((turn) => [
    { role: 'guest' as const, body: turn.you.slice(0, 2000) },
    { role: 'host' as const, body: turn.answer.reply.slice(0, 2000) },
  ])
}
