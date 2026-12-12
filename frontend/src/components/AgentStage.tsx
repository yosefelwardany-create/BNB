import { useId } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { BookOpen, GraduationCap, Inbox, Power, Sparkles, Users } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { AgentConfiguration, AgentHubEntry, AgentSwitchKey } from '@/api/types'
import { AgentAvatar } from '@/components/AgentAvatar'
import { PreapprovalAction, QuickTestAction, SyncKnowledgeAction } from '@/components/AgentQuickExtras'
import {
  HUB_QUERY_KEY,
  SECTIONS,
  STATUS,
  agentName,
  invalidateAgents,
  needsHelpLink,
  summarise,
  switchAgents,
  waitingCount,
  type AgentSection,
} from '@/lib/agentHub'
import { toast } from '@/lib/toast'
import { NewBadge } from '@/components/NewBadge'

/**
 * The chosen agent, centre stage.
 *
 * The face is large because this is the moment somebody has picked one
 * character out of the row and wants to be sure it is the right one. Under it,
 * the six things people come here to do most, so the common errand — switch
 * it off for the night, see what it held back, tell it something new — takes
 * one click instead of a scroll through every setting. Beside them, letting it
 * pre-approve inquiries, re-reading its documents now, and a quick test.
 */
export function AgentStage({
  agent,
  configuration,
  mayConfigure,
  inboxItemsVisible,
  onJump,
  onTeach,
}: {
  agent: AgentHubEntry
  /** The full brief, once loaded: the provider list comes from it. */
  configuration: AgentConfiguration | undefined
  mayConfigure: boolean
  inboxItemsVisible: boolean
  onJump: (section: AgentSection) => void
  onTeach: () => void
}) {
  const name = agentName(agent)
  const status = STATUS[agent.status]
  const place = agent.property.city === null ? agent.property.name : `${agent.property.name} · ${agent.property.city}`

  return (
    <section
      id="agent-stage"
      className={`agent-stage agent-stage--${agent.status}`}
      aria-labelledby="agent-stage-name"
    >
      <div className="agent-stage__hero">
        <div className="agent-stage__face">
          <AgentAvatar avatar={agent.avatar} url={agent.avatar_url} initial={agent.initial} size={112} />
          <span className="agent-presence" aria-hidden="true" />
        </div>

        <div className="agent-stage__intro">
          <p className="agent-stage__eyebrow">Agent for {place}</p>
          <h2 id="agent-stage-name" className="agent-stage__name">
            {name}
          </h2>
          <div className="agent-stage__meta">
            <span className={`agent-pill agent-pill--${agent.status}`}>{status.label}</span>
            <span className="agent-stage__provider">Answers through {agent.provider.name}</span>
            {agent.name === null && mayConfigure && (
              <button type="button" className="agent-stage__name-it" onClick={() => onJump('identity')}>
                Give it a name
              </button>
            )}
          </div>
          <p className="agent-stage__summary">
            {summarise(agent)} <NewBadge feature="agent-quick-actions" />
          </p>
        </div>
      </div>

      <QuickActions
        agent={agent}
        configuration={configuration}
        mayConfigure={mayConfigure}
        inboxItemsVisible={inboxItemsVisible}
        onJump={onJump}
        onTeach={onTeach}
      />

    </section>
  )
}

/**
 * The settings, by section, kept in view while scrolling through them: a page
 * this long is read by jumping, not from the top.
 */
export function AgentSectionNav({
  name,
  mayConfigure,
  onJump,
}: {
  name: string
  mayConfigure: boolean
  onJump: (section: AgentSection) => void
}) {
  return (
    <nav className="agent-sections" aria-label={`${name}’s settings`}>
      {SECTIONS.filter((section) => section.key !== 'bench' || mayConfigure).map((section) => (
        <button key={section.key} type="button" className="agent-sections__link" onClick={() => onJump(section.key)}>
          {section.label}
        </button>
      ))}
    </nav>
  )
}

function QuickActions({
  agent,
  configuration,
  mayConfigure,
  inboxItemsVisible,
  onJump,
  onTeach,
}: {
  agent: AgentHubEntry
  configuration: AgentConfiguration | undefined
  mayConfigure: boolean
  inboxItemsVisible: boolean
  onJump: (section: AgentSection) => void
  onTeach: () => void
}) {
  const queryClient = useQueryClient()
  const providerId = useId()
  const name = agentName(agent)
  const waiting = waitingCount(agent)

  /*
   * The same road as switching several at once, with one agent on it. The
   * checks that refuse a switch — no subject chosen, not allowed to send —
   * live on the server, so the button cannot promise something the bulk
   * switch would have refused.
   */
  const flip = useMutation({
    mutationFn: ({ setting, value }: { setting: AgentSwitchKey; value: boolean }) =>
      switchAgents([agent.property_id], setting, value),
    onSuccess: (response, { setting, value }) => {
      const result = response.data[0]

      if (result === undefined || !result.ok) {
        toast(`${name} was left as it was`, { body: result?.reason ?? undefined, tone: 'error' })

        return
      }

      const what = setting === 'enabled' ? name : `Automatic replies for ${name}`
      toast(`${what} ${value ? 'on' : 'off'}`, { body: result.changed ? undefined : (result.reason ?? undefined) })
      invalidateAgents(queryClient, [agent.property_id])
    },
    onError: (error) =>
      toast('That could not be changed', {
        body: error instanceof ApiError ? error.message : undefined,
        tone: 'error',
      }),
  })

  const answerer = useMutation({
    mutationFn: (provider: string) =>
      api.patch<{ data: AgentConfiguration }>(`properties/${agent.property_id}/agent`, {
        provider: provider === '' ? null : provider,
      }),
    onSuccess: (_response, provider) => {
      const chosen = configuration?.capabilities.providers.find((option) => option.key === provider)
      toast(`${name} now answers through ${chosen?.name ?? 'the account’s choice'}`)
      void queryClient.invalidateQueries({ queryKey: HUB_QUERY_KEY })
      void queryClient.invalidateQueries({ queryKey: ['agent', agent.property_id] })
      void queryClient.invalidateQueries({ queryKey: ['property', agent.property_id] })
      void queryClient.invalidateQueries({ queryKey: ['properties'] })
    },
    onError: (error) =>
      toast('Who answers was not changed', {
        body: error instanceof ApiError ? error.message : undefined,
        tone: 'error',
      }),
  })

  const busy = flip.isPending || answerer.isPending
  const autoReplyNote = !agent.enabled
    ? 'Needs the agent on'
    : agent.auto_reply_blocker !== null
      ? 'On, but not replying'
      : agent.automatic_replies
        ? `${agent.auto_send.length} ${agent.auto_send.length === 1 ? 'subject' : 'subjects'}`
        : 'Every reply waits'

  return (
    <div className="agent-quick" role="group" aria-label="Quick actions">
      <button
        type="button"
        role="switch"
        aria-checked={agent.enabled}
        aria-label="Agent"
        className="agent-quick__action agent-quick__action--switch"
        disabled={!mayConfigure || busy}
        onClick={() => flip.mutate({ setting: 'enabled', value: !agent.enabled })}
      >
        <Power size={18} aria-hidden className="agent-quick__icon" />
        <span className="agent-quick__text">
          <span className="agent-quick__label">Agent</span>
          <span className="agent-quick__note">{agent.enabled ? 'On' : 'Off · drafts only'}</span>
        </span>
        <span className="agent-toggle" aria-hidden="true" />
      </button>

      <button
        type="button"
        role="switch"
        aria-checked={agent.automatic_replies}
        aria-label="Auto-reply"
        className="agent-quick__action agent-quick__action--switch"
        // Off with the agent off, rather than refused after the click: the
        // reason is on the button.
        disabled={!mayConfigure || busy || (!agent.enabled && !agent.automatic_replies)}
        onClick={() => flip.mutate({ setting: 'automatic_guest_replies', value: !agent.automatic_replies })}
      >
        <Sparkles size={18} aria-hidden className="agent-quick__icon" />
        <span className="agent-quick__text">
          <span className="agent-quick__label">Auto-reply</span>
          <span className="agent-quick__note">{autoReplyNote}</span>
        </span>
        <span className="agent-toggle" aria-hidden="true" />
      </button>

      <PreapprovalAction agent={agent} configuration={configuration} mayConfigure={mayConfigure} />

      <div className="agent-quick__action agent-quick__action--select">
        <Users size={18} aria-hidden className="agent-quick__icon" />
        <span className="agent-quick__text">
          <label className="agent-quick__label" htmlFor={providerId}>
            Who answers
          </label>
          <select
            id={providerId}
            className="agent-quick__select"
            value={configuration?.brief.provider ?? ''}
            disabled={!mayConfigure || busy || configuration === undefined}
            onChange={(event) => answerer.mutate(event.target.value)}
          >
            <option value="">
              {configuration === undefined
                ? agent.provider.name
                : `Account’s choice (${accountProvider(configuration)})`}
            </option>
            {(configuration?.capabilities.providers ?? []).map((option) => (
              <option key={option.key} value={option.key}>
                {option.name}
              </option>
            ))}
          </select>
        </span>
      </div>

      {inboxItemsVisible && (
        <Link to={needsHelpLink(agent.property_id)} className="agent-quick__action agent-quick__action--link">
          <Inbox size={18} aria-hidden className="agent-quick__icon" />
          <span className="agent-quick__text">
            <span className="agent-quick__label">Held messages</span>
            <span className="agent-quick__note">
              {waiting === 0 ? 'Nothing waiting' : `${waiting} waiting on a person`}
            </span>
          </span>
          {waiting > 0 && <span className="agent-quick__count">{waiting > 99 ? '99+' : waiting}</span>}
        </Link>
      )}

      {mayConfigure && (
        <button type="button" className="agent-quick__action" onClick={onTeach}>
          <GraduationCap size={18} aria-hidden className="agent-quick__icon" />
          <span className="agent-quick__text">
            <span className="agent-quick__label">Teach it</span>
            <span className="agent-quick__note">Add a fact it should know</span>
          </span>
        </button>
      )}

      <button type="button" className="agent-quick__action" onClick={() => onJump('knowledge')}>
        <BookOpen size={18} aria-hidden className="agent-quick__icon" />
        <span className="agent-quick__text">
          <span className="agent-quick__label">{mayConfigure ? 'Edit knowledge' : 'Knowledge'}</span>
          <span className="agent-quick__note">Its document and notes</span>
        </span>
      </button>

      {mayConfigure && <SyncKnowledgeAction agent={agent} />}
      {mayConfigure && <QuickTestAction agent={agent} />}
    </div>
  )
}

/** The account's own provider, by name where the list knows it. */
function accountProvider(configuration: AgentConfiguration): string {
  const key = configuration.capabilities.account_provider

  return configuration.capabilities.providers.find((option) => option.key === key)?.name ?? key
}
