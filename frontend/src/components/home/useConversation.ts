import { useCallback, useRef, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { ApiError } from '@/api/client'
import {
  draftKey,
  HOME_KEYS,
  homeApi,
  homeRoomQuery,
  homeTodayQuery,
  type HomeDayView,
  type HomeEntry,
  type HomeFocus,
  type HomeReply,
} from '@/api/home'
import { HABITAT, sameFocus } from '@/components/home/people'
import { useDrafts } from '@/components/home/useDrafts'
import { toast } from '@/lib/toast'

/**
 * Today's conversation: who is being spoken to, what is being typed, what has
 * been said, and everything that can be asked of the server from it.
 *
 * The server's answers are the only source of what happened. Nothing here
 * draws a change before the server says it was made.
 */

const WHILE_WORKING_MS = 2_000
const AT_REST_MS = 15_000
const ROOM_MS = 30_000

/** Something is still being written or carried out. */
function isBusy(day: HomeDayView | undefined): boolean {
  return day?.entries.some((entry) => entry.status === 'pending' || entry.action?.status === 'running') ?? false
}

/** New and changed entries put in place, in the order they were said. */
function withEntries(day: HomeDayView, entries: HomeEntry[]): HomeDayView {
  const fresh = new Map(entries.map((entry) => [entry.id, entry]))
  const known = new Set(day.entries.map((entry) => entry.id))

  return {
    ...day,
    entries: [
      ...day.entries.map((entry) => fresh.get(entry.id) ?? entry),
      ...entries.filter((entry) => !known.has(entry.id)),
    ],
  }
}

export function messageOf(error: unknown, otherwise: string): string {
  return error instanceof ApiError && error.message !== '' ? error.message : otherwise
}

function newKey(): string {
  return typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
    ? crypto.randomUUID()
    : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`
}

export interface Outgoing {
  key: string
  body: string
  focus: HomeFocus
}

export function useConversation(scope: string) {
  const client = useQueryClient()
  const room = useQuery({ ...homeRoomQuery(), refetchInterval: ROOM_MS, refetchOnWindowFocus: true })
  const today = useQuery({
    ...homeTodayQuery(),
    refetchInterval: (query) => (isBusy(query.state.data) ? WHILE_WORKING_MS : AT_REST_MS),
    refetchOnWindowFocus: true,
  })
  const day = today.data

  // Where the person left off, once. After that only they move it: not
  // another device, and not a poll while they are typing.
  const [chosen, setChosen] = useState<HomeFocus | null>(null)
  if (chosen === null && day !== undefined) setChosen(day.focus)
  const focus = chosen ?? day?.focus ?? HABITAT

  // Midnight where the account is: the server starts a new day.
  const [known, setKnown] = useState<{ date: string; turnedFrom: string | null } | null>(null)
  if (day !== undefined && known?.date !== day.date) {
    setKnown({ date: day.date, turnedFrom: known === null ? null : known.date })
  }

  const drafts = useDrafts(scope, day?.drafts)
  const box = draftKey(focus)
  const text = drafts.read(box)

  const [outgoing, setOutgoing] = useState<Outgoing | null>(null)
  const [unsent, setUnsent] = useState<{ box: string; message: string } | null>(null)
  // A message whose answer never arrived may have been received all the same:
  // sent again word for word, it carries the same key and is said once.
  const attempt = useRef<Outgoing | null>(null)

  const keep = useCallback(
    async (date: string | null, entries: HomeEntry[]) => {
      await client.cancelQueries({ queryKey: HOME_KEYS.today })
      client.setQueryData<HomeDayView>(HOME_KEYS.today, (current) =>
        current === undefined || (date !== null && current.date !== date) ? current : withEntries(current, entries),
      )
      void client.invalidateQueries({ queryKey: HOME_KEYS.today })
      void client.invalidateQueries({ queryKey: HOME_KEYS.room })
    },
    [client],
  )

  const keepReply = useCallback((reply: HomeReply) => keep(reply.meta.day, reply.data), [keep])

  const setFocus = useCallback((next: HomeFocus) => {
    setChosen(next)
    setUnsent(null)
    // A group with nobody in it yet is not somewhere to come back to.
    if (next.mode === 'habitat' || next.property_ids.length > 0) homeApi.focus(next).catch(() => undefined)
  }, [])

  const deliver = useCallback(
    async (message: Outgoing): Promise<boolean> => {
      setOutgoing(message)
      setUnsent(null)
      try {
        const reply = await homeApi.send({ body: message.body, ...message.focus, client_key: message.key })
        await keepReply(reply)
        attempt.current = null
        // The server may have settled who it was for (a group of one is that
        // agent), unless the person has already moved on.
        setChosen((current) => (current === null || sameFocus(current, message.focus) ? reply.meta.focus : current))

        return true
      } catch (error) {
        attempt.current = message
        setUnsent({ box: draftKey(message.focus), message: messageOf(error, 'Habitat could not be reached.') })

        return false
      } finally {
        setOutgoing(null)
      }
    },
    [keepReply],
  )

  const type = (body: string) => {
    // Typing before the day has loaded settles who it is for.
    if (chosen === null) setChosen(focus)
    drafts.write(box, body)
  }

  const send = async () => {
    const body = text.trim()
    if (body === '' || outgoing !== null || (focus.mode === 'group' && focus.property_ids.length === 0)) return

    const before = attempt.current
    const again = before !== null && before.body === body && sameFocus(before.focus, focus)

    drafts.write(box, '')
    const sent = await deliver({ key: again ? before.key : newKey(), body, focus })
    if (!sent) drafts.putBack(box, body)
  }

  /** Ask something from a button, as if it had been typed to that focus. */
  const ask = async (body: string, to: HomeFocus) => {
    if (outgoing !== null) return
    if (await deliver({ key: newKey(), body, focus: to })) return

    setUnsent(null)
    toast('That was not sent', { tone: 'error', body: 'Nothing has changed. Try again in a moment.' })
  }

  /** Step up to somebody who needs a person, and bring what they have into the conversation. */
  const open = async (attentionKey: string, to: HomeFocus) => {
    setChosen(to)
    setUnsent(null)
    try {
      const reply = await homeApi.open(attentionKey)
      await keepReply(reply)
      setChosen((current) => (current !== null && sameFocus(current, to) ? reply.meta.focus : current))
    } catch (error) {
      toast('That could not be opened here', { tone: 'error', body: messageOf(error, 'Try again in a moment.') })
      void client.invalidateQueries({ queryKey: HOME_KEYS.room })
    }
  }

  const prepare = async (tool: string, args: Record<string, unknown>, propertyIds: string[]) => {
    await keepReply(
      await homeApi.prepare({ tool, arguments: args, property_ids: propertyIds, client_key: newKey() }),
    )
  }

  /** A button that previews a change. What goes wrong is said, and nothing has changed. */
  const press = async (tool: string, args: Record<string, unknown>, propertyIds: string[]) => {
    try {
      await prepare(tool, args, propertyIds)
    } catch (error) {
      toast('That could not be prepared', { tone: 'error', body: messageOf(error, 'Nothing was changed. Try again in a moment.') })
    }
  }

  return {
    room,
    today,
    focus,
    setFocus,
    text,
    type,
    send,
    outgoing,
    /** Why the last message did not go, while its text is back in this box. */
    unsent: unsent?.box === box ? unsent.message : null,
    ask,
    open,
    prepare,
    press,
    keep,
    keepReply,
    /** The day that ended while the page was open, until somebody has read so. */
    turnedFrom: known?.turnedFrom ?? null,
    dismissTurn: () => setKnown((current) => (current === null ? null : { ...current, turnedFrom: null })),
  }
}

export type Conversation = ReturnType<typeof useConversation>
