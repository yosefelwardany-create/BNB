import { useState, type ReactNode } from 'react'
import type { HomeEntry } from '@/api/home'
import { EntryView } from '@/components/home/EntryView'
import { agentsCount, speaker } from '@/components/home/people'
import type { Outgoing } from '@/components/home/useConversation'
import { useStickToBottom } from '@/lib/useStickToBottom'

/** The day's conversation, oldest first, held at the latest unless somebody scrolls up to read. */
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
  const list = useStickToBottom<HTMLDivElement>('.home-turn')

  return (
    <div className="home-transcript" ref={list} role="region" aria-label={label} tabIndex={0}>
      <div className="home-transcript__inner">
        {top}
        {inTurns(entries).map((turn) =>
          turn.length === 1 ? (
            turn.map((entry) => (
              <div key={entry.id} className="home-turn">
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
          <article className="home-entry home-entry--operator home-turn is-sending" aria-label="You, sending">
            <p className="home-entry__to">Sending…</p>
            <div className="home-entry__words">{outgoing.body}</div>
          </article>
        )}
      </div>
      <Announcer entries={entries} />
    </div>
  )
}

function answeredBy(turn: HomeEntry[]): string {
  return agentsCount(turn.filter((entry) => entry.role === 'agent').length)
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

  // Two notes from Habitat about the same message are two entries, not a set of answers.
  return turns.flatMap((turn) => (turn.some((entry) => entry.role === 'agent') ? [turn] : turn.map((entry) => [entry])))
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
