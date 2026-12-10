import { useEffect, useId, useRef, useState, type CSSProperties } from 'react'
import { createPortal } from 'react-dom'
import { Link } from 'react-router-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Check, CircleCheck, CircleX, MessageCircle, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import type {
  AgentApprovalItem,
  AgentHubEntry,
  AgentNotableBlock,
  AgentSwitchKey,
  AgentSwitchResult,
  AgentThreadItem,
} from '@/api/types'
import { AgentAvatar } from '@/components/AgentAvatar'
import {
  STATUS,
  agentName,
  invalidateAgents,
  needsHelpLink,
  sectionLink,
  switchAgents,
  threadLink,
  waitingCount,
} from '@/lib/agentHub'
import { formatCompact } from '@/lib/datetime'

/**
 * Every agent, as a row of characters.
 *
 * The people this is for run one agent per flat and think of them as staff —
 * Alex on the third floor, Den in the annexe — so each is a card with a face
 * and a name before it is a row of settings. The card says the one thing worth
 * knowing at a glance (on, off, drafting, or waiting on you), and its bubble
 * says what, exactly, is waiting.
 *
 * Choosing a card puts that agent on the stage below. Selecting several turns
 * the cards into checkboxes and offers the common switches for all of them at
 * once, with every agent's answer reported separately.
 */
export function AgentRoster({
  agents,
  selectedId,
  onSelect,
  mayConfigure,
  inboxItemsVisible,
  switches,
}: {
  agents: AgentHubEntry[]
  selectedId: string | null
  onSelect: (propertyId: string) => void
  mayConfigure: boolean
  inboxItemsVisible: boolean
  switches: { key: AgentSwitchKey; label: string }[]
}) {
  const [selecting, setSelecting] = useState(false)
  const [picked, setPicked] = useState<string[]>([])
  const [setting, setSetting] = useState<AgentSwitchKey>(switches[0]?.key ?? 'enabled')
  const [asking, setAsking] = useState<boolean | null>(null)
  const settingId = useId()

  const waiting = agents.filter((agent) => waitingCount(agent) > 0).length
  const live = agents.filter((agent) => agent.status === 'on').length

  // Only agents still on the list: one archived while selected drops out.
  const chosen = agents.filter((agent) => picked.includes(agent.property_id))

  const toggle = (id: string) =>
    setPicked((current) => (current.includes(id) ? current.filter((value) => value !== id) : [...current, id]))

  return (
    <section className="agent-roster" aria-labelledby="agent-roster-title">
      <div className="agent-roster__head">
        <div>
          <h2 id="agent-roster-title" className="agent-roster__title">
            Your agents <span className="agent-roster__total">{agents.length}</span>
          </h2>
          <p className="small muted">
            {live} replying on their own
            {waiting > 0 && <> · <strong className="agent-roster__alert">{waiting} need you</strong></>}
          </p>
        </div>

        {mayConfigure && agents.length > 1 && (
          <div className="row wrap">
            {selecting && (
              <button
                type="button"
                className="btn btn--sm btn--ghost"
                onClick={() =>
                  setPicked(chosen.length === agents.length ? [] : agents.map((agent) => agent.property_id))
                }
              >
                {chosen.length === agents.length ? 'Clear' : 'Select all'}
              </button>
            )}
            <button
              type="button"
              className="btn btn--sm"
              aria-pressed={selecting}
              onClick={() => {
                setSelecting((current) => !current)
                setPicked([])
              }}
            >
              Select several
            </button>
          </div>
        )}
      </div>

      <ul className={`agent-roster__cards stagger${selecting ? ' is-selecting' : ''}`}>
        {agents.map((agent) => (
          <AgentCard
            key={agent.property_id}
            agent={agent}
            selected={!selecting && agent.property_id === selectedId}
            selecting={selecting}
            picked={picked.includes(agent.property_id)}
            onSelect={() => onSelect(agent.property_id)}
            onToggle={() => toggle(agent.property_id)}
            inboxItemsVisible={inboxItemsVisible}
          />
        ))}
      </ul>

      {selecting && (
        <div className="agent-bulk" role="region" aria-label="Change several agents">
          <span className="agent-bulk__count">
            <strong>{chosen.length}</strong> selected
          </span>
          <label className="sr-only" htmlFor={settingId}>
            Setting to change
          </label>
          <select
            id={settingId}
            className="agent-bulk__setting"
            value={setting}
            onChange={(event) => setSetting(event.target.value as AgentSwitchKey)}
          >
            {switches.map((option) => (
              <option key={option.key} value={option.key}>
                {option.label}
              </option>
            ))}
          </select>
          <div className="row">
            <button
              type="button"
              className="btn btn--sm btn--primary"
              disabled={chosen.length === 0}
              onClick={() => setAsking(true)}
            >
              Turn on
            </button>
            <button
              type="button"
              className="btn btn--sm"
              disabled={chosen.length === 0}
              onClick={() => setAsking(false)}
            >
              Turn off
            </button>
            <button
              type="button"
              className="btn btn--sm btn--ghost"
              onClick={() => {
                setSelecting(false)
                setPicked([])
              }}
            >
              Finish selecting
            </button>
          </div>
        </div>
      )}

      {asking !== null && (
        <SwitchDialog
          agents={chosen}
          setting={setting}
          label={switches.find((option) => option.key === setting)?.label ?? setting}
          value={asking}
          onClose={() => setAsking(null)}
        />
      )}
    </section>
  )
}

function AgentCard({
  agent,
  selected,
  selecting,
  picked,
  onSelect,
  onToggle,
  inboxItemsVisible,
}: {
  agent: AgentHubEntry
  selected: boolean
  selecting: boolean
  picked: boolean
  onSelect: () => void
  onToggle: () => void
  inboxItemsVisible: boolean
}) {
  const face = (
    <>
      <span className="agent-card__face">
        <AgentAvatar avatar={agent.avatar} url={agent.avatar_url} initial={agent.initial} size={56} />
        <span className="agent-presence" aria-hidden="true" />
      </span>
      <span className="agent-card__name">{agentName(agent)}</span>
      <span className="agent-card__property">{agent.property.name}</span>
      <span className={`agent-pill agent-pill--${agent.status}`}>{STATUS[agent.status].label}</span>
    </>
  )

  return (
    <li
      className={`agent-card agent-card--${agent.status}${selected ? ' is-selected' : ''}${picked ? ' is-picked' : ''}`}
    >
      {selecting ? (
        <label className="agent-card__main">
          <input type="checkbox" className="agent-card__check" checked={picked} onChange={onToggle} />
          <span className="agent-card__tick" aria-hidden="true">
            <Check size={14} />
          </span>
          {face}
        </label>
      ) : (
        <button
          type="button"
          className="agent-card__main"
          aria-current={selected ? 'true' : undefined}
          onClick={onSelect}
        >
          {face}
        </button>
      )}

      <ActivityBubble agent={agent} inboxItemsVisible={inboxItemsVisible} />
    </li>
  )
}

/**
 * The speech bubble on a card: how much is waiting, and on hover or focus, what.
 *
 * Opens on hover for a mouse, on focus for a keyboard, and on a tap for a
 * finger, and stays open while the pointer or the focus is inside it so its
 * links can be reached. Escape closes it and leaves the focus on the bubble.
 *
 * The list is drawn on the page's top layer, like the dialogs: everything on
 * this screen sits inside an animated wrapper, which would otherwise pin it
 * to that wrapper rather than to the window. Tab is steered by hand to make
 * up for it, so the list still comes straight after its bubble.
 */
function ActivityBubble({ agent, inboxItemsVisible }: { agent: AgentHubEntry; inboxItemsVisible: boolean }) {
  const [open, setOpen] = useState(false)
  const [place, setPlace] = useState<CSSProperties | null>(null)
  const wrapper = useRef<HTMLDivElement>(null)
  const button = useRef<HTMLButtonElement>(null)
  const list = useRef<HTMLDivElement>(null)
  const timer = useRef({ id: 0 })
  const escaped = useRef(false)
  const popover = useId()

  const total = agent.notable.total
  const name = agentName(agent)
  const urgent = waitingCount(agent) > 0

  useEffect(() => {
    const pending = timer.current

    return () => window.clearTimeout(pending.id)
  }, [])

  /*
   * Pinned to the window rather than to the card, so a row of cards that
   * scrolls sideways on a phone cannot clip it. The price is that it would
   * drift away from its bubble on a scroll, so a scroll closes it.
   */
  useEffect(() => {
    if (!open) return

    const close = (event: Event) => {
      // Scrolling the list inside it is reading it, not leaving it.
      if (event.target instanceof Node && list.current?.contains(event.target)) return
      setOpen(false)
    }
    window.addEventListener('scroll', close, true)
    window.addEventListener('resize', close)

    return () => {
      window.removeEventListener('scroll', close, true)
      window.removeEventListener('resize', close)
    }
  }, [open])

  const show = () => {
    window.clearTimeout(timer.current.id)

    /*
     * Placed by measuring the bubble: under it and running to its right,
     * kept 16px inside the window, and above it instead when there is more
     * room there. The cards wrap, so a bubble can sit at either edge
     * of a phone screen or at the bottom of the window.
     */
    const rect = wrapper.current?.getBoundingClientRect()
    const wide = window.innerWidth > 0 ? window.innerWidth : 1024
    const tall = window.innerHeight > 0 ? window.innerHeight : 768
    const width = Math.min(320, wide - 32)

    if (rect !== undefined) {
      const left = Math.max(16, Math.min(rect.left - 12, wide - 16 - width))
      const below = tall - rect.bottom - 24
      const above = rect.top - 24

      setPlace(
        below < 240 && above > below
          ? { left, width, bottom: tall - rect.top + 8, maxHeight: Math.min(420, above) }
          : { left, width, top: rect.bottom + 8, maxHeight: Math.min(420, Math.max(160, below)) },
      )
    }

    setOpen(true)
  }

  const hide = () => {
    window.clearTimeout(timer.current.id)
    setOpen(false)
  }

  // A moment's grace, so the pointer can cross from the bubble to its list.
  const hideSoon = () => {
    window.clearTimeout(timer.current.id)
    timer.current.id = window.setTimeout(() => setOpen(false), 160)
  }

  // The bubble and its list count as one place, though the list is drawn elsewhere.
  const inside = (node: Node | null) =>
    node !== null && (wrapper.current?.contains(node) === true || list.current?.contains(node) === true)

  const stops = () => Array.from(list.current?.querySelectorAll<HTMLElement>('a[href], button:not([disabled])') ?? [])

  return (
    <div
      ref={wrapper}
      className={`agent-bubble${open ? ' is-open' : ''}`}
      onMouseEnter={show}
      onMouseLeave={() => {
        if (!inside(document.activeElement)) hideSoon()
      }}
      onFocus={() => {
        if (escaped.current) {
          escaped.current = false

          return
        }
        show()
      }}
      onBlur={(event) => {
        if (!inside(event.relatedTarget)) hide()
      }}
      onKeyDown={(event) => {
        if (event.key === 'Escape' && open) {
          event.stopPropagation()
          hide()

          if (document.activeElement !== button.current) {
            escaped.current = true
            button.current?.focus()
          }
        }
      }}
    >
      <button
        ref={button}
        type="button"
        className={`agent-bubble__button${total > 0 ? ' has-items' : ''}${urgent ? ' is-urgent' : ''}`}
        aria-expanded={open}
        aria-controls={open ? popover : undefined}
        aria-label={total === 0 ? `Nothing waiting for ${name}` : `${total} to look at for ${name}`}
        onClick={show}
        onKeyDown={(event) => {
          // Into the list next, as if it sat right after the bubble.
          const first = stops()[0]
          if (event.key === 'Tab' && !event.shiftKey && open && first !== undefined) {
            event.preventDefault()
            first.focus()
          }
        }}
      >
        {total > 0 ? <span>{total > 99 ? '99+' : total}</span> : <MessageCircle size={14} aria-hidden />}
      </button>

      {open &&
        createPortal(
          <div
            ref={list}
            id={popover}
            className="agent-bubble__popover"
            role="group"
            aria-label={`What is waiting for ${name}`}
            style={place ?? undefined}
            onMouseEnter={() => window.clearTimeout(timer.current.id)}
            onMouseLeave={() => {
              if (!inside(document.activeElement)) hideSoon()
            }}
            onKeyDown={(event) => {
              if (event.key !== 'Tab') return

              const all = stops()
              const at = all.indexOf(document.activeElement as HTMLElement)

              if (event.shiftKey && at === 0) {
                // Back to the bubble it came from.
                event.preventDefault()
                escaped.current = true
                button.current?.focus()
              } else if (!event.shiftKey && at === all.length - 1) {
                // On from the bubble, to whatever follows it on the page: the
                // focus moves to the bubble and the browser's own Tab carries on.
                escaped.current = true
                button.current?.focus()
                hide()
              }
            }}
          >
            <p className="agent-bubble__heading">
              <strong>{name}</strong>
              <span className="faint"> · {agent.property.name}</span>
            </p>

            {total === 0 ? (
              <p className="small muted">
                Nothing waiting on you. Held replies, hand-overs and knowledge to approve show up here.
              </p>
            ) : (
              <>
                <ThreadList
                  title="Held replies"
                  block={agent.notable.held}
                  propertyId={agent.property_id}
                  visible={inboxItemsVisible}
                />
                <ThreadList
                  title="Could not send"
                  block={agent.notable.errors}
                  propertyId={agent.property_id}
                  visible={inboxItemsVisible}
                />
                <ThreadList
                  title="Handed to a person"
                  block={agent.notable.handoffs}
                  propertyId={agent.property_id}
                  visible={inboxItemsVisible}
                />
                <ApprovalList block={agent.notable.approvals} propertyId={agent.property_id} />
              </>
            )}
          </div>,
          document.body,
        )}
    </div>
  )
}

function ThreadList({
  title,
  block,
  propertyId,
  visible,
}: {
  title: string
  block: AgentNotableBlock<AgentThreadItem>
  propertyId: string
  visible: boolean
}) {
  if (block.count === 0) return null

  const more = block.count - block.items.length

  return (
    <div className="agent-bubble__group">
      <p className="agent-bubble__group-title">
        {title} <span className="agent-bubble__count">{block.count}</span>
      </p>

      {!visible ? (
        <p className="small faint">Opening these needs access to the inbox.</p>
      ) : (
        <ul className="agent-bubble__items">
          {block.items.map((item) => (
            <li key={item.conversation_id}>
              <Link to={threadLink(item.conversation_id)} className="agent-bubble__item">
                <span className="agent-bubble__item-head">
                  <strong>{item.guest ?? 'A guest'}</strong>
                  <time dateTime={item.at} className="faint">
                    {formatCompact(item.at)}
                  </time>
                </span>
                {item.reason !== null && <span className="agent-bubble__reason">{item.reason}</span>}
              </Link>
            </li>
          ))}
          {more > 0 && (
            <li>
              <Link to={needsHelpLink(propertyId)} className="agent-bubble__more">
                and {more} more in the inbox
              </Link>
            </li>
          )}
        </ul>
      )}
    </div>
  )
}

function ApprovalList({ block, propertyId }: { block: AgentNotableBlock<AgentApprovalItem>; propertyId: string }) {
  if (block.count === 0) return null

  const more = block.count - block.items.length

  return (
    <div className="agent-bubble__group">
      <p className="agent-bubble__group-title">
        Knowledge to approve <span className="agent-bubble__count">{block.count}</span>
      </p>
      <ul className="agent-bubble__items">
        {block.items.map((item) => (
          <li key={item.proposal_id}>
            <Link to={sectionLink(propertyId, 'approvals')} className="agent-bubble__item">
              <span className="agent-bubble__item-head">
                <strong>{item.topic}</strong>
                {item.at !== null && (
                  <time dateTime={item.at} className="faint">
                    {formatCompact(item.at)}
                  </time>
                )}
              </span>
              {item.summary !== null && <span className="agent-bubble__reason">{item.summary}</span>}
            </Link>
          </li>
        ))}
        {more > 0 && (
          <li>
            <Link to={sectionLink(propertyId, 'approvals')} className="agent-bubble__more">
              and {more} more to review
            </Link>
          </li>
        )}
      </ul>
    </div>
  )
}

/**
 * What a switch will do, said before it is done.
 *
 * In the screen's own words per setting, because "turn the agent itself on"
 * reads like a form label rather than a decision somebody is making about
 * twenty flats.
 */
function question(setting: AgentSwitchKey, label: string, value: boolean, count: string) {
  if (setting === 'enabled') {
    return value
      ? {
          title: `Switch ${count} on?`,
          body: 'Each one starts answering from its own brief. Automatic replies stay exactly as they are set on each agent.',
        }
      : {
          title: `Switch ${count} off?`,
          body: 'Switched off, an agent still drafts replies for a person to read. Nothing is sent on its own.',
        }
  }

  if (setting === 'automatic_guest_replies') {
    return value
      ? {
          title: `Turn automatic replies on for ${count}?`,
          body: 'Each one may then answer new guest messages on its own, about the subjects already chosen in its settings. Older messages are never answered automatically. An agent that is off, has no subject chosen, or may not send messages is left as it is, and you will see why.',
        }
      : {
          title: `Turn automatic replies off for ${count}?`,
          body: 'Every reply waits for a person again. Drafts still appear in the inbox.',
        }
  }

  return { title: `Turn ${label.toLowerCase()} ${value ? 'on' : 'off'} for ${count}?`, body: '' }
}

function SwitchDialog({
  agents,
  setting,
  label,
  value,
  onClose,
}: {
  agents: AgentHubEntry[]
  setting: AgentSwitchKey
  label: string
  value: boolean
  onClose: () => void
}) {
  const queryClient = useQueryClient()
  const titleId = useId()
  const cancel = useRef<HTMLButtonElement>(null)
  const close = useRef<HTMLButtonElement>(null)
  const ids = agents.map((agent) => agent.property_id)
  const count = `${agents.length} ${agents.length === 1 ? 'agent' : 'agents'}`
  const { title, body } = question(setting, label, value, count)

  const apply = useMutation({
    mutationFn: () => switchAgents(ids, setting, value),
    onSuccess: () => invalidateAgents(queryClient, ids),
  })

  useEffect(() => {
    // The safe choice has the focus: a stray Enter cancels rather than
    // switching twenty agents. On close, the focus goes back to the button
    // that opened this, so a keyboard user carries on where they were.
    const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null
    cancel.current?.focus()

    return () => {
      if (opener?.isConnected === true) opener.focus()
    }
  }, [])

  useEffect(() => {
    function onKey(event: KeyboardEvent) {
      if (event.key === 'Escape' && !apply.isPending) onClose()
    }

    window.addEventListener('keydown', onKey)

    return () => window.removeEventListener('keydown', onKey)
  }, [apply.isPending, onClose])

  const results = apply.data?.data ?? null

  // The buttons that had the focus are gone once the answers are in.
  useEffect(() => {
    if (results !== null) close.current?.focus()
  }, [results])

  return createPortal(
    <div className="dialog-backdrop" role="presentation" onClick={apply.isPending ? undefined : onClose}>
      <div
        className="dialog agent-switch-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        onClick={(event) => event.stopPropagation()}
      >
        <header className="dialog__header row row--between">
          <div>
            <h2 id={titleId}>{results === null ? title : outcomeTitle(results, value)}</h2>
            {results === null && body !== '' && <p className="small muted">{body}</p>}
          </div>
          <button
            type="button"
            className="btn btn--ghost btn--sm"
            onClick={onClose}
            disabled={apply.isPending}
            aria-label="Close"
          >
            <X size={16} aria-hidden />
          </button>
        </header>

        <div className="dialog__body stack">
          {apply.error !== null && (
            <div className="notice notice--error" role="alert">
              {apply.error instanceof ApiError ? apply.error.message : 'That could not be changed.'}
            </div>
          )}

          {results === null ? (
            <ul className="agent-switch-dialog__list" aria-label="Agents that will change">
              {agents.map((agent) => (
                <li key={agent.property_id} className="agent-switch-dialog__row">
                  <span className="agent-switch-dialog__face">
                    <AgentAvatar avatar={agent.avatar} url={agent.avatar_url} initial={agent.initial} size={28} />
                  </span>
                  <span className="agent-switch-dialog__who">
                    <strong>{agentName(agent)}</strong>
                    <span className="small faint">{agent.property.name}</span>
                  </span>
                </li>
              ))}
            </ul>
          ) : (
            <ul className="agent-switch-dialog__list" aria-label="What happened">
              {results.map((result) => (
                <ResultRow
                  key={result.property_id}
                  result={result}
                  agent={agents.find((agent) => agent.property_id === result.property_id)}
                  value={value}
                />
              ))}
            </ul>
          )}

          <div className="row row--between">
            {results === null ? (
              <>
                <button ref={cancel} type="button" className="btn" onClick={onClose} disabled={apply.isPending}>
                  Cancel
                </button>
                <button
                  type="button"
                  className="btn btn--primary"
                  disabled={apply.isPending || agents.length === 0}
                  onClick={() => apply.mutate()}
                >
                  {apply.isPending ? 'Changing…' : `Turn ${value ? 'on' : 'off'} for ${count}`}
                </button>
              </>
            ) : (
              <button ref={close} type="button" className="btn btn--primary" onClick={onClose}>
                Close
              </button>
            )}
          </div>
        </div>
      </div>
    </div>,
    document.body,
  )
}

function outcomeTitle(results: AgentSwitchResult[], value: boolean): string {
  const done = results.filter((result) => result.ok).length
  const word = value ? 'on' : 'off'

  return done === results.length
    ? `Turned ${word} for all ${results.length}`
    : `Turned ${word} for ${done} of ${results.length}`
}

function ResultRow({
  result,
  agent,
  value,
}: {
  result: AgentSwitchResult
  agent: AgentHubEntry | undefined
  value: boolean
}) {
  return (
    <li className={`agent-switch-dialog__row ${result.ok ? 'is-ok' : 'is-refused'}`}>
      <span className="agent-switch-dialog__mark" aria-hidden="true">
        {result.ok ? <CircleCheck size={18} /> : <CircleX size={18} />}
      </span>
      <span className="agent-switch-dialog__who">
        <strong>{agent !== undefined ? agentName(agent) : (result.name ?? 'This agent')}</strong>
        {agent !== undefined && <span className="small faint">{agent.property.name}</span>}
        <span className="small">
          {result.ok
            ? result.changed
              ? `Turned ${value ? 'on' : 'off'}.`
              : (result.reason ?? 'Already like that.')
            : `Left as it was: ${result.reason ?? 'refused.'}`}
        </span>
      </span>
    </li>
  )
}
