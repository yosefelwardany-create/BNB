import { useCallback, useEffect, useRef, useState } from 'react'
import { ApiError } from '@/api/client'

/**
 * Saving as the cleaner taps, on whatever signal a stairwell has.
 *
 * Each tap is queued under its key (a checklist item), and only the latest
 * value for a key is sent: three quick taps on one item are one save. Saves
 * go one at a time, in order. When the network fails, or the server is down
 * for a moment, nothing is lost: the queue waits and tries again when the
 * phone is back online, and every few seconds until then. A refusal (the
 * server answered no, with its reason) is handed back to the caller, which
 * puts the item back as it was and says why.
 */

export type SyncState = 'saved' | 'saving' | 'offline'

export interface Autosave<V> {
  save: (key: string, value: V) => void
  state: SyncState
  /** Keys still waiting to be saved. */
  pending: string[]
}

function retryable(error: unknown): boolean {
  if (!(error instanceof ApiError)) return true
  return error.status >= 500 || error.status === 408 || error.status === 429
}

export function useAutosave<V, R = unknown>({
  send,
  onSaved,
  onRefused,
  retryMs = 8000,
}: {
  send: (key: string, value: V) => Promise<R>
  onSaved?: (key: string, value: V, result: R) => void
  onRefused?: (key: string, value: V, error: ApiError) => void
  retryMs?: number
}): Autosave<V> {
  const queue = useRef(new Map<string, V>())
  const running = useRef(false)
  const timer = useRef<number | null>(null)
  const alive = useRef(true)
  const handlers = useRef({ send, onSaved, onRefused })
  const [state, setState] = useState<SyncState>('saved')
  const [pending, setPending] = useState<string[]>([])

  useEffect(() => {
    handlers.current = { send, onSaved, onRefused }
  })

  const pump = useCallback(async () => {
    if (running.current) return
    running.current = true

    try {
      while (alive.current && queue.current.size > 0) {
        const first = queue.current.entries().next().value
        if (first === undefined) break
        const [key, value] = first
        setState('saving')

        try {
          const result = await handlers.current.send(key, value)
          if (queue.current.get(key) === value) queue.current.delete(key)
          handlers.current.onSaved?.(key, value, result)
        } catch (error) {
          if (retryable(error)) {
            if (!alive.current) return
            setState('offline')
            if (timer.current !== null) window.clearTimeout(timer.current)
            timer.current = window.setTimeout(() => {
              timer.current = null
              void pumpRef.current()
            }, retryMs)
            return
          }

          if (queue.current.get(key) === value) queue.current.delete(key)
          handlers.current.onRefused?.(key, value, error as ApiError)
        } finally {
          if (alive.current) setPending([...queue.current.keys()])
        }
      }

      if (alive.current) setState('saved')
    } finally {
      running.current = false
    }
  }, [retryMs])

  const pumpRef = useRef(pump)
  useEffect(() => {
    pumpRef.current = pump
  }, [pump])

  useEffect(() => {
    alive.current = true
    const online = () => {
      if (timer.current !== null) {
        window.clearTimeout(timer.current)
        timer.current = null
      }
      void pumpRef.current()
    }
    window.addEventListener('online', online)

    return () => {
      alive.current = false
      window.removeEventListener('online', online)
      if (timer.current !== null) window.clearTimeout(timer.current)
    }
  }, [])

  const save = useCallback((key: string, value: V) => {
    queue.current.delete(key)
    queue.current.set(key, value)
    setPending([...queue.current.keys()])
    // Waiting out a failure: this tap goes with the next try.
    if (timer.current === null) void pumpRef.current()
    else setState('offline')
  }, [])

  return { save, state, pending }
}

/** "Saved", "Saving…", "Offline — will retry". */
export function syncWords(state: SyncState): string {
  if (state === 'saving') return 'Saving…'
  if (state === 'offline') return 'Offline — will retry'
  return 'Saved'
}
