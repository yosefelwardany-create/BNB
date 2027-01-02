import { useCallback, useEffect, useRef, useState } from 'react'
import { homeApi, type HomeDayView } from '@/api/home'

/**
 * What is half-written to Habitat, to each agent and to the group.
 *
 * Each keeps its own text, so looking in on an agent never carries words meant
 * for everybody to one of them. Kept in this browser at once and on the
 * server a moment later, so it survives a reload, midnight and a change of
 * device. The server's copy is taken only when it is newer and the box has
 * not been typed in here.
 */

interface Kept {
  body: string
  /** When the text was last written, by the server's clock once it has it. */
  at: string
  /** Typed in since this page opened: nothing may replace it. */
  touched: boolean
  /** The server has had this text, so its absence there means it was sent. */
  synced: boolean
}

type Drafts = Record<string, Kept>

const SAVE_AFTER_MS = 800

const storageKey = (scope: string) => `habitat.home-drafts:${scope}`

function readLocal(scope: string): Drafts {
  try {
    const raw = JSON.parse(localStorage.getItem(storageKey(scope)) ?? '{}') as Record<string, Partial<Kept>>

    return Object.fromEntries(
      Object.entries(raw)
        .filter(([, kept]) => typeof kept.body === 'string' && kept.body !== '')
        .map(([key, kept]) => [
          key,
          { body: kept.body ?? '', at: kept.at ?? '', touched: false, synced: kept.synced === true },
        ]),
    )
  } catch {
    return {}
  }
}

function writeLocal(scope: string, drafts: Drafts): void {
  try {
    const worth = Object.entries(drafts).filter(([, kept]) => kept.body !== '')
    if (worth.length === 0) localStorage.removeItem(storageKey(scope))
    else localStorage.setItem(storageKey(scope), JSON.stringify(Object.fromEntries(worth)))
  } catch {
    // Private mode: the server still has it.
  }
}

const newer = (a: string, b: string) => (Date.parse(a) || 0) > (Date.parse(b) || 0)

/** The server's copies, where they may replace what is here. */
function merge(drafts: Drafts, server: HomeDayView['drafts']): Drafts {
  const next: Drafts = {}

  for (const [key, kept] of Object.entries(drafts)) {
    // Sent or cleared on another device.
    if (server[key] === undefined && !kept.touched && kept.synced) continue
    next[key] = kept
  }

  for (const [key, theirs] of Object.entries(server)) {
    const mine = next[key]
    if (mine !== undefined && (mine.touched || !newer(theirs.updated_at, mine.at))) continue
    next[key] = { body: theirs.body, at: theirs.updated_at, touched: false, synced: true }
  }

  return next
}

export function useDrafts(scope: string, server: HomeDayView['drafts'] | undefined) {
  const [drafts, setDrafts] = useState<Drafts>(() => readLocal(scope))
  const [merged, setMerged] = useState<HomeDayView['drafts'] | undefined>(undefined)
  const timers = useRef(new Map<string, number>())
  const latest = useRef(drafts)

  useEffect(() => {
    latest.current = drafts
  }, [drafts])

  if (server !== undefined && server !== merged) {
    setMerged(server)
    setDrafts(merge(drafts, server))
  }

  const save = useCallback(
    (key: string) => {
      timers.current.delete(key)
      const body = latest.current[key]?.body ?? ''

      homeApi
        .draft(key, body)
        .then(({ data }) =>
          setDrafts((current) => {
            const kept = current[key]
            if (kept === undefined || kept.body !== body) return current
            const next = {
              ...current,
              // An emptied box is done with once the server knows it too.
              [key]: { ...kept, at: data.updated_at, synced: true, touched: body !== '' && kept.touched },
            }
            writeLocal(scope, next)

            return next
          }),
        )
        // Still in this browser, and saved again with the next word.
        .catch(() => undefined)
    },
    [scope],
  )

  const change = useCallback(
    (key: string, to: (body: string) => string) => {
      setDrafts((current) => {
        const kept = current[key]
        const next = {
          ...current,
          [key]: { body: to(kept?.body ?? ''), at: new Date().toISOString(), touched: true, synced: kept?.synced ?? false },
        }
        writeLocal(scope, next)

        return next
      })

      window.clearTimeout(timers.current.get(key))
      timers.current.set(
        key,
        window.setTimeout(() => save(key), SAVE_AFTER_MS),
      )
    },
    [save, scope],
  )

  // Leaving the page does not lose the last second of typing.
  useEffect(() => {
    const due = timers.current

    return () => {
      for (const [key, timer] of [...due]) {
        window.clearTimeout(timer)
        save(key)
      }
    }
  }, [save])

  return {
    read: (key: string) => drafts[key]?.body ?? '',
    write: (key: string, body: string) => change(key, () => body),
    /** A message that was not sent, back in its box ahead of anything typed since. */
    putBack: (key: string, body: string) => change(key, (since) => (since.trim() === '' ? body : `${body}\n${since}`)),
  }
}
