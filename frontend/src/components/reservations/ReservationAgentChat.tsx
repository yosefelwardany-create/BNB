import { useEffect, useId, useRef, useState, type KeyboardEvent } from 'react'
import { createPortal } from 'react-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Lock, Send, ShieldAlert, X } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { AgentAnswer, AgentHubEntry, Reservation } from '@/api/types'
import { AgentAvatar } from '@/components/AgentAvatar'
import { AgentReply } from '@/components/AgentReply'
import { formatDateRange } from '@/lib/format'

/**
 * A small, private chat with a property's agent about one booking.
 *
 * The owner asks; the agent answers from the booking (dates, guests, status,
 * money), the guest's recent messages about it and what it knows about the
 * property. The server puts all of that together for a manager's question
 * that names a booking, so this only has to name the booking.
 *
 * Nothing here reaches the guest, and the panel says so where it cannot be
 * missed: the same endpoint answers guests' questions elsewhere, and a person
 * looking at a guest's words beside a reply box will reasonably wonder.
 */
export function ReservationAgentChat({
  reservation,
  agent,
  onClose,
}: {
  reservation: Reservation
  agent: AgentHubEntry
  onClose: () => void
}) {
  const queryClient = useQueryClient()
  const title = useId()
  const named = agent.name ?? 'The agent'
  const guest = reservation.guest?.display_name ?? 'this guest'
  const place = reservation.property?.display_name ?? reservation.property?.name ?? agent.property.name
  const connection = reservation.property?.agent

  const [question, setQuestion] = useState('')
  const [thread, setThread] = useState<Turn[]>([])

  const panel = useRef<HTMLElement>(null)
  const input = useRef<HTMLTextAreaElement>(null)
  const end = useRef<HTMLDivElement>(null)

  // Into the box, because the only reason to open this is to type in it; and
  // back to whatever opened it when it closes, so a keyboard user carries on
  // from the card they were on.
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
      api.post<{ data: { answer: AgentAnswer; was_sent: false } }>(`properties/${reservation.property_id}/agent/ask`, {
        question: asked,
        audience: 'operator',
        reservation_id: reservation.id,
        history: historyOf(thread),
      }),
    onSuccess: (result, asked) => {
      // A manager's question is kept as a note for later chats about the
      // property, which the property's full chat lists.
      void queryClient.invalidateQueries({ queryKey: ['agent-memories', reservation.property_id] })
      void queryClient.invalidateQueries({ queryKey: ['agent-actions', reservation.property_id] })
      setThread((current) => [...current, { you: asked, answer: result.data.answer }])
      setQuestion('')
    },
  })

  useEffect(() => {
    end.current?.scrollIntoView({ block: 'end' })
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
        aria-labelledby={title}
        onClick={(event) => event.stopPropagation()}
        onKeyDown={keepFocusInside}
      >
        <header className="res-chat__header">
          <AgentAvatar avatar={agent.avatar} url={agent.avatar_url} initial={agent.initial} size={36} />
          <div className="res-chat__heading">
            <h2 id={title} className="res-chat__title">
              Ask {agent.name ?? 'the agent'} about {guest}’s booking
            </h2>
            <div className="small faint res-chat__subtitle">
              {formatDateRange(reservation.stay.check_in_date, reservation.stay.check_out_date)} · {place}
            </div>
          </div>
          <button type="button" className="btn btn--sm btn--ghost" onClick={onClose} aria-label="Close">
            <X size={16} aria-hidden />
          </button>
        </header>

        <p className="res-chat__private">
          <Lock size={14} aria-hidden /> Only you see this; nothing is sent to the guest.
        </p>

        <div className="res-chat__body chat" aria-live="polite">
          {connection?.is_simulated === true && (
            <p className="notice notice--warning" role="status">
              {connection.connection_message ?? 'Demo mode: replies are simulated.'}
            </p>
          )}

          {thread.length === 0 && !ask.isPending && (
            <div className="res-chat__intro small muted">
              <p>
                {named} reads this booking, the guest’s recent messages and what it knows about {place}, and
                answers you here.
              </p>
              <div className="res-chat__suggestions">
                {SUGGESTIONS.map((suggestion) => (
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
                {named} is reading the booking…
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
              placeholder="Has the guest said when they arrive?"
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
          <Link className="small faint" to={`/agent?property=${encodeURIComponent(reservation.property_id)}`}>
            {agent.name === null ? 'Agent settings' : `${agent.name}’s settings`}
          </Link>
        </footer>
      </aside>
    </div>,
    document.body,
  )
}

const SUGGESTIONS = ['What has the guest asked for so far?', 'Is anything still owed on this booking?']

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
