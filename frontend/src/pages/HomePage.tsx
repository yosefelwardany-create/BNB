import { useEffect, useMemo, useRef, useState, type CSSProperties } from 'react'
import { CalendarDays, Users } from 'lucide-react'
import { homeApi, type HomeAttention, type HomeFocus } from '@/api/home'
import { useMediaQuery } from '@/components/inbox/guestSidebarState'
import { AgentPicker } from '@/components/home/AgentPicker'
import { Alerts, NeedsYouButton, NeedsYouDialog } from '@/components/home/Attention'
import { Brief, BriefLine, type SinceLastVisit } from '@/components/home/Brief'
import { Composer } from '@/components/home/Composer'
import { DeskButton, type DeskActions } from '@/components/home/DeskButton'
import { dayName } from '@/components/home/dayName'
import { DayPicker, EarlierDay } from '@/components/home/EarlierDays'
import { HomeContext, type HomeTools } from '@/components/home/HomeContext'
import { accentOf, agentsCount, desksFor, HABITAT } from '@/components/home/people'
import { Scene } from '@/components/home/Scene'
import { Starters } from '@/components/home/Starters'
import { suggestionsFor } from '@/components/home/suggestions'
import { Transcript } from '@/components/home/Transcript'
import { useConversation } from '@/components/home/useConversation'
import { usePutAway } from '@/components/home/usePutAway'
import { useSize } from '@/components/home/useSize'
import { moveBetweenDesks } from '@/components/home/web'
import { useAuth } from '@/lib/auth'
import { useLively } from '@/lib/motionLevel'

/** Desks in the room before the rest wait behind "All agents". */
const DESKS = 10
const ALERTS = 3
/** Width a desk takes where they stand in a row, on a phone or wherever the web would not fit round the brief. */
const IN_A_ROW = 92

/** Away this long, coming back counts as arriving again. */
const AWAY_MS = 10 * 60_000

type Sheet = 'agents' | 'add' | 'needs' | 'days'

/**
 * Habitat Home: the room the team is already working in.
 *
 * Before anything is said, the agents sit round the brief and the composer on
 * a slow web of light. Once a conversation starts they settle along the edges
 * and the day's words take the middle. Who is being spoken to changes only
 * when the person presses something; pointing at a desk or a notice shows
 * more about it and nothing else.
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
  const [preview, setPreview] = useState<{ key: string | null; propertyId: string | null } | null>(null)
  const box = useRef<HTMLTextAreaElement>(null)
  const { ref: stage, width, height } = useSize({ width: 1040, height: 700 })
  const phone = useMediaQuery('(max-width: 880px)')
  const lively = useLively()
  const putAway = usePutAway(scope, room?.attention)
  const since = useSinceLastVisit(talk.room)

  const date = today?.date ?? room?.today ?? null
  const entries = today?.entries ?? []
  const talking = earlier !== null || entries.length > 0 || talk.outgoing !== null
  // Too narrow or too short for desks to stand clear of the brief.
  const compact = phone || width < 700 || (!talking && height < 520)

  const urgent = attention.filter((item) => item.severity === 'interrupt' && !putAway.isAway(item.key))
  const forward = urgent.slice(0, phone ? 1 : ALERTS)
  const away = compact ? [] : forward.flatMap((item) => item.property_id ?? [])

  // Ready at once at a desk. On a phone it would throw the keyboard up.
  useEffect(() => {
    if (window.matchMedia?.('(pointer: coarse)').matches === true) return
    if (document.activeElement === null || document.activeElement === document.body) box.current?.focus()
  }, [])

  // Escape leaves whatever is being looked at; who is spoken to stays.
  useEffect(() => {
    const leave = (event: KeyboardEvent) => {
      if (event.key === 'Escape') setPreview(null)
    }
    window.addEventListener('keydown', leave)

    return () => window.removeEventListener('keydown', leave)
  }, [])

  const choosing = focus.mode === 'group'
  const actions: DeskActions = {
    selected: focus.property_ids,
    choosing,
    onPreview: (propertyId) => setPreview(propertyId === null ? null : { key: null, propertyId }),
    onPick: (id, several) => {
      if (!several) {
        setFocus({ mode: 'agent', property_ids: [id], record: null })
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
    setPreview(null)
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

  const spokenTo = agents.find((agent) => agent.property_id === focus.property_ids[0])
  const looked = agents.find((agent) => agent.property_id === preview?.propertyId)
  const lit = preview !== null ? looked : focus.mode === 'agent' ? spokenTo : undefined
  const style = {
    '--desk-accent': accentOf(lit),
    // Looking at somebody tints the room, never the box: that would look like a change of who is spoken to.
    '--spoken-accent': accentOf(focus.mode === 'agent' ? spokenTo : undefined),
  } as CSSProperties

  const inARow = Math.min(8, Math.max(3, Math.floor((width - 78) / IN_A_ROW)))
  const desks = desksFor(agents, compact ? inARow : DESKS, focus.property_ids)
  // What stands in the middle has to stay inside the ring of desks.
  const folded = phone ? focus.mode !== 'habitat' : width < 960 || height < 640
  const crowded = folded || focus.mode === 'group' || (since?.changes.length ?? 0) > 0
  const starters = phone || !crowded ? 5 : height < 640 ? 1 : 2
  const sides = desks.filter((agent) => !away.includes(agent.property_id))
  const left = sides.slice(0, Math.ceil(sides.length / 2))
  const right = sides.slice(left.length)
  const side = (who: typeof desks, name: string) =>
    who.length > 0 && (
      <div className={`home-side home-side--${name}`} role="group" aria-label={`Agents, ${name}`} onKeyDown={moveBetweenDesks}>
        {who.map((agent, index) => (
          <DeskButton key={agent.property_id} agent={agent} size={76} tabIndex={index === 0 ? 0 : -1} actions={actions} />
        ))}
      </div>
    )

  const turning =
    lively && !talking && !compact && talk.text === '' && preview === null && focus.mode === 'habitat' && sheet === null

  return (
    <HomeContext.Provider value={tools}>
      <div
        className="home fill-page"
        style={style}
        data-phase={talking ? 'talk' : 'room'}
        data-folded={folded ? true : undefined}
        data-shape={compact ? 'strip' : 'web'}
        data-tint={lit === undefined ? undefined : preview !== null ? 'preview' : 'focus'}
        data-alerts={forward.length > 0 ? true : undefined}
        data-lively={lively ? true : undefined}
      >
        <header className="home-top">
          <div className="home-top__day">
            <h1>{date === null ? 'Home' : dayName(earlier ?? date)}</h1>
            {room !== undefined && (
              <span className="home-top__zone">
                {room.workspace.timezone.split('/').pop()?.replace(/_/g, ' ')} time, {room.workspace.timezone_label}
              </span>
            )}
          </div>
          {talking && earlier === null && room !== undefined && <BriefLine room={room} since={since} />}
          <div className="home-top__ways">
            <button type="button" className="btn btn--sm btn--ghost" onClick={() => setSheet('days')}>
              <CalendarDays size={15} aria-hidden /> Earlier days
            </button>
            {agents.length > 0 && !compact && (
              <button type="button" className="btn btn--sm btn--ghost" onClick={() => setSheet('agents')}>
                <Users size={15} aria-hidden /> All agents ({agents.length})
              </button>
            )}
            <NeedsYouButton count={attention.length} urgent={urgent.length > 0} onClick={() => setSheet('needs')} />
          </div>
        </header>

        <div className="home-stage" ref={stage}>
          <div className="home-centre">
            {earlier !== null ? (
              <EarlierDay date={earlier} onBack={() => setEarlier(null)} />
            ) : (
              <>
                {talking ? (
                  <Transcript key={today?.date ?? 'today'} entries={entries} outgoing={talk.outgoing} label="Today’s conversation" />
                ) : (
                  <Brief room={room} since={since} folded={folded} />
                )}

                {talk.turnedFrom !== null && today !== undefined && (
                  <p className="home-newday" role="status">
                    It is now {dayName(today.date)}, a new day. {dayName(talk.turnedFrom)} is under Earlier days, and what you
                    were typing is still here.{' '}
                    <button type="button" className="link-button" onClick={talk.dismissTurn}>
                      Got it
                    </button>
                  </p>
                )}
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
                  onAddAgents={() => setSheet('add')}
                />

                {!talking && (
                  <Starters
                    key={focus.mode}
                    words={suggestionsFor(focus, agents, attention)}
                    limit={starters}
                    onPick={(words) => {
                      talk.type(words)
                      box.current?.focus()
                    }}
                  />
                )}
              </>
            )}
          </div>

          {compact ? (
            agents.length > 0 && (
              <div className="home-strip" role="group" aria-label="Agents" onKeyDown={moveBetweenDesks}>
                {desks.map((agent) => (
                  <DeskButton key={agent.property_id} agent={agent} size={64} actions={actions} />
                ))}
                <button type="button" className="home-strip__all" onClick={() => setSheet('agents')}>
                  <Users size={18} aria-hidden />
                  All agents ({agents.length})
                </button>
              </div>
            )
          ) : talking ? (
            <>
              {side(left, 'left')}
              {forward.length === 0 && side(right, 'right')}
            </>
          ) : (
            desks.length > 0 && (
              <Scene agents={desks} width={width} height={height} turning={turning} away={away} actions={actions} />
            )
          )}
        </div>

        {forward.length > 0 && (
          <Alerts
            items={forward}
            waiting={urgent.length - forward.length}
            agents={agents}
            previewed={preview?.key ?? null}
            withDesks={!compact}
            actions={{
              onPreview: (item) => setPreview(item === null ? null : { key: item.key, propertyId: item.property_id }),
              onOpen: openItem,
            }}
            onPutAway={(key) => {
              putAway.putAway(key)
              setPreview(null)
            }}
            onAll={() => setSheet('needs')}
          />
        )}

        {!compact && !talking && agents.length > 1 && (
          <button
            type="button"
            className="btn btn--sm btn--ghost home-several"
            aria-pressed={choosing}
            onClick={() => setFocus(choosing ? HABITAT : several(focus))}
          >
            {choosing ? 'Stop choosing' : 'Choose several agents'}
          </button>
        )}

        <p className="sr-only" aria-live="polite">
          {forward[0] === undefined ? '' : `Needs you: ${forward[0].title}${forward[0].property_name === null ? '' : `, ${forward[0].property_name}`}`}
        </p>

        {sheet === 'needs' && <NeedsYouDialog items={attention} onOpen={openItem} onClose={() => setSheet(null)} />}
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
            title={sheet === 'add' ? 'Add agents' : 'All agents'}
            description="What you say goes only to the agents you choose."
            agents={agents}
            picked={focus.property_ids}
            several={sheet === 'add' || choosing}
            confirmLabel={(count) => (count === 1 ? 'Talk to this agent' : `Talk to these ${agentsCount(count)}`)}
            onClose={() => setSheet(null)}
            onOne={(id) => {
              setSheet(null)
              setEarlier(null)
              setFocus({ mode: 'agent', property_ids: [id], record: null })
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
function useSinceLastVisit(room: ReturnType<typeof useConversation>['room']): SinceLastVisit | null {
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

  return read.since
}
