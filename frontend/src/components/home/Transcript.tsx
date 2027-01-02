import { useCallback, useLayoutEffect, useRef, useState, type ReactNode } from 'react'
import type { HomeEntry } from '@/api/home'
import { EntryView } from '@/components/home/EntryView'
import { agentsCount, speaker } from '@/components/home/people'
import type { Outgoing } from '@/components/home/useConversation'
import { useStickToBottom } from '@/lib/useStickToBottom'

/** What was asked, or opened: where reading the latest begins. */
const STARTS = '.home-turn--starts'

/**
 * The day's conversation, oldest first, held at the latest unless somebody
 * scrolls up to read. Whatever is asked next comes into view with its answer
 * under it, also when the answer before it was too long to see whole.
 */
export function Transcript({
  entries,
  outgoing,
  top,
  label,
}: {
  entries: HomeEntry[]
  outgoing?: Outgoing | null
  top?: ReactNode
  label: string
}) {
  const stick = useStickToBottom<HTMLDivElement>(STARTS)
  const box = useRef<HTMLDivElement | null>(null)
  const list = useCallback(
    (element: HTMLDivElement | null) => {
      box.current = element

      return stick(element)
    },
    [stick],
  )

  const latest = outgoing != null ? 'outgoing' : entries.filter(starts).at(-1)?.id
  const shown = useRef(latest)
  useLayoutEffect(() => {
    if (shown.current === latest) return
    shown.current = latest
    const element = box.current
    const turn = [...(element?.querySelectorAll<HTMLElement>(STARTS) ?? [])].at(-1)
    if (element === null || turn === undefined) return
    element.scrollTop += turn.getBoundingClientRect().top - element.getBoundingClientRect().top - AIR
  }, [latest])

  return (
    <div className="home-transcript" ref={list} role="region" aria-label={label} tabIndex={0}>
      <div className="home-transcript__inner">
        {top}
        {inTurns(entries).map((turn) =>
          turn.length === 1 ? (
            turn.map((entry) => (
              <div key={entry.id} className={`home-turn${starts(entry) ? ' home-turn--starts' : ''}`}>
                <EntryView entry={entry} />
              </div>
            ))
          ) : (
            <section key={turn[0]?.id} className="home-turn home-set" aria-label={`Answers from ${answeredBy(turn)}`}>
              <p className="home-set__label">{answeredBy(turn)} answered</p>
              {turn.map((entry) => (
                <EntryView key={entry.id} entry={entry} />
              ))}
            </section>
          ),
        )}
        {outgoing != null && (
          <article className="home-entry home-entry--operator home-turn home-turn--starts is-sending" aria-label="You, sending">
            <p className="home-entry__to">Sending…</p>
            <div className="home-entry__words">{outgoing.body}</div>
          </article>
        )}
      </div>
      <Announcer entries={entries} />
    </div>
  )
}

/** Room left above what was asked when it is brought to the top. */
const AIR = 16

/** Said by the person, or opened by them: not an answer to something above it. */
function starts(entry: HomeEntry): boolean {
  return entry.role === 'operator' || entry.reply_to_id === null
}

function answeredBy(turn: HomeEntry[]): string {
  return agentsCount(agentsIn(turn))
}

function agentsIn(turn: HomeEntry[]): number {
  return new Set(turn.filter((entry) => entry.role === 'agent').map((entry) => entry.author.property_id)).size
}

/**
 * Answers to one question to a group, kept together: Habitat's summary first,
 * then each agent for itself, in the order they came.
 */
function inTurns(entries: HomeEntry[]): HomeEntry[][] {
  const turns: HomeEntry[][] = []
  const sets = new Map<string, HomeEntry[]>()

  for (const entry of entries) {
    // Whatever was said next closes the set: nothing is moved back above it.
    if (entry.role === 'operator') sets.clear()
    const set = entry.reply_to_id === null ? undefined : sets.get(entry.reply_to_id)
    if (set !== undefined) {
      set.push(entry)
      continue
    }

    const turn = [entry]
    turns.push(turn)
    if (entry.reply_to_id !== null && entry.role !== 'operator') sets.set(entry.reply_to_id, turn)
  }

  for (const turn of turns) turn.sort((a, b) => Number(b.role === 'habitat') - Number(a.role === 'habitat'))

  // Two answers by one agent, or by Habitat, are two entries and not a set.
  return turns.flatMap((turn) => (agentsIn(turn) > 1 || turn.length === 1 ? [turn] : turn.map((entry) => [entry])))
}

/** New answers said aloud, politely. What was there when the page opened is not news. */
function Announcer({ entries }: { entries: HomeEntry[] }) {
  const [known] = useState(() => new Set(entries.filter((entry) => entry.status !== 'pending').map((entry) => entry.id)))
  const latest = entries.filter((entry) => entry.role !== 'operator' && entry.status !== 'pending' && !known.has(entry.id)).at(-1)

  return (
    <p className="sr-only" aria-live="polite">
      {latest === undefined ? '' : `${speaker(latest)} answered. ${(latest.body ?? latest.action?.title ?? '').slice(0, 200)}`}
    </p>
  )
}
