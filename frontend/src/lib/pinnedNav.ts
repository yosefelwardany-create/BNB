import { useCallback, useMemo, useRef, useState } from 'react'
import { api } from '@/api/client'
import type { SessionUser } from '@/api/types'
import { useAuth } from '@/lib/auth'
import { toast } from '@/lib/toast'

/**
 * The sidebar pages a person pinned to the top, in their order.
 *
 * Kept on their account (display preferences, through the profile endpoint),
 * so the pages somebody reaches for follow them to another device. A change
 * shows at once and is saved behind it; if the save fails it is put back as
 * it was, with a toast saying so, rather than left on screen looking saved.
 *
 * The list may name a page this person cannot open (a permission taken away
 * since they pinned it). It is kept, so it comes back if the permission does,
 * and the sidebar simply never draws it.
 */

const NONE: string[] = []

export interface PinnedNav {
  /** Every pinned path, in order, including any the sidebar does not draw. */
  paths: string[]
  onChange: (next: string[]) => void
}

export function usePinnedNav(): PinnedNav {
  const { session, updateUser } = useAuth()
  const stored = session?.user.display?.pinned_nav
  const saved = useMemo(() => stored ?? NONE, [stored])

  // What the account holds, until somebody changes it here. A new session
  // (signing in, another account, a save from Settings) is the truth again.
  const [shown, setShown] = useState({ from: saved, paths: saved })
  if (shown.from !== saved) setShown({ from: saved, paths: saved })

  // One save at a time, and only the newest list after it: dragging three
  // pages into place is three changes but should not be three racing writes.
  const busy = useRef(false)
  const waiting = useRef<string[] | null>(null)

  const save = useCallback(
    async (first: string[], held: string[]) => {
      busy.current = true
      let user: SessionUser | null = null

      try {
        let sending: string[] | null = first

        while (sending !== null) {
          waiting.current = null
          user = (await api.patch<{ data: SessionUser }>('auth/profile', { display: { pinned_nav: sending } })).data
          sending = waiting.current
        }

        updateUser(user as SessionUser)
      } catch {
        waiting.current = null

        // Back to what the account holds, which is what will be there on the
        // next visit. A pin that only looks saved is worse than none.
        const back = user?.display?.pinned_nav ?? held
        setShown((current) => ({ ...current, paths: back }))
        if (user !== null) updateUser(user)

        toast('Your pinned pages could not be saved', {
          tone: 'error',
          body: 'They are back as they were. Try again in a moment.',
        })
      } finally {
        busy.current = false
      }
    },
    [updateUser],
  )

  const onChange = useCallback(
    (next: string[]) => {
      setShown((current) => ({ ...current, paths: next }))

      if (busy.current) {
        waiting.current = next
        return
      }

      void save(next, saved)
    },
    [save, saved],
  )

  return { paths: shown.paths, onChange }
}

/** The list with this page added at the end, once. */
export function pin(paths: string[], to: string): string[] {
  return [...paths.filter((path) => path !== to), to]
}

export function unpin(paths: string[], to: string): string[] {
  return paths.filter((path) => path !== to)
}

/**
 * Put the drawn pins in a new order, leaving any undrawn ones where they were.
 *
 * `order` is the pinned pages the sidebar shows, rearranged. The places they
 * held in the full list are filled with them in their new order, so a page
 * hidden from this person neither moves nor is lost.
 */
export function arrange(paths: string[], order: string[]): string[] {
  const drawn = new Set(order)
  const next = [...paths]
  let index = 0

  paths.forEach((path, slot) => {
    if (drawn.has(path)) next[slot] = order[index++] ?? path
  })

  return next
}

/** One drawn pin moved up (-1) or down (+1) among the drawn ones. */
export function moveBy(paths: string[], drawn: string[], to: string, delta: number): string[] | null {
  const from = drawn.indexOf(to)
  const target = from + delta

  if (from === -1 || target < 0 || target >= drawn.length) return null

  const order = [...drawn]
  order.splice(from, 1)
  order.splice(target, 0, to)

  return arrange(paths, order)
}
