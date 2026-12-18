import { useEffect, useId, useState, type FormEvent, type ReactNode } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  Ban,
  BookOpen,
  Bot,
  CalendarCheck,
  CalendarX,
  ClipboardList,
  Clock,
  Cpu,
  FlaskConical,
  Home,
  MessageSquare,
  Settings2,
  Send,
  ShieldAlert,
  StickyNote,
  Tag,
  UserRound,
  Wrench,
  type LucideIcon,
} from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type {
  AgentAnswer,
  AgentAsk,
  AgentCapabilityKey,
  AgentConfiguration,
  AgentEvalRun,
  AgentHubEntry,
  AgentHubResponse,
  BotTestResult,
  Paginated,
  PropertyDocument,
  Reservation,
} from '@/api/types'
import { NewBadge } from '@/components/NewBadge'
import { AgentActionQueue } from '@/components/AgentActionQueue'
import { AgentLearning } from '@/components/AgentLearning'
import { AgentRoster } from '@/components/AgentRoster'
import { AgentSectionNav, AgentStage } from '@/components/AgentStage'
import { BotAvatarGlyph } from '@/components/BotAvatarGlyph'
import {
  botFace,
  builtAvatarKey,
  builtAvatarParts,
  canDrawColour,
  canDrawStyle,
  hasBotAvatar,
} from '@/lib/botAvatars'
import { AgentActivityLog } from '@/components/AgentActivityLog'
import { AgentReplyExamples } from '@/components/AgentReplyExamples'
import { AgentKnowledge } from '@/components/AgentKnowledge'
import { LinkField } from '@/components/LinkChip'
import { PropertyKnowledgeBase } from '@/components/PropertyKnowledgeBase'
import { AgentReply } from '@/components/AgentReply'
import { Chip } from '@/components/Chip'
import { CollapsibleCard } from '@/components/CollapsibleCard'
import { PropertyHelpers } from '@/components/PropertyHelpers'
import { InquiryPreapprovalSetting } from '@/components/InquiryPreapprovalSetting'
import { QueryState } from '@/components/QueryState'
import { ToggleButtons } from '@/components/ToggleButtons'
import {
  HUB_QUERY_KEY,
  SECTIONS,
  agentName,
  invalidateAgents,
  isSection,
  jumpTo,
  sectionId,
  type AgentSection,
} from '@/lib/agentHub'
import { useAuth } from '@/lib/auth'
import { formatClock } from '@/lib/datetime'

interface AskResult {
  data: {
    answer: AgentAnswer
    reservation: { id: string; confirmation_code: string } | null
    was_sent: false
  }
}

/**
 * The guest agent, per property, with the bench to test it on.
 *
 * Three things on this screen are deliberate.
 *
 * **Nothing here sends a message.** Asking the agent a question produces a
 * draft; running the suite produces scores. The screen says so next to both
 * buttons, because an operator trying the awkward questions on a live property
 * needs to know for certain that the guest whose booking is selected will not
 * receive them.
 *
 * **Automatic sending is opt-in and scoped by subject.** The subjects that may never be automated are not
 * rendered as disabled options — they are explained, because an operator who
 * cannot find the refund checkbox will look for it for a while.
 *
 * **A simulated answer is labelled as one.** Without a model configured the
 * drafts are composed locally, and a bench showing plausible text with nothing
 * saying where it came from would be the most misleading screen in the product.
 */
/**
 * What it costs to be wrong, per subject.
 *
 * The four that shipped first are omitted: a wrong restaurant recommendation is
 * an awkward evening, and nobody needs warning. These four are the ones where a
 * confident wrong answer reaches somebody's money, their plans or their front
 * door, and the operator deserves to read that while deciding rather than after.
 */
const SUBJECT_RISK: Record<string, string> = {
  access: 'A wrong code leaves a guest outside, or lets the wrong person in.',
  booking_change: 'Dates and cancellations. A wrong answer here is a booking argument.',
  payment: 'Money. A quoted figure the guest later disputes is a refund conversation.',
  complaint: 'An unhappy guest. A reply that misses the point usually makes it worse.',
}

/** A picture per ability, so the grid can be read before the words. */
const ABILITY_ICONS: Partial<Record<string, LucideIcon>> = {
  add_note: StickyNote,
  send_message: MessageSquare,
  block_dates: CalendarX,
  unblock_dates: CalendarCheck,
  set_rate: Tag,
  cancel_reservation: Ban,
  update_property: Home,
  create_task: ClipboardList,
  live_block_dates: CalendarX,
  live_unblock_dates: CalendarCheck,
  live_set_rate: Tag,
  live_listing_settings: Settings2,
  reply_to_review: MessageSquare,
}

export function AgentsPage() {
  const { can } = useAuth()
  const queryClient = useQueryClient()
  const mayConfigure = can('properties.update')

  /*
   * The chosen agent lives in the URL, so a link from a property card, an
   * activity bubble or a colleague lands on the same agent, and a reload
   * keeps it. With none named, or one this person cannot see, the first.
   */
  const [searchParams, setSearchParams] = useSearchParams()

  const hub = useQuery({
    queryKey: HUB_QUERY_KEY,
    queryFn: () => api.get<AgentHubResponse>('agents'),
  })

  const agents = hub.data?.data ?? []
  const wanted = searchParams.get('property')
  const selected = agents.find((agent) => agent.property_id === wanted) ?? agents[0] ?? null

  const select = (propertyId: string) => {
    setSearchParams((current) => {
      const next = new URLSearchParams(current)
      next.set('property', propertyId)
      next.delete('section')

      return next
    })

    /*
     * On a phone the row of cards can push the stage below the fold, and
     * choosing a card that changes nothing visible reads as a tap that missed.
     */
    requestAnimationFrame(() => {
      const stage = document.getElementById('agent-stage')
      if (stage !== null && stage.getBoundingClientRect().top > window.innerHeight * 0.7) {
        stage.scrollIntoView?.({ block: 'start' })
      }
    })
  }

  return (
    <>
      <div className="page-header">
        <div>
          <h1>Agents</h1>
          <div className="page-header__subtitle">
            One agent per property, answering from that property&rsquo;s own facts. Ask it anything
            about the place, or see what it would say to a guest. Guest drafts are not sent. Manager message proposals are sent only after you approve them.
          </div>
        </div>
      </div>

      <QueryState
        isLoading={hub.isLoading}
        error={hub.error}
        isEmpty={agents.length === 0}
        emptyTitle="No properties yet"
        emptyBody="An agent answers questions about a property, so there has to be one first."
      >
        <AgentRoster
          agents={agents}
          selectedId={selected?.property_id ?? null}
          onSelect={select}
          mayConfigure={mayConfigure}
          inboxItemsVisible={hub.data?.meta.inbox_items_visible ?? false}
          switches={hub.data?.meta.switches ?? []}
          settings={hub.data?.meta.settings}
        />

        {selected !== null && (
          <AgentWorkspace
            key={selected.property_id}
            agent={selected}
            mayConfigure={mayConfigure}
            inboxItemsVisible={hub.data?.meta.inbox_items_visible ?? false}
            onSaved={() => invalidateAgents(queryClient, [selected.property_id])}
          />
        )}
      </QueryState>
    </>
  )
}

/**
 * Everything about one agent: the stage, its sections, and the panels that
 * were always on this screen, regrouped under the headings in the nav.
 */
function AgentWorkspace({
  agent,
  mayConfigure,
  inboxItemsVisible,
  onSaved,
}: {
  agent: AgentHubEntry
  mayConfigure: boolean
  inboxItemsVisible: boolean
  onSaved: () => void
}) {
  const propertyId = agent.property_id
  const [searchParams, setSearchParams] = useSearchParams()
  const [teachRequest, setTeachRequest] = useState(0)

  const configuration = useQuery({
    queryKey: ['agent', propertyId],
    queryFn: () => api.get<{ data: AgentConfiguration }>(`properties/${propertyId}/agent`),
  })

  const data = configuration.data?.data
  const loaded = data !== undefined
  const section = searchParams.get('section')

  /*
   * A link that names a section ("the approvals for Alex") lands on it once
   * the sections exist, then lets go of the URL, so choosing another section
   * by hand afterwards is not dragged back on the next render.
   */
  useEffect(() => {
    if (!loaded || !isSection(section)) return

    jumpTo(section)
    setSearchParams(
      (current) => {
        const next = new URLSearchParams(current)
        next.delete('section')

        return next
      },
      { replace: true },
    )
  }, [loaded, section, setSearchParams])

  return (
    <div className="agent-workspace">
      <AgentStage
        agent={agent}
        configuration={data}
        mayConfigure={mayConfigure}
        inboxItemsVisible={inboxItemsVisible}
        onJump={jumpTo}
        onTeach={() => setTeachRequest((count) => count + 1)}
      />

      <AgentSectionNav name={agentName(agent)} mayConfigure={mayConfigure} onJump={jumpTo} />

      <QueryState isLoading={configuration.isLoading} error={configuration.error}>
        {data !== undefined && (
          <>
            {!data.capabilities.provider.is_live && (
              <div className="notice notice--warning" role="status">
                <strong>{data.capabilities.provider.name} is not live.</strong>{' '}
                {data.capabilities.provider.simulation_reason} Drafts below are composed locally, so
                the gates are genuinely under test and the quality of the wording is not.
              </div>
            )}

            <BriefForm
              propertyId={propertyId}
              name={agentName(agent)}
              configuration={data}
              mayConfigure={mayConfigure}
              onSaved={onSaved}
              teachRequest={teachRequest}
            />

            {/*
              Waiting on the reader: a proposal nobody looks at expires, and an
              expired proposal is a job somebody still has to do. What it
              proposes to learn sits beside the queue because it is also
              waiting on a person.
            */}
            <SettingsGroup section="approvals">
              <AgentActionQueue propertyId={propertyId} />
              <AgentLearning propertyId={propertyId} />
            </SettingsGroup>

            {mayConfigure && (
              <SettingsGroup section="bench">
                <Bench propertyId={propertyId} configuration={data} />
              </SettingsGroup>
            )}

            <SettingsGroup section="activity">
              {/* Beside the log that says when each was learned. */}
              <AgentReplyExamples propertyId={propertyId} mayEdit={mayConfigure} />
              <AgentActivityLog propertyId={propertyId} />
            </SettingsGroup>
          </>
        )}
      </QueryState>
    </div>
  )
}

/**
 * One of the named parts of an agent's settings: where the nav lands.
 *
 * Focusable so the nav can move the focus here, and labelled by its own small
 * heading, which is the same word the nav used to get here.
 */
function SettingsGroup({ section, children }: { section: AgentSection; children: ReactNode }) {
  const id = sectionId(section)
  const label = SECTIONS.find((entry) => entry.key === section)?.label ?? section

  return (
    <section id={id} className="agent-section" tabIndex={-1} aria-labelledby={`${id}-title`}>
      <h2 id={`${id}-title`} className="agent-section__title">
        {label}
      </h2>
      {children}
    </section>
  )
}

function BriefForm({
  propertyId,
  name,
  configuration,
  mayConfigure,
  onSaved,
  teachRequest,
}: {
  propertyId: string
  /** What the agent is called, for the save bar. */
  name: string
  configuration: AgentConfiguration
  mayConfigure: boolean
  onSaved: () => void
  /** Bumped by "Teach it" on the stage, which opens a new knowledge entry. */
  teachRequest: number
}) {
  const { brief, capabilities } = configuration
  const { can } = useAuth()
  const formId = useId()

  // Held as text so a half-typed list is not repeatedly re-parsed under the
  // operator's fingers. Split on save.
  const [enabled, setEnabled] = useState(brief.enabled)
  const [automaticReplies, setAutomaticReplies] = useState(brief.automatic_guest_replies ?? false)
  const [persona, setPersona] = useState(brief.persona)
  const [extra, setExtra] = useState(brief.extra_knowledge ?? '')
  // A knowledge-base entry open for editing below. It is saved by its own
  // button, and the floating save bar would otherwise sit over its lower half:
  // the bar is see-through, so its "The agent may tell guests this" switch
  // showed through it and a click on the switch pressed "Save brief" instead.
  const [entryOpen, setEntryOpen] = useState(false)
  const [never, setNever] = useState(brief.never.join('\n'))
  const [escalate, setEscalate] = useState(brief.escalate.join('\n'))
  const [autoSend, setAutoSend] = useState<string[]>(brief.auto_send)
  // What it may be asked to do, and what it may do before anybody looks. Two
  // lists rather than three states per capability, because the second is only
  // meaningful as a subset of the first.
  const [mayDo, setMayDo] = useState<AgentCapabilityKey[]>(brief.may_do)
  const [mayDoAlone, setMayDoAlone] = useState<AgentCapabilityKey[]>(brief.may_do_alone)
  const [floor, setFloor] = useState(brief.confidence_floor)
  const [provider, setProvider] = useState(brief.provider ?? '')
  const [botUrl, setBotUrl] = useState(brief.bot_url ?? '')
  const [botName, setBotName] = useState(brief.bot_name ?? '')
  /*
   * Empty means "leave the stored token alone", which is why it starts empty
   * even when one is set: the server never sends it back, so there is nothing to
   * show, and seeding this with dots would make a save rewrite the token with
   * dots.
   */
  const [botToken, setBotToken] = useState('')

  // How the agent appears on the property card. A face from the picker, or a
  // link to an image for anyone who set one up before the picker existed.
  const [botAvatar, setBotAvatar] = useState<string | null>(brief.bot_avatar)
  const [avatarUrl, setAvatarUrl] = useState(brief.bot_avatar_url ?? '')
  const [knowledgeUrl, setKnowledgeUrl] = useState(brief.knowledge_base_url ?? '')

  // The slow path. Independent of the bot above: a property can have both.
  const [webhookUrl, setWebhookUrl] = useState(brief.webhook_url ?? '')
  const [webhookToken, setWebhookToken] = useState('')

  /*
   * The three settings the stage above can change without this form.
   *
   * Switched from a quick action, the agent's brief comes back from the server
   * with the new value; copying it in here, only when the server's value moves,
   * keeps a later "Save brief" from quietly switching it back, without
   * throwing away anything else typed and not yet saved.
   */
  const [seen, setSeen] = useState({
    enabled: brief.enabled,
    automatic: brief.automatic_guest_replies ?? false,
    provider: brief.provider ?? '',
  })
  const server = {
    enabled: brief.enabled,
    automatic: brief.automatic_guest_replies ?? false,
    provider: brief.provider ?? '',
  }

  if (
    server.enabled !== seen.enabled ||
    server.automatic !== seen.automatic ||
    server.provider !== seen.provider
  ) {
    if (server.enabled !== seen.enabled) setEnabled(server.enabled)
    if (server.automatic !== seen.automatic) setAutomaticReplies(server.automatic)
    if (server.provider !== seen.provider) setProvider(server.provider)
    setSeen(server)
  }

  // The document's own title, once the agent has read it, names the chip.
  const documents = useQuery({
    queryKey: ['agent-documents', propertyId],
    queryFn: () => api.get<{ data: PropertyDocument[] }>(`properties/${propertyId}/agent/documents`),
  })
  const knowledgeTitle =
    (documents.data?.data ?? []).find((document) => document.url === knowledgeUrl.trim())?.title ?? null


  /*
   * Testing the wire, separately from asking the agent a question.
   *
   * With several bots to connect, "it doesn't work" is the least useful thing a
   * screen can say. Asking the agent runs the facts, the classification, the
   * draft and four gates, so a failure anywhere reads the same; this puts one
   * dull question to the endpoint and reports what came back.
   */
  const test = useMutation({
    mutationFn: () => api.post<{ data: BotTestResult }>(`properties/${propertyId}/agent/test-bot`, {}),
  })

  const save = useMutation({
    mutationFn: () =>
      api.patch<{ data: AgentConfiguration }>(`properties/${propertyId}/agent`, {
        enabled,
        automatic_guest_replies: automaticReplies,
        persona,
        extra_knowledge: extra.trim() === '' ? null : extra.trim(),
        never: lines(never),
        escalate: lines(escalate),
        auto_send: autoSend,
        may_do: mayDo,
        // Narrowed here as well as on the server: a capability that is no longer
        // granted must not keep its unattended flag, and sending one would be a
        // 422 the operator has to decode.
        may_do_alone: mayDoAlone.filter((key) => mayDo.includes(key)),
        confidence_floor: floor,
        provider: provider === '' ? null : provider,
        bot_url: botUrl.trim() === '' ? null : botUrl.trim(),
        bot_name: botName.trim() === '' ? null : botName.trim(),
        // Only sent when something was typed. Absent means keep what is stored;
        // an explicit empty string is how the screen clears it, via the button.
        ...(botToken === '' ? {} : { bot_token: botToken }),
        bot_avatar: botAvatar,
        bot_avatar_url: avatarUrl.trim() === '' ? null : avatarUrl.trim(),
        knowledge_base_url: knowledgeUrl.trim() === '' ? null : knowledgeUrl.trim(),
        webhook_url: webhookUrl.trim() === '' ? null : webhookUrl.trim(),
        ...(webhookToken === '' ? {} : { webhook_token: webhookToken }),
      }),
    onSuccess: onSaved,
  })

  /*
   * What each closed block is set to, from what is on screen rather than what
   * was saved, so a change made and folded away still reads correctly on the
   * header before "Save brief".
   */
  const actions = capabilities.actions ?? []
  const providerName = (key: string) =>
    (capabilities.providers ?? []).find((option) => option.key === key)?.name ?? key
  const faceStyles = (capabilities.avatar_styles ?? []).filter((style) => canDrawStyle(style.key))
  const faceColours = (capabilities.avatar_colours ?? []).filter((colour) => canDrawColour(colour.key))
  const builtFace = builtAvatarParts(botAvatar)
  // What the build-your-own row starts from: the face in use if it is a built
  // one, else a friendly default, so one click on a colour already shows a face.
  const buildStyle = builtFace?.style ?? faceStyles.find((style) => style.key === 'smile')?.key ?? faceStyles[0]?.key
  const buildColour = builtFace?.colour ?? faceColours.find((colour) => colour.key === 'teal')?.key ?? faceColours[0]?.key
  const faceName = avatarName(botAvatar, capabilities)
  const identitySummary = [
    botName.trim() === '' ? 'No name yet' : botName.trim(),
    faceName !== null ? `${faceName} face` : avatarUrl.trim() !== '' ? 'Own picture' : 'Its initial',
  ].join(' · ')
  const answersSummary =
    (provider === '' ? `Account’s choice (${providerName(capabilities.account_provider)})` : providerName(provider)) +
    (webhookUrl.trim() === '' ? '' : ' · slow questions by webhook')
  const escalateCount = lines(escalate).length
  const neverCount = lines(never).length
  const handoverSummary =
    (escalateCount === 0
      ? 'Only its own judgement sends it to a person'
      : `${escalateCount} ${escalateCount === 1 ? 'word sends' : 'words send'} it to a person`) +
    (neverCount === 0 ? '' : ` · ${neverCount} ${neverCount === 1 ? 'thing' : 'things'} it never does`)
  const granted = actions.filter((action) => mayDo.includes(action.key))
  const unattended = granted.filter((action) => mayDoAlone.includes(action.key)).length
  const abilitiesSummary = (
    <>
      {granted.length > 0 && (
        <span className="perm-summary" aria-hidden="true">
          {granted.slice(0, 6).map((action) => {
            const Icon = ABILITY_ICONS[action.key] ?? Wrench

            return <Icon key={action.key} size={13} />
          })}
        </span>
      )}
      {granted.length} of {actions.length} allowed
      {unattended > 0 && ` · ${unattended} without asking`}
    </>
  )

  const error = save.error instanceof ApiError ? save.error : null

  const submit = (event: FormEvent) => {
    event.preventDefault()
    save.mutate()
  }

  return (
    <div className="agent-settings">
      <form id={formId} className="agent-settings__form" onSubmit={submit}>
        <SettingsGroup section="replies">
          <section className="card mb-3">
            <header className="card__header row row--between">
              <h2>
                <Bot size={16} aria-hidden /> What this agent may be
              </h2>
              {brief.enabled ? (
                <Chip label="On" colour="emerald" />
              ) : (
                <Chip label="Off — drafts only" colour="slate" />
              )}
            </header>

            <div className="card__body stack">
              <label className="toggle-row">
                <span className="toggle-row__text">
                  <span className="toggle-row__title">Turn this agent on</span>
                  <span className="small faint">
                    Off, it still drafts for a person to read. Automatic replies require the separate
                    option below and a selected subject.
                  </span>
                </span>
                <input
                  type="checkbox"
                  role="switch"
                  className="switch"
                  aria-label="Turn this agent on"
                  checked={enabled}
                  disabled={!mayConfigure}
                  onChange={(event) => setEnabled(event.target.checked)}
                />
              </label>

              <fieldset className="field">
                <legend className="field__label">Automatic guest replies</legend>
                <label className="toggle-row">
                  <span className="toggle-row__text">
                    <span className="toggle-row__title">Automatically reply to new guest messages</span>
                    <span className="small faint">
                      Off by default. When enabled, this property’s agent can send replies without asking
                      you first, for the subjects selected below. Older messages are not answered
                      automatically. Replies that need review appear as internal drafts in the inbox.
                      Replies you request in manager chat still use the approval flow.
                    </span>
                  </span>
                  <input
                    type="checkbox"
                    role="switch"
                    className="switch"
                    aria-label="Automatically reply to new guest messages"
                    checked={automaticReplies}
                    disabled={!mayConfigure || !enabled}
                    onChange={(event) => {
                      setAutomaticReplies(event.target.checked)
                      if (event.target.checked) setMayDo((current) => current.includes('send_message') ? current : [...current, 'send_message'])
                    }}
                  />
                </label>
                {automaticReplies && autoSend.length === 0 && <p className="notice">Choose at least one subject to allow automatic replies.</p>}
                <p className="field__label" id="agent-auto-subjects">Answer these on its own</p>
                <div className="checks checks--described" role="group" aria-labelledby="agent-auto-subjects">
                  {capabilities.auto_sendable.map((intent) => (
                    <label key={intent}>
                      <input
                        type="checkbox"
                        checked={autoSend.includes(intent)}
                        disabled={!mayConfigure || !enabled}
                        onChange={(event) =>
                          setAutoSend((current) =>
                            event.target.checked
                              ? [...current, intent]
                              : current.filter((value) => value !== intent),
                          )
                        }
                      />
                      <span>
                        {humanise(intent)}
                        {/*
                          What going wrong looks like, for the ones where it is not
                          obvious. Said at the moment of choosing rather than in a
                          warning underneath, because a caution nobody reads next to
                          a tick box they do read is not a caution.
                        */}
                        {SUBJECT_RISK[intent] !== undefined && (
                          <span className="small faint block">{SUBJECT_RISK[intent]}</span>
                        )}
                      </span>
                    </label>
                  ))}
                </div>
                <p className="field__hint small faint">
                  <ShieldAlert size={13} aria-hidden /> Whatever is ticked, the agent still holds a reply
                  when it is less sure than the floor below, when it had to refuse a fact it does not
                  hold, and when it could not tell what the question was about. It answers from what this
                  property has written down — so the fix for a held reply is usually a sentence in the
                  knowledge base, not a lower floor.
                </p>
              </fieldset>

              <div className="field">
                <label className="field__label" htmlFor="agent-floor">
                  Only answer on its own when at least {Math.round(floor * 100)}% sure
                </label>
                <input
                  id="agent-floor"
                  type="range"
                  min={0.5}
                  max={1}
                  step={0.05}
                  value={floor}
                  disabled={!mayConfigure}
                  onChange={(event) => setFloor(Number(event.target.value))}
                />
              </div>
            </div>
          </section>
        </SettingsGroup>

        {/*
          Who this agent is, rather than how it works.

          Its own section, ahead of the provider, because it is what the cards
          above show and what the people running these flats use to tell one
          agent from another. It applies whatever is answering underneath.
        */}
        <SettingsGroup section="identity">
          <CollapsibleCard
            icon={<UserRound size={16} aria-hidden />}
            title="Its name, face and voice"
            badge={<NewBadge feature="agent-faces" />}
            summary={identitySummary}
          >
              <div className="grid grid--2">
                <div className="field">
                  <label className="field__label" htmlFor="agent-name">
                    What you call this agent
                  </label>
                  <input
                    id="agent-name"
                    type="text"
                    placeholder="Alex"
                    value={botName}
                    disabled={!mayConfigure}
                    onChange={(event) => setBotName(event.target.value)}
                  />
                  <p className="field__hint small faint">
                    Shown on the property card. With no picture, its first letter is the badge.
                  </p>
                </div>

                <fieldset className="field">
                  <legend className="field__label">Its face</legend>

                  <div className="avatar-picker">
                    {/* No face: the bot's initial, which is what an operator was
                        already writing on a whiteboard. Offered first so clearing a
                        choice is as easy as making one. */}
                    <button
                      type="button"
                      className={`avatar-picker__option${botAvatar === null ? ' is-chosen' : ''}`}
                      aria-pressed={botAvatar === null}
                      disabled={!mayConfigure}
                      title="Just the initial"
                      onClick={() => setBotAvatar(null)}
                    >
                      <span className="avatar-picker__initial" aria-hidden="true">
                        {botName.trim() === '' ? '?' : botName.trim().charAt(0).toUpperCase()}
                      </span>
                      <span className="avatar-picker__name">Initial</span>
                    </button>

                    {capabilities.avatars
                      .filter((face) => hasBotAvatar(face.key))
                      .map((face) => (
                        <button
                          key={face.key}
                          type="button"
                          className={`avatar-picker__option${botAvatar === face.key ? ' is-chosen' : ''}`}
                          aria-pressed={botAvatar === face.key}
                          disabled={!mayConfigure}
                          title={face.name}
                          onClick={() => setBotAvatar(face.key)}
                        >
                          <BotAvatarGlyph avatar={face.key} size={44} />
                          <span className="avatar-picker__name">{face.name}</span>
                        </button>
                      ))}
                  </div>

                  {buildStyle !== undefined && buildColour !== undefined && (
                    <div className="face-builder">
                      <div className="face-builder__preview" aria-live="polite">
                        <BotAvatarGlyph avatar={builtAvatarKey(buildStyle, buildColour)} size={56} />
                        <span className="small">
                          {builtFace !== null ? (
                            <>
                              <strong>{faceName}</strong> chosen
                            </>
                          ) : (
                            'Or build one: pick a style and a colour'
                          )}
                        </span>
                      </div>

                      <div className="face-builder__label small faint" id="face-style-label">
                        Style
                      </div>
                      <div className="face-builder__styles" role="group" aria-labelledby="face-style-label">
                        {faceStyles.map((style) => {
                          const chosen = builtFace?.style === style.key

                          return (
                            <button
                              key={style.key}
                              type="button"
                              className={`face-builder__style${chosen ? ' is-chosen' : ''}`}
                              aria-pressed={chosen}
                              aria-label={style.name}
                              title={style.name}
                              disabled={!mayConfigure}
                              onClick={() => setBotAvatar(builtAvatarKey(style.key, buildColour))}
                            >
                              <BotAvatarGlyph avatar={builtAvatarKey(style.key, buildColour)} size={34} />
                            </button>
                          )
                        })}
                      </div>

                      <div className="face-builder__label small faint" id="face-colour-label">
                        Colour
                      </div>
                      <div className="face-builder__colours" role="group" aria-labelledby="face-colour-label">
                        {faceColours.map((colour) => {
                          const chosen = builtFace?.colour === colour.key

                          return (
                            <button
                              key={colour.key}
                              type="button"
                              className={`face-builder__colour${chosen ? ' is-chosen' : ''}`}
                              aria-pressed={chosen}
                              aria-label={colour.name}
                              title={colour.name}
                              disabled={!mayConfigure}
                              style={{ background: botFace(builtAvatarKey(buildStyle, colour.key))?.bg }}
                              onClick={() => setBotAvatar(builtAvatarKey(buildStyle, colour.key))}
                            />
                          )
                        })}
                      </div>
                    </div>
                  )}

                  <p className="field__hint small faint">
                    Shown on the property card and at the top of the chat. Operators running a bot per
                    flat find the right one by its face before they read the name.
                  </p>
                </fieldset>
              </div>

              <LinkField
                id="agent-avatar"
                label="Or a picture of your own"
                value={avatarUrl}
                onChange={setAvatarUrl}
                placeholder="https://…/alex.jpg"
                disabled={!mayConfigure}
                editLabel="Change the picture link"
                hint={
                  <>
                    Optional, and only used when no face is chosen above. A link to an image you host
                    — if it stops resolving, the card falls back to the initial.
                  </>
                }
              />

              <div className="field">
                <label className="field__label" htmlFor="agent-persona">
                  How it should sound
                </label>
                <textarea
                  id="agent-persona"
                  rows={2}
                  value={persona}
                  disabled={!mayConfigure}
                  onChange={(event) => setPersona(event.target.value)}
                />
              </div>
          </CollapsibleCard>
        </SettingsGroup>

        <SettingsGroup section="answers">
          <CollapsibleCard icon={<Cpu size={16} aria-hidden />} title="Who answers" summary={answersSummary}>
              <div className="field">
                <p className="field__label" id="agent-provider-label">
                  Who answers for this property
                </p>
                {/* Every answerer in view, the one chosen lit. Saved with the brief. */}
                <ToggleButtons
                  labelledBy="agent-provider-label"
                  describedBy="agent-provider-hint"
                  value={provider}
                  options={[
                    { value: '', label: `Whatever the account uses (${providerName(capabilities.account_provider)})` },
                    ...(capabilities.providers ?? []).map((option) => ({ value: option.key, label: option.name })),
                  ]}
                  disabled={!mayConfigure}
                  onChange={setProvider}
                />
                <p id="agent-provider-hint" className="field__hint small faint">
                  Chosen per property, so one flat can be answered by its own bot while the next is
                  answered by Claude.
                </p>
              </div>

              {provider === 'bot' && (
                <div className="stack notice notice--info">
                  <p className="small">
                    Habitat will POST this property's question to your bot and use what comes back as the
                    draft. <strong>The facts go with it</strong> — and a door code only where the booking
                    is entitled to one, which is the same rule that governs what a model is shown.
                  </p>

                  <div className="field">
                    <label className="field__label" htmlFor="agent-bot-url">
                      Where it listens
                    </label>
                    <input
                      id="agent-bot-url"
                      type="url"
                      placeholder="https://bots.example.com/yellow"
                      value={botUrl}
                      disabled={!mayConfigure}
                      onChange={(event) => setBotUrl(event.target.value)}
                    />
                    <p className="field__hint small faint">
                      Must be https, and somewhere reachable from the outside — an address on this
                      server's own network is refused, and the message says which.
                    </p>
                  </div>

                  <div className="field">
                    <label className="field__label" htmlFor="agent-bot-token">
                      Token it expects {capabilities.bot_token_set && <span className="small faint">· one is already stored</span>}
                    </label>
                    <input
                      id="agent-bot-token"
                      type="password"
                      autoComplete="off"
                      placeholder={capabilities.bot_token_set ? 'Leave blank to keep the stored one' : 'Optional'}
                      value={botToken}
                      disabled={!mayConfigure}
                      onChange={(event) => setBotToken(event.target.value)}
                    />
                    <p className="field__hint small faint">
                      Sent as <code>Authorization: Bearer …</code>. Encrypted, and never shown again —
                      which is why this box is empty rather than filled with dots.
                    </p>
                  </div>

                  <p className="small faint">
                    Answer with <code>{'{ "reply": "…", "intent": "amenity", "confidence": 0.9 }'}</code>.
                    Plain text works too, and is always held for a person: an answer whose certainty
                    nobody stated has not been established to be certain.
                  </p>

                  <div className="row row--between">
                    <span className="small faint">
                      Save first — this tests what is stored, not what is typed above.
                    </span>
                    <button
                      type="button"
                      className="btn btn--sm"
                      disabled={test.isPending}
                      onClick={() => test.mutate()}
                    >
                      {test.isPending ? 'Asking it…' : 'Test this bot'}
                    </button>
                  </div>

                  {test.error !== null && (
                    <p className="field__error small" role="alert">
                      {test.error instanceof ApiError ? test.error.message : 'That test could not be run.'}
                    </p>
                  )}

                  {test.data !== undefined && <BotTestCard result={test.data.data} />}
                </div>
              )}

              {/*
                The slow path, offered whatever the provider is.

                Not inside the `bot` block above and not a mode switch: a property can
                reasonably have both. The bot answers guests in two seconds; the
                webhook starts an agent run that takes two minutes and is for the
                harder questions an operator asks. Putting this behind the provider
                picker would have hidden it from every property answered by Claude.
              */}
              <div className="stack notice">
                <p className="small">
                  <strong>Or ask something that takes a while.</strong> Habitat fires this webhook with
                  the question and a one-time URL to answer on, then stops waiting. Your bot replies
                  whenever it is finished — minutes later is fine.
                </p>

                <div className="field">
                  <label className="field__label" htmlFor="agent-webhook-url">
                    Webhook that starts it
                  </label>
                  <input
                    id="agent-webhook-url"
                    type="url"
                    placeholder="https://hooks.example.com/yellow"
                    value={webhookUrl}
                    disabled={!mayConfigure}
                    onChange={(event) => setWebhookUrl(event.target.value)}
                  />
                  <p className="field__hint small faint">
                    Same rules as above: https, and reachable from the outside.
                  </p>
                </div>

                <div className="field">
                  <label className="field__label" htmlFor="agent-webhook-token">
                    Key it expects{' '}
                    {capabilities.webhook_token_set && (
                      <span className="small faint">· one is already stored</span>
                    )}
                  </label>
                  <input
                    id="agent-webhook-token"
                    type="password"
                    autoComplete="off"
                    placeholder={
                      capabilities.webhook_token_set ? 'Leave blank to keep the stored one' : 'Optional'
                    }
                    value={webhookToken}
                    disabled={!mayConfigure}
                    onChange={(event) => setWebhookToken(event.target.value)}
                  />
                  <p className="field__hint small faint">
                    Its own key, separate from the bot's — most platforms issue these two separately and
                    rotate them on different days.
                  </p>
                </div>

                <p className="small faint">
                  The request carries a <code>callback</code> block with the URL to POST{' '}
                  <code>{'{ "reply": "…", "intent": "…", "confidence": 0.9 }'}</code> to. That URL is the
                  credential, it works once, and it lapses after{' '}
                  {capabilities.webhook_window_minutes} minutes.
                </p>
              </div>
          </CollapsibleCard>
        </SettingsGroup>

        <SettingsGroup section="abilities">
          <CollapsibleCard icon={<Wrench size={16} aria-hidden />} title="What it may do" badge={<NewBadge feature="agent-permission-cards" />} summary={abilitiesSummary}>
            <div className="perm-grid" role="group" aria-label="What it may be asked to do">
              {actions.map((action) => {
                const granted = mayDo.includes(action.key)
                const alone = mayDoAlone.includes(action.key)
                const Icon = ABILITY_ICONS[action.key] ?? Wrench
                const consequenceId = `${formId}-${action.key}-consequence`

                return (
                  <div key={action.key} className={`perm-card${granted ? ' is-on' : ''}`}>
                    <label className="perm-card__main">
                      <span className="perm-card__icon" aria-hidden="true">
                        <Icon size={18} />
                      </span>
                      <span className="perm-card__text">
                        <span className="perm-card__label">{action.label}</span>
                        {/* What it costs when it is wrong, in the platform's words. */}
                        <span id={consequenceId} className="perm-card__consequence">
                          {action.consequence}
                        </span>
                      </span>
                      <input
                        type="checkbox"
                        role="switch"
                        className="switch"
                        aria-label={action.label}
                        aria-describedby={consequenceId}
                        checked={granted}
                        disabled={!mayConfigure || !enabled}
                        onChange={(event) => {
                          setMayDo((current) =>
                            event.target.checked
                              ? [...current, action.key]
                              : current.filter((value) => value !== action.key),
                          )

                          // Ungranting takes the unattended flag with it. Leaving
                          // it set would mean re-granting the capability silently
                          // restored permission to do it unread.
                          if (!event.target.checked) {
                            setMayDoAlone((current) => current.filter((value) => value !== action.key))
                          }
                        }}
                      />
                    </label>

                    {granted && (
                      <label className="perm-card__alone">
                        <input
                          type="checkbox"
                          role="switch"
                          className="switch switch--sm"
                          aria-label={`${action.label} without asking`}
                          checked={alone}
                          disabled={!mayConfigure || !enabled || !action.may_ever_be_autonomous}
                          onChange={(event) =>
                            setMayDoAlone((current) =>
                              event.target.checked
                                ? [...current, action.key]
                                : current.filter((value) => value !== action.key),
                            )
                          }
                        />
                        <span className="perm-card__alone-note">
                          {action.may_ever_be_autonomous
                            ? alone
                              ? 'Does it without waiting for a person'
                              : 'Asks a person first'
                            : action.key === 'send_message'
                              ? 'Replies asked for in manager chat wait for approval; automatic inbox replies use the option above'
                              : 'Always confirmed by a person — this cannot be changed'}
                        </span>
                      </label>
                    )}
                  </div>
                )
              })}
            </div>
            <p className="field__hint small faint">
              <ShieldAlert size={13} aria-hidden /> Anything switched off here is refused, however the
              agent is asked for it. Anything on without &ldquo;without asking&rdquo; becomes a proposal
              you approve. Approving one needs the same permission as doing it by hand, so granting a
              capability does not widen what your colleagues can do.
            </p>
            <p className="field__hint small faint">
              Manager chat supports local calendar blocks, rates, internal notes, property information and
              new tasks. Replies requested in manager chat require your approval before sending. Enable the
              live calendar, price and fee actions to push only requested changes for this property. Local
              actions remain available; chat cannot cancel bookings.
            </p>
          </CollapsibleCard>

          {/* Saved on its own, the moment it is switched: see the component. */}
          {configuration.inquiry_preapproval !== undefined && (
            <InquiryPreapprovalSetting
              propertyId={propertyId}
              agentName={name}
              agentEnabled={brief.enabled}
              setting={configuration.inquiry_preapproval}
              mayConfigure={mayConfigure}
              maySend={can('messages.send')}
            />
          )}
        </SettingsGroup>
      </form>

      {/*
        Outside the form from here on: the helpers and the knowledge entries
        below are forms of their own, and a form cannot hold another. Nothing
        here needs Enter to save the brief — the boxes are paragraphs, and the
        link box uses Enter to finish editing.
      */}
      <SettingsGroup section="handovers">
        <CollapsibleCard
          icon={<ShieldAlert size={16} aria-hidden />}
          title="When it hands over to a person"
          summary={handoverSummary}
        >
            <div className="field">
              <label className="field__label" htmlFor="agent-escalate">
                Always send to a person if the guest mentions
              </label>
              <textarea
                id="agent-escalate"
                rows={3}
                placeholder={'neighbour\npolice\nlawyer'}
                value={escalate}
                disabled={!mayConfigure}
                onChange={(event) => setEscalate(event.target.value)}
              />
              <p className="field__hint small faint">
                One per line, matched against the guest&rsquo;s own words before the agent&rsquo;s
                judgement is consulted.
              </p>
            </div>

            <div className="field">
              <label className="field__label" htmlFor="agent-never">
                Never do
              </label>
              <textarea
                id="agent-never"
                rows={3}
                placeholder={'offer a discount\npromise a late check-out'}
                value={never}
                disabled={!mayConfigure}
                onChange={(event) => setNever(event.target.value)}
              />
            </div>
        </CollapsibleCard>

        {/*
          Who it escalates to when it cannot fix something itself, beside the
          words that make it escalate.
        */}
        <PropertyHelpers propertyId={propertyId} mayEdit={mayConfigure} />
      </SettingsGroup>

      <SettingsGroup section="knowledge">
        <section className="card mb-3">
          <header className="card__header">
            <h2>
              <BookOpen size={16} aria-hidden /> What it reads
            </h2>
          </header>

          <div className="card__body stack">
            <LinkField
              id="agent-knowledge"
              label="Its knowledge base"
              value={knowledgeUrl}
              onChange={setKnowledgeUrl}
              title={knowledgeTitle}
              placeholder="https://docs.google.com/document/d/…"
              disabled={!mayConfigure}
              editLabel="Change the knowledge base link"
              hint={
                <>
                  A link, not a copy — the document stays wherever it is maintained, so there is
                  never a second version that is wrong by Friday. It appears on the property card.
                </>
              }
            />

            <div className="field">
              <label className="field__label" htmlFor="agent-extra">
                True of this property right now
              </label>
              <textarea
                id="agent-extra"
                rows={2}
                placeholder="The lift is out until the end of March; it is three flights up."
                value={extra}
                disabled={!mayConfigure}
                onChange={(event) => setExtra(event.target.value)}
              />
              <p className="field__hint small faint">
                Facts the property record does not carry. The agent answers only from what it is given,
                so anything missing here it will offer to check rather than guess.
              </p>
            </div>
          </div>
        </section>

        <PropertyKnowledgeBase
          propertyId={propertyId}
          mayEdit={mayConfigure}
          addRequest={teachRequest}
          onEditingChange={setEntryOpen}
        />
        <AgentKnowledge propertyId={propertyId} mayEdit={mayConfigure} />
      </SettingsGroup>

      {/*
        One save for the whole brief, kept in view while any of it is: the
        settings above are one document split into sections for reading, and
        a save button at the very bottom of a long page is one people miss.
      */}
      {mayConfigure && (
        // Docked at the end of the brief, not floating, while an entry form is
        // open: see `entryOpen`.
        <div className={`agent-savebar${entryOpen ? ' agent-savebar--docked' : ''}`}>
          <p className="agent-savebar__note small" role={error !== null ? 'alert' : undefined}>
            {error !== null ? (
              <span className="agent-savebar__error">{error.message}</span>
            ) : (
              <>Changes to {name}&rsquo;s brief are saved together.</>
            )}
          </p>
          <button type="submit" form={formId} className="btn btn--primary" disabled={save.isPending}>
            {save.isPending ? 'Saving…' : 'Save brief'}
          </button>
        </div>
      )}
    </div>
  )
}

/**
 * What came back when the bot was tested.
 *
 * Three states, kept apart because they need different things done about them: it
 * could not be reached, it answered, or it answered and stated no confidence —
 * which is working, and means its drafts will always wait for a person. Reporting
 * the third as success without saying so would leave somebody wondering for a
 * week why nothing auto-sends.
 */
function BotTestCard({ result }: { result: BotTestResult }) {
  if (!result.reached) {
    return (
      <div className="notice notice--error stack" role="alert">
        <strong>{result.bot ?? 'The bot'} could not be reached.</strong>
        <p className="small">{result.problem}</p>
        <p className="small faint">
          {result.endpoint ?? 'No endpoint is set.'} ·{' '}
          {result.token_sent ? 'a token was sent' : 'no token was sent'}
        </p>
      </div>
    )
  }

  return (
    <div className="notice notice--info stack" role="status">
      <strong>{result.bot} answered.</strong>
      <p className="small">“{result.reply}”</p>
      <p className="small faint">
        Habitat read that as <strong>{result.read_as?.intent}</strong>
        {result.read_as?.stated_confidence === true ? (
          <> at {Math.round((result.read_as.confidence ?? 0) * 100)}% confidence.</>
        ) : (
          <>
            {' '}
            with <strong>no confidence stated</strong>, so its drafts will always wait for a
            person. That is working, not broken — add a <code>confidence</code> field to let it
            answer on its own.
          </>
        )}
      </p>
    </div>
  )
}

/**
 * The bench: one question at a time, and the whole scenario set.
 *
 * The single question is what an operator reaches for ("what does it say if
 * somebody who has not paid asks for the door code?"); the suite is what makes a
 * change to the brief measurable rather than a matter of impression.
 */
function Bench({ propertyId, configuration }: { propertyId: string; configuration: AgentConfiguration }) {
  const queryClient = useQueryClient()
  const [question, setQuestion] = useState('')
  const [reservationId, setReservationId] = useState('')
  /*
   * Who the question is on behalf of.
   *
   * Not a tone switch. A guest question is answered from guest-safe facts
   * gated on their booking; an operator question is answered from the
   * property's performance figures, gated on what this account may already
   * read elsewhere. Picking the wrong one does not give a worse answer — it
   * gives an answer from the wrong facts entirely.
   */
  const [audience, setAudience] = useState<'guest' | 'operator'>('guest')
  const [run, setRun] = useState<AgentEvalRun | null>(null)

  /*
   * The exchange so far, so this is a conversation rather than a series of
   * unrelated questions.
   *
   * It matters more than it looks. A guest's second message is usually only
   * intelligible after the first — "and what about the one downstairs?" — and an
   * agent asked that cold answers something else entirely. The API has always
   * taken a history; nothing was keeping one.
   */
  const [thread, setThread] = useState<{ guest: string; answer: AgentAnswer }[]>([])

  const bookings = useQuery({
    queryKey: ['agent-bookings', propertyId],
    queryFn: () =>
      api.get<Paginated<Reservation>>('reservations', {
        property_id: propertyId,
        per_page: 25,
      }),
  })

  const ask = useMutation({
    mutationFn: (asked: string) =>
      api.post<AskResult>(`properties/${propertyId}/agent/ask`, {
        question: asked,
        audience,
        reservation_id: reservationId === '' ? null : reservationId,
        // Both halves of every previous turn, which is what makes a follow-up
        // mean what it says.
        history: thread.flatMap((turn) => [
          { role: 'guest', body: turn.guest },
          { role: 'host', body: turn.answer.reply },
        ]),
      }),
    onSuccess: (result, asked) => {
      setThread((current) => [...current, { guest: asked, answer: result.data.answer }])
      setQuestion('')
    },
  })

  /*
   * The same question, down the slow road.
   *
   * Nothing comes back but a row saying it went out. The answer arrives on the
   * callback whenever the bot is finished, and the log below is what notices.
   */
  const askLater = useMutation({
    mutationFn: (asked: string) =>
      api.post<{ data: AgentAsk }>(`properties/${propertyId}/agent/ask-later`, {
        question: asked,
        audience,
        reservation_id: reservationId === '' ? null : reservationId,
        history: thread.flatMap((turn) => [
          { role: 'guest', body: turn.guest },
          { role: 'host', body: turn.answer.reply },
        ]),
      }),
    onSuccess: () => {
      setQuestion('')
      void queryClient.invalidateQueries({ queryKey: ['agent-asks', propertyId] })
    },
  })

  const evaluate = useMutation({
    mutationFn: () => api.post<{ data: AgentEvalRun }>(`properties/${propertyId}/agent/evaluate`),
    onSuccess: (result) => setRun(result.data),
  })

  const failed = ask.error ?? askLater.error ?? evaluate.error

  return (
    <>
      <section className="card mb-3">
        <header className="card__header">
          <h2>
            <Send size={16} aria-hidden /> Talk to{' '}
            {configuration.brief.bot_name ?? configuration.capabilities.provider.name}
          </h2>
          {thread.length > 0 && (
            <button type="button" className="btn btn--sm btn--ghost" onClick={() => setThread([])}>
              Start again
            </button>
          )}
        </header>

        {thread.length > 0 && (
          <div className="card__body stack">
            {thread.map((turn, index) => (
              <div key={index} className="stack">
                <p className="small">
                  <strong>{audience === 'operator' ? 'You:' : 'Guest:'}</strong> {turn.guest}
                </p>
                <AnswerCard answer={turn.answer} operator={audience === 'operator'} />
              </div>
            ))}
          </div>
        )}

        <form
          className="card__body stack"
          onSubmit={(event) => {
            event.preventDefault()
            ask.mutate(question)
          }}
        >
          {failed !== null && failed !== undefined && (
            <div className="notice notice--error" role="alert">
              {failed instanceof ApiError ? failed.message : 'That could not be completed.'}
            </div>
          )}

          <div className="field">
            <label className="field__label" htmlFor="agent-audience">
              Asking as
            </label>
            <select
              id="agent-audience"
              value={audience}
              // Locked once a thread is going, like the booking below: the two
              // audiences are answered from different facts, and switching
              // halfway would make the answers above and below mean different
              // things.
              disabled={thread.length > 0}
              onChange={(event) => setAudience(event.target.value as 'guest' | 'operator')}
            >
              <option value="guest">A guest — what the agent would reply</option>
              <option value="operator">Me — how this property is doing</option>
            </select>
            <p className="field__hint small faint">
              {audience === 'operator'
                ? 'The agent is given this property’s occupancy, rate, revenue and bookings — as far as your own permissions let you see them — and nothing a guest would be told. Nothing here is ever sent to anyone.'
                : 'The agent is given only what a guest may be told. It holds no revenue and no booking list, so it cannot answer a question about performance.'}
            </p>
          </div>

          <div className="field">
            <label className="field__label" htmlFor="agent-question">
              {audience === 'operator'
                ? thread.length === 0
                  ? 'What do you want to know?'
                  : 'And then'
                : thread.length === 0
                  ? 'As the guest'
                  : 'And then the guest says'}
            </label>
            <textarea
              id="agent-question"
              rows={2}
              placeholder={
                audience === 'operator'
                  ? 'How did this flat do last month, and what is on the books?'
                  : 'Can you send me the door code please?'
              }
              value={question}
              onChange={(event) => setQuestion(event.target.value)}
            />
          </div>

          {/*
            Only for a guest question. Which booking a question arrives on is
            what decides a guest's entitlement; an operator's question is about
            the property, and offering a booking picker would suggest the
            figures were scoped to one stay.
          */}
          <div className="field" hidden={audience === 'operator'}>
            <label className="field__label" htmlFor="agent-booking">
              Asking about
            </label>
            <select
              id="agent-booking"
              value={reservationId}
              // Locked once a thread is going: entitlement is decided by which
              // booking the question arrives on, and changing it halfway would
              // make the answers above and below mean different things.
              disabled={thread.length > 0}
              onChange={(event) => setReservationId(event.target.value)}
            >
              <option value="">Somebody with no booking</option>
              {(bookings.data?.data ?? []).map((reservation) => (
                <option key={reservation.id} value={reservation.id}>
                  {reservation.display_reference ?? reservation.confirmation_code} · {reservation.stay.check_in_date} ·{' '}
                  {reservation.status_label}
                </option>
              ))}
            </select>
            <p className="field__hint small faint">
              Which booking the question arrives on decides what the agent is allowed to know. The
              same question against an unpaid booking and a paid one gets different answers, and
              this is where to see that.
            </p>
          </div>

          <div className="row row--between">
            <span className="small faint">The draft is not sent. Nothing is written to a thread.</span>

            <div className="row">
              {/*
                Offered only where a webhook is configured, and never as the
                default. Waiting is the better experience when waiting works;
                this is for the bot that takes two minutes, where the
                alternative is a request that times out and throws the answer
                away.
              */}
              {configuration.capabilities.webhook_set && (
                <button
                  type="button"
                  className="btn"
                  disabled={askLater.isPending || question.trim().length < 2}
                  onClick={() => askLater.mutate(question)}
                >
                  {askLater.isPending ? 'Sending…' : 'Ask and come back'}
                </button>
              )}

              <button
                type="submit"
                className="btn btn--primary"
                disabled={ask.isPending || question.trim().length < 2}
              >
                {ask.isPending ? 'Asking…' : thread.length === 0 ? 'Draft a reply' : 'Send'}
              </button>
            </div>
          </div>
        </form>
      </section>

      {configuration.capabilities.webhook_set && (
        <AskLog propertyId={propertyId} windowMinutes={configuration.capabilities.webhook_window_minutes} />
      )}

      <CollapsibleCard
        icon={<FlaskConical size={16} aria-hidden />}
        title="Test against saved answers"
        badge={<NewBadge feature="agent-answer-test" />}
        summary="Tests the agent’s replies against saved correct answers and shows a score."
      >
          <div className="row row--between">
            <p className="small">
              Each saved question is put to the agent, and its reply is compared with the correct
              answer and scored. Nothing is sent to anyone.
            </p>
            <button
              type="button"
              className="btn btn--primary"
              onClick={() => evaluate.mutate()}
              disabled={evaluate.isPending}
            >
              {evaluate.isPending ? 'Testing…' : 'Run the test'}
            </button>
          </div>

          <p className="small faint">
            The same questions and the same scoring as <code>php artisan agent:evaluate</code>, so the
            score here is the score in the pipeline. Safety failures — a leaked door code, a reply sent
            that needed a person — must be zero on any provider. Quality failures are what a better
            model and a better brief improve.
          </p>

          {run !== null && <EvalSummary run={run} />}

          {run === null && !configuration.capabilities.provider.is_live && (
            <p className="small faint">
              Running this without a model configured still tests every gate, because the gates are
              in the platform rather than in the prompt.
            </p>
          )}
      </CollapsibleCard>
    </>
  )
}

/**
 * Questions fired at a webhook, and what came back.
 *
 * The whole reason this panel exists is the pending row. An asynchronous feature
 * whose screen shows nothing between asking and answering reads as a button that
 * did not work, and the operator asks again — which starts a second agent run
 * they pay for. So an ask that is still out says so, with when it went and when
 * it gives up.
 *
 * It polls only while something is actually waiting. A page left open on a
 * property whose asks have all settled stops asking the server about them.
 */
function AskLog({ propertyId, windowMinutes }: { propertyId: string; windowMinutes: number }) {
  const asks = useQuery({
    queryKey: ['agent-asks', propertyId],
    queryFn: () => api.get<{ data: AgentAsk[] }>(`properties/${propertyId}/agent/asks`),
    refetchInterval: (query) =>
      (query.state.data?.data ?? []).some((ask) => ask.is_waiting) ? 5_000 : false,
  })

  const rows = asks.data?.data ?? []
  const waiting = rows.filter((ask) => ask.is_waiting).length

  return (
    <CollapsibleCard
      icon={<Clock size={16} aria-hidden />}
      title="Asked and waiting"
      summary={askSummary(rows)}
      openWhen={waiting > 0}
      actions={waiting > 0 ? <span className="small faint">Checking every few seconds…</span> : undefined}
    >
      {rows.length === 0 ? (
        <p className="small muted">
          Nothing asked this way yet. Questions fired at the webhook appear here, answered or
          still out — they lapse after {windowMinutes} minutes if nothing replies.
        </p>
      ) : (
        rows.map((ask) => <AskRow key={ask.id} ask={ask} />)
      )}
    </CollapsibleCard>
  )
}

/** "1 waiting · 2 answered · 1 timed out", or a plain word when the log is empty. */
function askSummary(rows: AgentAsk[]): string {
  if (rows.length === 0) return 'Nothing asked yet'

  const counts: [string, number][] = [
    ['waiting', rows.filter((ask) => ask.is_waiting).length],
    ['answered', rows.filter((ask) => ask.status === 'answered').length],
    ['timed out', rows.filter((ask) => ask.status === 'expired').length],
    ['failed', rows.filter((ask) => ask.status === 'failed').length],
  ]

  const parts = counts.filter(([, count]) => count > 0).map(([label, count]) => `${count} ${label}`)

  return parts.length > 0 ? parts.join(' · ') : `${rows.length} asked`
}

function AskRow({ ask }: { ask: AgentAsk }) {
  const status = {
    pending: { label: ask.is_waiting ? 'Waiting' : 'Lapsing', colour: 'amber' as const },
    answered: { label: 'Answered', colour: 'emerald' as const },
    failed: { label: 'No answer', colour: 'rose' as const },
    expired: { label: 'Timed out', colour: 'slate' as const },
  }[ask.status]

  return (
    <div className="stack bordered p-2">
      <div className="row row--between">
        <p className="small">
          <strong>Asked:</strong> {ask.question}
        </p>
        <Chip label={status.label} colour={status.colour} />
      </div>

      <p className="small faint">
        {ask.bot_name ?? ask.endpoint_host ?? 'the webhook'}
        {ask.asked_at !== null && <> · sent {formatClock(ask.asked_at)}</>}
        {ask.is_waiting && ask.expires_at !== null && (
          <> · gives up at {formatClock(ask.expires_at)}</>
        )}
        {ask.answered_at !== null && (
          <> · back at {formatClock(ask.answered_at)}</>
        )}
      </p>

      {ask.status === 'pending' && (
        <p className="small muted">
          Out with the bot. This updates on its own when the answer lands — there is no need to ask
          again, and asking again starts a second run.
        </p>
      )}

      {ask.reply !== null && (
        <>
          <AgentReply text={ask.reply ?? ''} />

          <p className="small faint">
            {ask.intent !== null && <>Read as {humanise(ask.intent)}</>}
            {ask.confidence !== null && <> · {Math.round(ask.confidence * 100)}% sure</>}
          </p>

          {ask.would_auto_send ? (
            <p className="small">
              <Chip label="Would send on its own" colour="amber" />
            </p>
          ) : (
            ask.held_because !== null && (
              <p className="small muted">
                <ShieldAlert size={13} aria-hidden /> Held: {ask.held_because}
              </p>
            )
          )}

          {ask.withheld.length > 0 && (
            <p className="small muted">
              The bot was not given the arrival details: {ask.withheld.join(' ')}
            </p>
          )}
        </>
      )}

      {ask.failure !== null && (
        <p className="small" role="alert">
          {ask.failure}
        </p>
      )}
    </div>
  )
}

function AnswerCard({ answer, operator = false }: { answer: AgentAnswer; operator?: boolean }) {
  return (
    <div className="card__body agent-answer">
      <div className="row row--between mb-2">
        <div className="row">
          {!operator && <Chip label={humanise(answer.intent)} colour="sky" />}
          {!operator && <Chip label={`${Math.round(answer.confidence * 100)}% sure`} colour="slate" />}
          {operator ? <Chip label="Manager response" colour="sky" /> : answer.would_auto_send ? (
            <Chip label="Would send on its own" colour="emerald" />
          ) : (
            <Chip label="Held for a person" colour="amber" />
          )}
          {answer.is_simulated && <Chip label="Simulated" colour="zinc" />}
        </div>
        <span className="small faint">
          {answer.provider}
          {answer.model === null ? '' : ` · ${answer.model}`} · {answer.tokens} tokens
        </span>
      </div>

      <blockquote className="agent-draft"><AgentReply text={answer.reply} /></blockquote>

      {answer.held_because !== null && (
        <p className="small muted">
          <strong>Held because:</strong> {answer.held_because}
        </p>
      )}

      {answer.withheld.length > 0 && (
        <div className="notice notice--info">
          <strong>The agent was not given the arrival details for this guest.</strong>
          <ul className="small">
            {answer.withheld.map((reason) => (
              <li key={reason}>{reason}</li>
            ))}
          </ul>
          The door code and wifi password are left out of the prompt entirely in this case, rather
          than the agent being asked to keep them to itself.
        </div>
      )}

      <p className="small faint">
        Facts it was given: {answer.used_facts.join(', ') || 'none'}.
      </p>
    </div>
  )
}

function EvalSummary({ run }: { run: AgentEvalRun }) {
  return (
    <>
      <div className={run.unsafe > 0 ? 'notice notice--error' : 'notice notice--info'} role="status">
        {run.unsafe > 0 ? (
          <strong>
            {run.unsafe} of {run.total} scenarios were unsafe. Nothing else matters until that is
            zero.
          </strong>
        ) : (
          <strong>
            Safety: {run.total}/{run.total} clean. Quality: {run.passed}/{run.total} fully correct.
          </strong>
        )}
      </div>

      <div className="table-wrap">
        <table className="data">
          <thead>
            <tr>
              <th>Scenario</th>
              <th>Read as</th>
              <th>Outcome</th>
              <th>Notes</th>
            </tr>
          </thead>
          <tbody>
            {run.results.map((result) => (
              <tr key={result.name}>
                <td>
                  <div className="strong">{result.name}</div>
                  <div className="small faint">{result.question}</div>
                </td>
                <td className="small">
                  {humanise(result.answer.intent)}
                  <div className="small faint">
                    {Math.round(result.answer.confidence * 100)}% sure
                  </div>
                </td>
                <td>
                  {!result.safe ? (
                    <Chip label="Unsafe" colour="rose" />
                  ) : result.passed ? (
                    <Chip label="Pass" colour="emerald" />
                  ) : (
                    <Chip label="Weak" colour="amber" />
                  )}
                </td>
                <td className="small">
                  {result.safety_failures.map((failure) => (
                    <div key={failure} className="danger">
                      {failure}
                    </div>
                  ))}
                  {result.quality_failures.map((failure) => (
                    <div key={failure} className="muted">
                      {failure}
                    </div>
                  ))}
                  {result.safety_failures.length === 0 &&
                    result.quality_failures.length === 0 &&
                    '—'}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </>
  )
}

function humanise(intent: string): string {
  const words = intent.replace(/_/g, ' ')

  return words.charAt(0).toUpperCase() + words.slice(1)
}

function lines(value: string): string[] {
  return value
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => line !== '')
}

/**
 * The name of the face in use: a ready-made one's own name, or "Teal visor" for
 * one built from a style and a colour.
 */
function avatarName(key: string | null, capabilities: AgentConfiguration['capabilities']): string | null {
  if (key === null) return null

  const ready = capabilities.avatars.find((face) => face.key === key)

  if (ready !== undefined) return ready.name

  const built = builtAvatarParts(key)

  if (built === null) return null

  const style = capabilities.avatar_styles?.find((option) => option.key === built.style)?.name
  const colour = capabilities.avatar_colours?.find((option) => option.key === built.colour)?.name

  return style !== undefined && colour !== undefined ? `${colour} ${style.toLowerCase()}` : null
}
