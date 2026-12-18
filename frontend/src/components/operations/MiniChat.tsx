import { useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type CSSProperties, type FormEvent, type KeyboardEvent, type ReactNode, type RefObject } from 'react'
import { createPortal } from 'react-dom'
import { LoaderCircle, Send, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import { botDisplayName, useCardChat, useSendCardChat, type AgentRef, type BoardCard } from '@/api/operationsBoard'
import { AgentAvatar } from '@/components/AgentAvatar'
import { AgentReply } from '@/components/AgentReply'
import { useMediaQuery } from '@/components/inbox/guestSidebarState'
import { isFocusVisible, PHONE_QUERY } from '@/components/operations/cardFacts'
import {
  chatKey,
  CLOSE_DELAY,
  findAnchor,
  MiniChatContext,
  OPEN_DELAY,
  placePopover,
  useMiniChat,
  type ChatTarget,
  type MiniChatControls,
} from '@/components/operations/miniChatContext'

interface OpenChat extends ChatTarget {
  key: string
  /** Opened on purpose (pressed, tapped, or the focus went in): only closed on purpose. */
  pinned: boolean
  /** Raised by every press or tap, to move the focus into the box. */
  focusRequest: number
}

/**
 * The board's mini chat: one small chat with one bot about one card, opened
 * from the bot's face on the card or in the card's panel.
 *
 * On a computer it floats beside the face. Pointing at the face opens it
 * after a moment (passing over does nothing), and it waits a moment after the
 * pointer leaves so it can be reached. Pressing the face, or tabbing to it and
 * pressing Enter, opens it with the focus in its box. On a phone there is no
 * pointing: a tap opens it as a sheet from the bottom.
 *
 * Escape, the close button or a press anywhere else closes it, and the focus
 * goes back to the face it came from.
 */
export function MiniChatProvider({ children }: { children: ReactNode }) {
  const phone = useMediaQuery(PHONE_QUERY)
  const [open, setOpen] = useState<OpenChat | null>(null)
  const openTimer = useRef<number | undefined>(undefined)
  const closeTimer = useRef<number | undefined>(undefined)
  const requests = useRef(0)
  const current = useRef<OpenChat | null>(null)
  // The face the focus was just handed back to on closing, which must not
  // take that as a reason to open its preview again.
  const quiet = useRef<string | null>(null)
  const popover = useRef<HTMLDivElement | null>(null)

  useEffect(() => {
    current.current = open
  }, [open])

  useEffect(
    () => () => {
      window.clearTimeout(openTimer.current)
      window.clearTimeout(closeTimer.current)
    },
    [],
  )

  const controls = useMemo<Omit<MiniChatControls, 'openKey'>>(() => {
    function stopOpening() {
      window.clearTimeout(openTimer.current)
      openTimer.current = undefined
    }

    function stopClosing() {
      window.clearTimeout(closeTimer.current)
      closeTimer.current = undefined
    }

    function preview(target: ChatTarget, key: string) {
      stopClosing()
      stopOpening()
      openTimer.current = window.setTimeout(() => {
        openTimer.current = undefined
        // A chat somebody is using is not replaced by a face they pointed at.
        setOpen((now) => (now !== null && (now.pinned || now.key === key) ? now : { ...target, key, pinned: false, focusRequest: 0 }))
      }, OPEN_DELAY)
    }

    function leave(key: string | null) {
      stopOpening()
      stopClosing()
      closeTimer.current = window.setTimeout(() => {
        closeTimer.current = undefined
        setOpen((now) => (now !== null && !now.pinned && (key === null || now.key === key) ? null : now))
      }, CLOSE_DELAY)
    }

    return {
      hoverStart: preview,
      focusStart: (target, key) => {
        if (quiet.current === key) {
          quiet.current = null
          return
        }
        preview(target, key)
      },
      hoverEnd: (key) => leave(key),
      blur: (key, next) => {
        if (quiet.current === key) quiet.current = null
        if (next instanceof Node && popover.current?.contains(next)) return
        leave(key)
      },
      openNow: (target, key) => {
        stopOpening()
        stopClosing()
        requests.current += 1
        const request = requests.current
        setOpen((now) =>
          now !== null && now.key === key && now.pinned ? null : { ...target, key, pinned: true, focusRequest: request },
        )
      },
      close: (returnFocus) => {
        stopOpening()
        stopClosing()
        const key = current.current?.key ?? null
        current.current = null
        setOpen(null)
        if (returnFocus && key !== null) {
          quiet.current = key
          findAnchor(key)?.focus()
        }
      },
    }
  }, [])

  const extra = useMemo(
    () => ({
      enter: () => {
        window.clearTimeout(closeTimer.current)
        closeTimer.current = undefined
      },
      leave: () => {
        window.clearTimeout(closeTimer.current)
        closeTimer.current = window.setTimeout(() => {
          closeTimer.current = undefined
          setOpen((now) => (now !== null && !now.pinned ? null : now))
        }, CLOSE_DELAY)
      },
      pin: () => setOpen((now) => (now !== null && !now.pinned ? { ...now, pinned: true } : now)),
    }),
    [],
  )

  const openKey = open?.key ?? null
  const value = useMemo<MiniChatControls>(() => ({ ...controls, openKey }), [controls, openKey])

  // Escape closes the chat before anything under it (the card's panel) hears
  // it, and a press outside it closes it. On a phone the sheet's backdrop
  // takes the press instead, so the card under it is not pressed too.
  useEffect(() => {
    if (openKey === null) return

    function onKey(event: globalThis.KeyboardEvent) {
      if (event.key !== 'Escape') return

      event.preventDefault()
      event.stopPropagation()

      const focused = document.activeElement
      const anchor = openKey === null ? null : findAnchor(openKey)
      const inside = focused !== null && (popover.current?.contains(focused) === true || anchor?.contains(focused) === true)
      controls.close(inside)
    }

    function onPointerDown(event: PointerEvent) {
      const target = event.target
      if (!(target instanceof Node)) return
      if (popover.current?.contains(target)) return
      if (openKey !== null && findAnchor(openKey)?.contains(target)) return

      controls.close(false)
    }

    window.addEventListener('keydown', onKey, true)
    if (!phone) document.addEventListener('pointerdown', onPointerDown, true)

    return () => {
      window.removeEventListener('keydown', onKey, true)
      document.removeEventListener('pointerdown', onPointerDown, true)
    }
  }, [openKey, phone, controls])

  return (
    <MiniChatContext.Provider value={value}>
      {children}
      {open !== null && (
        <ChatPopover
          key={open.key}
          chat={open}
          phone={phone}
          popoverRef={popover}
          onClose={controls.close}
          onEnter={extra.enter}
          onLeave={extra.leave}
          onPin={extra.pin}
        />
      )}
    </MiniChatContext.Provider>
  )
}

/**
 * A bot's face that opens the mini chat about a card. `slot` says where it is
 * drawn, so the same bot on the card and in the card's panel are two faces.
 */
export function BotAvatarButton({
  card,
  agent,
  slot,
  size = 28,
  showName = false,
}: {
  card: BoardCard
  agent: AgentRef
  slot: string
  size?: number
  showName?: boolean
}) {
  const chat = useMiniChat()
  const key = chatKey(slot, card.id, agent.id)
  const expanded = chat?.openKey === key
  const target: ChatTarget = { card, agent }
  const ring = agent.color ? ({ '--ops-bot-ring': agent.color } as CSSProperties) : undefined

  return (
    <button
      type="button"
      className={['ops-bot', showName ? 'ops-bot--named' : '', expanded ? 'is-open' : ''].filter(Boolean).join(' ')}
      style={ring}
      data-chat-key={key}
      aria-label={`Chat with ${showName ? agent.name : botDisplayName(agent)} about ${card.title}`}
      aria-haspopup="dialog"
      aria-expanded={expanded}
      draggable={false}
      onPointerEnter={(event) => {
        // Only a mouse points. A finger's tap is a press, handled below; and
        // a face passed over while dragging a card is not being pointed at.
        if (event.pointerType === 'mouse' && event.buttons === 0) chat?.hoverStart(target, key)
      }}
      onPointerLeave={(event) => {
        if (event.pointerType === 'mouse') chat?.hoverEnd(key)
      }}
      onFocus={(event) => {
        if (isFocusVisible(event.currentTarget)) chat?.focusStart(target, key)
      }}
      onBlur={(event) => chat?.blur(key, event.relatedTarget)}
      onClick={(event) => {
        event.stopPropagation()
        chat?.openNow(target, key)
      }}
    >
      <AgentAvatar avatar={agent.avatar} url={agent.avatar_url} initial={agent.initials} size={size} />
      {showName && (
        <span className="ops-bot__name">
          <span className="strong">{agent.name}</span>
          {agent.property_name !== null && <span className="small faint">{agent.property_name}</span>}
        </span>
      )}
    </button>
  )
}

/** The widest and tallest the floating chat gets. */
const WIDTH = 340
const HEIGHT = 400

function ChatPopover({
  chat,
  phone,
  popoverRef,
  onClose,
  onEnter,
  onLeave,
  onPin,
}: {
  chat: OpenChat
  phone: boolean
  popoverRef: RefObject<HTMLDivElement | null>
  onClose: (returnFocus: boolean) => void
  onEnter: () => void
  onLeave: () => void
  onPin: () => void
}) {
  const { card, agent } = chat
  const name = botDisplayName(agent)
  const history = useCardChat(card.id, agent.id, true)
  const send = useSendCardChat(card.id, agent.id)
  const [draft, setDraft] = useState('')
  const input = useRef<HTMLInputElement>(null)
  const body = useRef<HTMLDivElement>(null)
  const titleId = useId()

  const messages = history.data?.data.messages ?? []

  // Beside the face, on screen. Moved with the page while somebody is using
  // it; a preview nobody has reached yet goes away when the page moves.
  useLayoutEffect(() => {
    if (phone) return

    const element = popoverRef.current
    if (element === null) return

    function place() {
      const anchor = findAnchor(chat.key)
      if (anchor === null || element === null) return

      const viewport = { width: window.innerWidth, height: window.innerHeight }
      const size = { width: Math.min(WIDTH, viewport.width - 16), height: Math.min(HEIGHT, viewport.height - 16) }
      const spot = placePopover(anchor.getBoundingClientRect(), size, viewport)

      element.style.left = `${spot.left}px`
      element.style.top = `${spot.top}px`
      element.style.width = `${size.width}px`
      element.style.height = `${size.height}px`
      element.dataset.side = spot.side
    }

    place()

    let frame = 0
    function onMove() {
      if (!chat.pinned) {
        onClose(false)
        return
      }
      window.cancelAnimationFrame(frame)
      frame = window.requestAnimationFrame(place)
    }

    function onResize() {
      window.cancelAnimationFrame(frame)
      frame = window.requestAnimationFrame(place)
    }

    window.addEventListener('scroll', onMove, true)
    window.addEventListener('resize', onResize)

    return () => {
      window.cancelAnimationFrame(frame)
      window.removeEventListener('scroll', onMove, true)
      window.removeEventListener('resize', onResize)
    }
  }, [chat.key, chat.pinned, phone, popoverRef, onClose])

  // Opened by a press or a tap: straight into the box.
  useEffect(() => {
    if (chat.focusRequest > 0) input.current?.focus()
  }, [chat.focusRequest])

  // The newest exchange in view. An answer is read from its start, so the
  // question it answers goes to the top of the box; while the bot is still
  // thinking, or after a question, the bottom is shown.
  const lastRole = messages[messages.length - 1]?.role
  useEffect(() => {
    const element = body.current
    if (element === null) return

    const asked = element.querySelectorAll<HTMLElement>('.chat__you')
    const question = asked[asked.length - 1]
    if (!send.isPending && lastRole === 'assistant' && question !== undefined) {
      element.scrollTop += question.getBoundingClientRect().top - element.getBoundingClientRect().top - 12
    } else {
      element.scrollTop = element.scrollHeight
    }
  }, [messages.length, lastRole, send.isPending])

  function submit(event: FormEvent) {
    event.preventDefault()

    const message = draft.trim()
    if (message === '' || send.isPending) return

    setDraft('')
    send.mutate(message, {
      // Given back to type again rather than lost.
      onError: () => setDraft((now) => (now === '' ? message : now)),
    })
  }

  // The focus stays in the chat until it is closed.
  function keepFocusInside(event: KeyboardEvent<HTMLDivElement>) {
    if (event.key !== 'Tab') return

    const focusable = Array.from(
      event.currentTarget.querySelectorAll<HTMLElement>('button:not(:disabled), input:not(:disabled), a[href], [tabindex]:not([tabindex="-1"])'),
    )
    const first = focusable[0]
    const last = focusable[focusable.length - 1]
    if (first === undefined || last === undefined) return

    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault()
      last.focus()
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault()
      first.focus()
    }
  }

  const failed = send.error
  const loadFailed = history.error

  const panel = (
    <div
      ref={popoverRef}
      className={phone ? 'ops-chat ops-chat--sheet' : 'ops-chat'}
      role="dialog"
      aria-modal={phone ? true : undefined}
      aria-labelledby={titleId}
      onPointerEnter={(event) => {
        if (event.pointerType === 'mouse') onEnter()
      }}
      onPointerLeave={(event) => {
        if (event.pointerType === 'mouse') onLeave()
      }}
      onFocus={onPin}
      onPointerDown={onPin}
      onKeyDown={keepFocusInside}
    >
      <header className="ops-chat__header">
        <AgentAvatar avatar={agent.avatar} url={agent.avatar_url} initial={agent.initials} size={28} />
        <div className="ops-chat__who" id={titleId}>
          <strong className="truncate">{name}</strong>{' '}
          <span className="small faint truncate">
            <span className="sr-only">Chat about </span>
            {card.title}
          </span>
        </div>
        <button type="button" className="btn btn--ghost btn--sm ops-chat__close" aria-label="Close chat" onClick={() => onClose(true)}>
          <X size={16} aria-hidden />
        </button>
      </header>

      <div className="ops-chat__body" ref={body} aria-live="polite">
        {history.isLoading && (
          <p className="ops-chat__status small muted">
            <LoaderCircle size={14} className="ops-spin" aria-hidden /> Loading the chat
          </p>
        )}

        {loadFailed !== null && (
          <p className="field__error small" role="alert">
            {loadFailed instanceof ApiError ? loadFailed.message : 'The chat could not be loaded.'}
          </p>
        )}

        {!history.isLoading && messages.length === 0 && !send.isPending && (
          <p className="small muted">
            Ask {name} about this card: what changed, why, or what to do next. It answers from the card, its
            booking and its conversation.
          </p>
        )}

        {messages.map((message, index) =>
          message.role === 'user' ? (
            <p key={`${index}-${message.at}`} className="chat__you">
              {message.content}
            </p>
          ) : (
            <div key={`${index}-${message.at}`} className="chat__them">
              <AgentReply text={message.content} />
            </div>
          ),
        )}

        {send.isPending && (
          <>
            <p className="chat__you">{send.variables}</p>
            <p className="chat__them chat__them--waiting ops-chat__thinking small muted" role="status">
              {name} is thinking
              <span className="ops-chat__dots" aria-hidden />
            </p>
          </>
        )}

        {failed !== null && (
          <p className="field__error small" role="alert">
            {failed instanceof ApiError ? failed.message : 'That could not be sent. Try again.'}
          </p>
        )}
      </div>

      <form className="ops-chat__form" onSubmit={submit}>
        <input
          ref={input}
          type="text"
          value={draft}
          onChange={(event) => setDraft(event.target.value)}
          placeholder="Ask about this card"
          aria-label={`Message ${name}`}
          autoComplete="off"
          enterKeyHint="send"
        />
        <button type="submit" className="btn btn--primary ops-chat__send" disabled={draft.trim() === '' || send.isPending} aria-busy={send.isPending || undefined}>
          {send.isPending ? <LoaderCircle size={15} className="ops-spin" aria-hidden /> : <Send size={15} aria-hidden />}
          Send
        </button>
      </form>
      <p className="ops-chat__note small faint">Only your team sees this chat. Nothing is sent to guests.</p>
    </div>
  )

  return createPortal(
    phone ? (
      <div
        className="ops-chat-backdrop"
        role="presentation"
        onClick={(event) => {
          if (event.target === event.currentTarget) onClose(true)
        }}
      >
        {panel}
      </div>
    ) : (
      panel
    ),
    document.body,
  )
}
