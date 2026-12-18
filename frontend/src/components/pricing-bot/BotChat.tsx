import { useCallback, useId, useLayoutEffect, useRef, useState } from 'react'
import { Eraser, Send, Sparkles } from 'lucide-react'
import {
  failureText,
  useAssistantChat,
  useClearAssistantChat,
  useSendAssistantMessage,
  type AssistantMessage,
  type AssistantScope,
  type SuggestionRun,
} from '@/api/pricingAssistant'
import { QueryState } from '@/components/QueryState'
import { ConfirmDialog } from '@/components/turnovers/host/ConfirmDialog'
import { formatCompact, formatMoment } from '@/lib/datetime'
import { useStickToBottom } from '@/lib/useStickToBottom'
import { MessageText, PRICING_BOT_NAME, PricingBotFace } from './BotFace'
import { runOfMessage } from './format'

/** The questions people ask most, one tap away. */
function quickPrompts(scopeName: string | null): string[] {
  return [
    'What should I change this month?',
    scopeName === null ? 'How are my properties doing?' : `How is ${scopeName} doing?`,
    'Any gap nights?',
    'Weekend prices?',
  ]
}

/** On a phone's keyboard Return makes a new line; the Send button sends. */
function returnMakesNewLine(): boolean {
  return typeof window.matchMedia === 'function' && window.matchMedia('(pointer: coarse)').matches
}

/**
 * The chat with the pricing bot, one thread per person and scope (every
 * property, or one), kept by the server.
 *
 * A reply that carries suggestions puts them in the suggestions list beside
 * the chat, where they are chosen and accepted; the reply itself says how
 * many and can bring that list back later.
 */
export function BotChat({
  scope,
  scopeName,
  activeRunId,
  onSuggestions,
  onReview,
}: {
  scope: AssistantScope
  /** The property's name, or null for every property. */
  scopeName: string | null
  /** The run the suggestions list shows now. */
  activeRunId: string | null
  /** A new reply carried suggestions. */
  onSuggestions: (run: SuggestionRun) => void
  /** "Review and choose" on a reply. */
  onReview: (run: SuggestionRun) => void
}) {
  const id = useId()
  const chat = useAssistantChat(scope)
  const send = useSendAssistantMessage()
  const clear = useClearAssistantChat()
  const [draft, setDraft] = useState('')
  const [confirming, setConfirming] = useState(false)
  const input = useRef<HTMLTextAreaElement>(null)
  const logNode = useRef<HTMLDivElement | null>(null)
  const stick = useStickToBottom<HTMLDivElement>('.pb-msg')
  const log = useCallback(
    (element: HTMLDivElement | null) => {
      logNode.current = element
      const release = stick(element)

      return () => {
        logNode.current = null
        release?.()
      }
    },
    [stick],
  )

  const messages = chat.data?.data.messages ?? []
  const waiting = send.isPending ? send.variables : undefined

  // A message just sent is shown, and the thread stays with it for the answer,
  // even after a long answer left the reader above the end.
  const sending = waiting !== undefined
  useLayoutEffect(() => {
    const element = logNode.current
    if (sending && element !== null) element.scrollTop = element.scrollHeight
  }, [sending])

  const submit = (text: string) => {
    const message = text.trim()
    if (message === '' || send.isPending) return

    setDraft('')
    send.mutate(
      { message, scope },
      {
        onSuccess: (result) => {
          const reply = [...result.data.messages].reverse().find((item) => item.role === 'assistant')
          const run = reply === undefined ? null : runOfMessage(reply)
          if (run !== null) onSuggestions(run)
        },
        // Nothing typed is lost: the message goes back in the box to send again.
        onError: () => setDraft((current) => (current.trim() === '' ? message : current)),
      },
    )
  }

  return (
    <section className="card pb-chat" aria-labelledby={`${id}-title`}>
      <header className="card__header">
        <h2 id={`${id}-title`} className="pb-heading">
          Chat
        </h2>
        {messages.length > 0 && (
          <button
            type="button"
            className="btn btn--ghost btn--sm"
            onClick={() => setConfirming(true)}
            disabled={clear.isPending || send.isPending}
          >
            <Eraser aria-hidden /> Clear chat
          </button>
        )}
      </header>

      <div className="pb-chat__log" ref={log} role="log" aria-label={`Conversation with the ${PRICING_BOT_NAME.toLowerCase()}`}>
        <QueryState isLoading={chat.isLoading} error={chat.error}>
          {messages.length === 0 && waiting === undefined && (
            <div className="pb-chat__intro">
              <PricingBotFace size={40} />
              <p className="small muted">
                Ask how {scopeName ?? 'your properties'} {scopeName === null ? 'are' : 'is'} doing, what to change, or why
                a price is what it is. The answers come from your own bookings, prices and settings. When the bot
                suggests changes, you choose which to accept, and every accepted change can be undone.
              </p>
            </div>
          )}

          {messages.map((message) =>
            message.role === 'user' ? (
              <YourMessage key={message.id} content={message.content} at={message.created_at} />
            ) : (
              <BotMessage
                key={message.id}
                message={message}
                active={message.run_id !== null && message.run_id === activeRunId}
                onReview={onReview}
              />
            ),
          )}

          {waiting !== undefined && waiting.scope === scope && (
            <>
              <YourMessage content={waiting.message} at={null} />
              <div className="pb-msg pb-msg--bot pb-msg--thinking">
                <PricingBotFace size={30} className="pb-msg__face" />
                <div className="pb-msg__bubble">
                  <span className="pb-dots" aria-hidden="true">
                    <i />
                    <i />
                    <i />
                  </span>
                  <span className="small muted">Looking at your numbers</span>
                </div>
              </div>
            </>
          )}
        </QueryState>
      </div>

      {send.isError && (
        <p className="notice notice--error pb-chat__error" role="alert">
          Not sent: {failureText(send.error, 'the bot could not be reached.')} Your message is back in the box.
        </p>
      )}

      <div className="pb-chat__prompts" role="group" aria-label="Quick questions">
        {quickPrompts(scopeName).map((prompt) => (
          <button
            key={prompt}
            type="button"
            className="pb-prompt"
            disabled={send.isPending}
            onClick={() => submit(prompt)}
          >
            {prompt}
          </button>
        ))}
      </div>

      <form
        className="pb-chat__composer"
        onSubmit={(event) => {
          event.preventDefault()
          submit(draft)
          input.current?.focus()
        }}
      >
        <label className="sr-only" htmlFor={`${id}-message`}>
          Message the {PRICING_BOT_NAME.toLowerCase()}
        </label>
        <textarea
          ref={input}
          id={`${id}-message`}
          rows={2}
          value={draft}
          placeholder={scopeName === null ? 'Ask about any property, or all of them' : `Ask about ${scopeName}`}
          onChange={(event) => setDraft(event.target.value)}
          onKeyDown={(event) => {
            // Enter sends and Shift+Enter makes a new line, at a desk. A word
            // still being composed (an accent, Japanese) is not sent.
            if (event.key !== 'Enter' || event.shiftKey || event.nativeEvent.isComposing) return
            if (returnMakesNewLine()) return
            event.preventDefault()
            submit(draft)
          }}
        />
        <button type="submit" className="btn btn--primary pb-chat__send" disabled={draft.trim() === '' || send.isPending}>
          <Send aria-hidden size={16} />
          <span>Send</span>
        </button>
      </form>

      {confirming && (
        <ConfirmDialog
          title="Clear this chat?"
          confirmLabel="Clear chat"
          danger
          busy={clear.isPending}
          onCancel={() => setConfirming(false)}
          onConfirm={() =>
            clear.mutate(scope, {
              onSuccess: () => setConfirming(false),
            })
          }
        >
          <p>
            The messages with the bot about {scopeName ?? 'all properties'} are deleted for you. Accepted suggestions and
            their history stay, and so does every price.
          </p>
          {clear.isError && (
            <p className="field__error small" role="alert">
              {failureText(clear.error, 'The chat could not be cleared.')}
            </p>
          )}
        </ConfirmDialog>
      )}
    </section>
  )
}

function Time({ at }: { at: string | null }) {
  if (at === null) return <span className="pb-msg__time">Sending</span>

  return (
    <time className="pb-msg__time" dateTime={at} title={formatMoment(at)}>
      {formatCompact(at)}
    </time>
  )
}

function YourMessage({ content, at }: { content: string; at: string | null }) {
  return (
    <div className={`pb-msg pb-msg--you${at === null ? ' is-sending' : ''}`}>
      <div className="pb-msg__bubble">
        <span className="sr-only">You: </span>
        <MessageText content={content} />
        <div className="pb-msg__meta">
          <Time at={at} />
        </div>
      </div>
    </div>
  )
}

function BotMessage({
  message,
  active,
  onReview,
}: {
  message: AssistantMessage
  active: boolean
  onReview: (run: SuggestionRun) => void
}) {
  const run = runOfMessage(message)

  return (
    <div className="pb-msg pb-msg--bot">
      <PricingBotFace size={30} className="pb-msg__face" />
      <div className="pb-msg__bubble">
        <div className="pb-msg__meta">
          <strong>{message.author ?? PRICING_BOT_NAME}</strong>
          <Time at={message.created_at} />
        </div>
        <MessageText content={message.content} />

        {run !== null && (
          <div className="pb-msg__suggestions">
            <p className="pb-msg__suggestions-title">
              <Sparkles aria-hidden size={14} />
              {run.suggestions.length === 1 ? '1 suggestion' : `${run.suggestions.length} suggestions`}
            </p>
            <ul>
              {run.suggestions.slice(0, 3).map((suggestion) => (
                <li key={suggestion.id}>{suggestion.title}</li>
              ))}
            </ul>
            {run.suggestions.length > 3 && <p className="small faint">And {run.suggestions.length - 3} more.</p>}
            {run.expired === true && (
              <p className="small muted">These have expired: ask again, or get fresh suggestions, to accept any.</p>
            )}
            <button type="button" className="btn btn--sm" onClick={() => onReview(run)}>
              {active ? 'Show in the list' : run.expired === true ? 'Show them' : 'Review and choose'}
            </button>
          </div>
        )}
      </div>
    </div>
  )
}
