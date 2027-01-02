import { vi } from 'vitest'
import { screen } from '@testing-library/react'
import type { HomeDayView, HomeEntry, HomeFocus, HomeRoom } from '@/api/home'
import { Toaster } from '@/components/Toaster'
import { HomePage } from '@/pages/HomePage'
import { session } from '@/test/fixtures'
import { homeDay, homeEntry, homeReply, homeRoom, operatorEntry } from '@/test/homeFixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi, type StubbedCall, type StubbedResponse } from '@/test/server'

type Handler = StubbedResponse | ((call: StubbedCall) => StubbedResponse | Promise<StubbedResponse>)

/**
 * Habitat Home, opened against a stand-in that answers the way the server
 * does: it keeps the day, settles who a message is for, and hands back what
 * was stored.
 */
export async function openHome({
  room = homeRoom(),
  day = homeDay(),
  routes = {},
}: { room?: HomeRoom; day?: HomeDayView; routes?: Record<string, Handler> } = {}) {
  const kept = { room, day }

  /** What a request made is in the day from then on, as it would be in the database. */
  const remember = (answer: StubbedResponse): StubbedResponse => {
    const data = (answer.body as { data?: HomeEntry | HomeEntry[] } | undefined)?.data
    for (const entry of [data ?? []].flat()) {
      const known = kept.day.entries.some((one) => one.id === entry.id)
      const entries = known ? kept.day.entries.map((one) => (one.id === entry.id ? entry : one)) : [...kept.day.entries, entry]
      kept.day = { ...kept.day, entries }
    }

    return answer
  }
  const stored = Object.entries(routes).map(([route, handler]): [string, Handler] => [
    route,
    /^POST home\/(messages|open|carry|actions)/.test(route)
      ? (call) => Promise.resolve(typeof handler === 'function' ? handler(call) : handler).then((answer) => ((answer.status ?? 200) < 400 ? remember(answer) : answer))
      : handler,
  ])

  const api = stubApi({
    'GET auth/me': { body: session({ home: 'on', permissions: ['*'] }) },
    'GET home/room': () => ({ body: { data: kept.room } }),
    'GET home/today': () => ({ body: { data: kept.day } }),
    'GET home/days': { body: { data: [] } },
    'GET agents/groups': { body: { data: [] } },
    'POST home/visit': { body: { data: null } },
    'PUT home/focus': (call) => ({ body: { data: call.body } }),
    'PUT home/drafts': (call) => ({
      body: { data: { ...(call.body as { scope_key: string; body: string }), updated_at: '2027-01-02T10:05:00+00:00' } },
    }),
    'POST home/messages': (call) => {
      const { body, mode, property_ids, record } = call.body as HomeFocus & { body: string }
      const said = operatorEntry(body, { id: `said-${kept.day.entries.length}`, mode })
      const answer = homeEntry({ id: `answer-${kept.day.entries.length}`, body: `About "${body}".`, reply_to_id: said.id })

      return remember({ body: homeReply([said, answer], { mode, property_ids, record }, kept.day.date) })
    },
    ...Object.fromEntries(stored),
  })

  const view = renderWithProviders(
    <>
      <HomePage />
      <Toaster />
    </>,
  )
  await screen.findByRole('heading', { level: 1, name: /2027/ })
  if (room.agents.length > 0) await screen.findAllByRole('button', { name: new RegExp(room.agents[0]?.property_name ?? '') })

  return {
    api,
    ...view,
    /** What the server has from now on, read again the way a poll would. */
    serve: async (next: { room?: HomeRoom; day?: HomeDayView }) => {
      Object.assign(kept, next)
      await view.client?.invalidateQueries({ queryKey: ['home'] })
    },
  }
}

/** A phone: narrow, and touched rather than pointed at. */
export function onAPhone() {
  vi.stubGlobal(
    'matchMedia',
    vi.fn((query: string) => ({
      media: query,
      matches: query.includes('max-width: 880px') || query.includes('pointer: coarse'),
      addEventListener: () => {},
      removeEventListener: () => {},
    })),
  )
}
