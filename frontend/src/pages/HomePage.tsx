import { useEffect, useMemo, useRef, useState } from 'react'
import { BellRing, CalendarDays, Users } from 'lucide-react'
import { homeApi, type HomeAttention, type HomeFocus } from '@/api/home'
import { useMediaQuery } from '@/components/inbox/guestSidebarState'
import { AgentPicker } from '@/components/home/AgentPicker'
import { Aura } from '@/components/home/Aura'
import { auraOf } from '@/components/home/auraOf'
import type { BotActions } from '@/components/home/BotButton'
import { Bots } from '@/components/home/Bots'
import { Composer } from '@/components/home/Composer'
import { dayName } from '@/components/home/dayName'
import { DayPicker, EarlierDay } from '@/components/home/EarlierDays'
import { HomeContext, type HomeTools } from '@/components/home/HomeContext'
import { Lines } from '@/components/home/Lines'
import { NeedsYou } from '@/components/home/NeedsYou'
import { Caveats, Opening, Since } from '@/components/home/Opening'
import { accentOf, agentsCount, HABITAT, inView, lightOf, type SinceLastVisit } from '@/components/home/people'
import { Starters } from '@/components/home/Starters'
import { suggestionsFor } from '@/components/home/suggestions'
import { Transcript } from '@/components/home/Transcript'
import { useConversation } from '@/components/home/useConversation'
import { useSize } from '@/components/home/useSize'
import { useSlide } from '@/components/home/useSlide'
import { useAuth } from '@/lib/auth'
import { useLively } from '@/lib/motionLevel'

/** Bots over the chat at once; the rest are one press away, under Agents. */
const MOST_BOTS = 10

/** Away this long, coming back counts as arriving again. */
const AWAY_MS = 10 * 60_000

type Sheet = 'agents' | 'add' | 'needs' | 'days'

/**
 * Habitat Home: one conversation, with the agents floating over it.
 *
 * Before anything is said, the box is in the middle, under how the day stands
 * and over a line from each agent. Once somebody starts writing it goes down
 * to the bottom and the page above it is the conversation's. Everything else
 * waits in a drawer until it is asked for. Who is being spoken to changes only when the person
 * presses something; pointing at a bot shows its property and nothing else.
 */
export function HomePage() {
  const { session } = useAuth()
  const scope = `${session?.user.id ?? ''}:${session?.organization?.id ?? ''}`

  return <Room key={scope} scope={scope} />
}

function Room({ scope }: { scope: string }) {
  const talk = useConversation(scope)
  const { focus, setFocus } = talk
  const room = talk.room.data
  const today = talk.today.data
  const agents = useMemo(() => room?.agents ?? [], [room?.agents])
  const attention = useMemo(() => room?.attention ?? [], [room?.attention])

  const [sheet, setSheet] = useState<Sheet | null>(null)
  const [earlier, setEarlier] = useState<string | null>(null)
  const [looked, setLooked] = useState<string | null>(null)
  /** Pressed into, or written in: the box belongs at the bottom. */
  const [writing, setWriting] = useState(false)
  const box = useRef<HTMLTextAreaElement>(null)
  const middle = useRef<HTMLDivElement>(null)
  const { ref: stage, width, height } = useSize({ width: 1240, height: 760 })
  const phone = useMediaQuery('(max-width: 880px)')
  const lively = useLively()
  const { since, dismiss: dismissSince } = useSinceLastVisit(talk.room)

  const date = today?.date ?? room?.today ?? null
  const entries = today?.entries ?? []
  const talking = earlier !== null || entries.length > 0 || talk.outgoing !== null
  // On a phone the box is under the thumb from the start.
  const low = phone || talking || writing || talk.text !== ''
  useSlide(middle, low ? 'low' : 'middle', lively && !phone)

  // Ready at once at a desk. On a phone it would throw the keyboard up.
  useEffect(() => {
    if (window.matchMedia?.('(pointer: coarse)').matches === true) return
    if (document.activeElement === null || document.activeElement === document.body) box.current?.focus()
  }, [])

  // Escape leaves whatever is being looked at, and an empty box goes back up; who is spoken to stays.
  useEffect(() => {
    const leave = (event: KeyboardEvent) => {
      if (event.key !== 'Escape') return
      setLooked(null)
      setWriting(false)
    }
    window.addEventListener('keydown', leave)

    return () => window.removeEventListener('keydown', leave)
  }, [])

  const choosing = focus.mode === 'group'
  const speakTo = (id: string) => setFocus({ mode: 'agent', property_ids: [id], record: null })
  const actions: BotActions = {
    selected: focus.property_ids,
    choosing,
    onPreview: setLooked,
    onPick: (id, several) => {
      if (!several) {
        speakTo(id)
      } else {
        const ids = focus.property_ids
        setFocus({
          mode: 'group',
          property_ids: ids.includes(id) && choosing ? ids.filter((other) => other !== id) : [...new Set([...ids, id])],
          record: null,
        })
      }
    },
  }

  const openItem = (item: HomeAttention) => {
    setSheet(null)
    setLooked(null)
    setEarlier(null)
    void talk.open(
      item.key,
      item.property_id === null ? HABITAT : { mode: 'agent', property_ids: [item.property_id], record: null },
    )
  }

  const tools: HomeTools = {
    timezone: today?.timezone ?? room?.workspace.timezone ?? 'UTC',
    agents,
    readOnly: earlier !== null,
    asking: talk.outgoing !== null,
    press: async (button) => {
      if (button.kind === 'ask') {
        await talk.ask(button.message, { mode: button.mode, property_ids: button.property_ids, record: button.record })
      } else if (button.kind === 'tool') {
        await talk.press(button.tool, button.arguments, button.property_ids)
      }
    },
    prepare: talk.prepare,
    keepEntry: (entry) => talk.keep(null, [entry]),
    keepReply: talk.keepReply,
    openDay: (date) => setEarlier(date === today?.date ? null : date),
  }

  const spokenTo = agents.filter((agent) => focus.property_ids.includes(agent.property_id))
  // Nobody's colour while it is Habitat that is spoken to.
  const colours = earlier === null ? focus.property_ids.flatMap((id) => spokenTo.find((agent) => agent.property_id === id)?.color ?? []) : []
  const shown = inView(agents, phone ? agents.length : MOST_BOTS, focus.property_ids)
  const speaking = focus.mode === 'habitat' ? agents : spokenTo
  const urgent = agents.filter((agent) => lightOf(agent) === 'urgent')
  // Room left for lines once the bots, the headline, the box and the buttons have theirs.
  const most = Math.min(low ? 6 : 4, Math.max(2, Math.floor((height - (low ? 420 : 560)) / 58)))

  return (
    <HomeContext.Provider value={tools}>
      <Aura colours={colours} />
      <div
        className="home fill-page"
        style={{ ...auraOf(colours), ...(colours.length === 1 ? { '--agent': accentOf(spokenTo[0]) } : {}) }}
        data-phase={talking ? 'talk' : 'room'}
        data-box={low ? 'low' : 'middle'}
        data-audience={colours.length === 0 ? 'habitat' : colours.length === 1 ? 'agent' : 'group'}
        data-lively={lively ? true : undefined}
      >
        <header className="home-top">
          <div className="home-top__ways">
            <button
              type="button"
              className="home-quiet"
              aria-label={attention.length > 0 ? `Needs you (${attention.length})` : 'Needs you'}
              onClick={() => setSheet('needs')}
            >
              <BellRing size={15} aria-hidden /> Needs you
              {attention.length > 0 && <span className={`home-count${urgent.length > 0 ? ' is-urgent' : ''}`}>{attention.length}</span>}
            </button>
            {agents.length > 0 && (
              <button type="button" className="home-quiet" onClick={() => setSheet('agents')}>
                <Users size={15} aria-hidden /> Agents
              </button>
            )}
            <button type="button" className="home-quiet" onClick={() => setSheet('days')}>
              <CalendarDays size={15} aria-hidden /> Earlier days
            </button>
          </div>
          <div className="home-top__day">
            <h1>{date === null ? 'Home' : dayName(earlier ?? date)}</h1>
            {room !== undefined && (
              <span>
                {room.workspace.name}, {room.workspace.timezone.split('/').pop()?.replace(/_/g, ' ')} time
              </span>
            )}
          </div>
        </header>

        <div className="home-stage" ref={stage}>
          {shown.length > 0 && <Bots agents={shown} width={width} small={low} looked={looked} actions={actions} />}

          <div className="home-centre">
            {earlier !== null ? (
              <EarlierDay date={earlier} onBack={() => setEarlier(null)} />
            ) : (
              <>
                {talking ? (
                  <Transcript key={today?.date ?? 'today'} entries={entries} outgoing={talk.outgoing} label="Today’s conversation" />
                ) : (
                  <>
                    <Opening room={room} agents={agents} focus={focus} />
                    <div className="home-words">
                      {speaking.length > 0 && (
                        <Lines
                          key={focus.mode}
                          agents={speaking}
                          attention={attention.filter((item) =>
                            focus.mode === 'habitat' ? true : item.property_id !== null && focus.property_ids.includes(item.property_id),
                          )}
                          slip={focus.mode === 'habitat' ? (room?.brief.slip ?? null) : null}
                          most={most}
                          onAgent={speakTo}
                          onItem={openItem}
                        />
                      )}
                      {/* What still needs somebody already stands in a line above. */}
                      {focus.mode === 'habitat' && <Since since={since} settled agents={agents} timezone={tools.timezone} />}
                    </div>
                  </>
                )}

                <div className="home-say" ref={middle}>
                  {talk.turnedFrom !== null && today !== undefined && (
                    <p className="home-newday" role="status">
                      It is now {dayName(today.date)}, a new day. {dayName(talk.turnedFrom)} is under Earlier days, and what you
                      were typing is still here.{' '}
                      <button type="button" className="link-button" onClick={talk.dismissTurn}>
                        Got it
                      </button>
                    </p>
                  )}
                  {talking && <Since since={since} agents={agents} timezone={tools.timezone} onDismiss={dismissSince} />}
                  <LoadErrors talk={talk} />

                  <Composer
                    ref={box}
                    focus={focus}
                    agents={agents}
                    text={talk.text}
                    sending={talk.outgoing !== null}
                    unsent={talk.unsent}
                    onType={talk.type}
                    onSend={() => void talk.send()}
                    onFocus={setFocus}
                    onStart={() => setWriting(true)}
                    // The bots are pressed one by one; on a phone, and after that, from the list.
                    onAddAgents={() => (phone || choosing ? setSheet('add') : setFocus(several(focus)))}
                  />
                  <Caveats room={room} />

                  {/* A start, until somebody has one. On a phone the box never moves, and these stay over it. */}
                  {!talking && (phone || !low) && (
                    <Starters
                      suggestions={suggestionsFor(focus, agents, attention)}
                      onPick={(words) => {
                        talk.type(words)
                        box.current?.focus()
                      }}
                    />
                  )}
                </div>
              </>
            )}
          </div>
        </div>

        <p className="sr-only" aria-live="polite">
          {urgent.length === 0 ? '' : `${agentsCount(urgent.length)} ${urgent.length === 1 ? 'needs' : 'need'} you now`}
        </p>

        {sheet === 'needs' && <NeedsYou items={attention} agents={agents} onOpen={openItem} onClose={() => setSheet(null)} />}
        {sheet === 'days' && date !== null && (
          <DayPicker
            today={date}
            shown={earlier}
            onPick={(date) => {
              setEarlier(date)
              setSheet(null)
            }}
            onClose={() => setSheet(null)}
          />
        )}
        {(sheet === 'agents' || sheet === 'add') && (
          <AgentPicker
            title={sheet === 'add' ? 'Add agents' : 'Agents'}
            className="home-drawer"
            description="What you say goes only to the agents you choose."
            agents={agents}
            picked={focus.property_ids}
            several={sheet === 'add' || choosing}
            confirmLabel={(count) => (count === 1 ? 'Talk to this agent' : `Talk to these ${agentsCount(count)}`)}
            onClose={() => setSheet(null)}
            onOne={(id) => {
              setSheet(null)
              setEarlier(null)
              speakTo(id)
            }}
            onDone={(ids) => {
              setSheet(null)
              setEarlier(null)
              setFocus({ mode: ids.length === 1 ? 'agent' : 'group', property_ids: ids, record: null })
            }}
          />
        )}
      </div>
    </HomeContext.Provider>
  )
}

/** Choosing several starts from whoever is being spoken to. */
function several(focus: HomeFocus): HomeFocus {
  return { mode: 'group', property_ids: focus.property_ids, record: null }
}

function LoadErrors({ talk }: { talk: ReturnType<typeof useConversation> }) {
  const { room, today } = talk
  const agentsMissing = room.isError && room.data === undefined
  const dayMissing = today.isError && today.data === undefined
  if (!agentsMissing && !dayMissing) return null

  return (
    <p className="home-error" role="alert">
      {agentsMissing && dayMissing
        ? 'Home could not be loaded.'
        : agentsMissing
          ? 'Your agents could not be loaded. You can still ask Habitat.'
          : 'Today’s conversation could not be loaded.'}{' '}
      <button
        type="button"
        className="link-button"
        onClick={() => {
          if (agentsMissing) void room.refetch()
          if (dayMissing) void today.refetch()
        }}
      >
        Try again
      </button>
    </p>
  )
}

/**
 * What changed since the last visit, as it stood on arriving.
 *
 * The visit is recorded once the room has been drawn, so the next poll has
 * nothing to say; what was read on the way in stays until the person has been
 * away long enough to arrive again.
 */
function useSinceLastVisit(room: ReturnType<typeof useConversation>['room']): { since: SinceLastVisit | null; dismiss: () => void } {
  const [arrival, setArrival] = useState({ number: 1, after: 0 })
  const [read, setRead] = useState<{ number: number; since: SinceLastVisit | null }>({ number: 0, since: null })
  const { data, dataUpdatedAt, refetch } = room

  if (data !== undefined && read.number !== arrival.number && dataUpdatedAt >= arrival.after) {
    setRead({ number: arrival.number, since: data.since_last_visit })
  }

  useEffect(() => {
    if (read.number > 0) homeApi.visit().catch(() => undefined)
  }, [read.number])

  useEffect(() => {
    let left = 0
    const onChange = () => {
      if (document.visibilityState === 'hidden') {
        left = Date.now()
      } else if (left > 0 && Date.now() - left > AWAY_MS) {
        setArrival((current) => ({ number: current.number + 1, after: Date.now() }))
        void refetch()
      }
    }
    document.addEventListener('visibilitychange', onChange)

    return () => document.removeEventListener('visibilitychange', onChange)
  }, [refetch])

  return { since: read.since, dismiss: () => setRead((current) => ({ ...current, since: null })) }
}
