import { afterEach, describe, expect, it, vi } from 'vitest'
import { act, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { HomeAttention } from '@/api/home'
import { agentEntry, attentionItem, homeReply, homeRoom, ROOM_AGENTS } from '@/test/homeFixtures'
import { openHome } from '@/test/homeServer'

/**
 * What needs a person, on Home.
 *
 * It waits to be asked for: nothing opens, covers the page or takes the
 * keyboard by itself. Only a press changes who is being spoken to, and only
 * the records can say that something is dealt with.
 */

const KITCHEN = attentionItem()
const GUEST = attentionItem({
  key: 'guest:prp_1',
  kind: 'guest_waiting',
  property_id: 'prp_1',
  property_name: 'Alfama Terrace',
  agent_name: 'Alex',
  title: 'Guest waiting for an answer',
  explanation: 'Tom asked about parking 40 minutes ago.',
  count: 2,
})
const AIRBNB = attentionItem({
  key: 'channel',
  kind: 'channel_error',
  urgent: false,
  property_id: null,
  property_name: null,
  agent_name: null,
  title: 'Airbnb connection needs attention',
  explanation: 'Airbnb refused the last three updates.',
})

const habitatBox = () => screen.queryByRole('textbox', { name: 'Message to Habitat' })
const lines = () => screen.getByRole('list', { name: 'What your agents say' })

/** Home with these waiting, and their drawer opened the way a person does. */
async function openNeeds(attention: HomeAttention[], routes: Parameters<typeof openHome>[0] = {}) {
  const user = userEvent.setup()
  const home = await openHome({ room: homeRoom({ attention }), ...routes })
  await user.click(screen.getByRole('button', { name: /^Needs you/ }))

  return { user, drawer: await screen.findByRole('dialog', { name: 'Needs you' }), ...home }
}

afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

describe('what needs a person', () => {
  it('lists each thing with its agent, its property and why', async () => {
    const { drawer } = await openNeeds([KITCHEN, GUEST, AIRBNB])

    const items = within(drawer).getAllByRole('listitem')
    expect(items).toHaveLength(3)
    expect(items[0]).toHaveTextContent('Bea, Baixa Loft')
    expect(items[0]).toHaveTextContent(KITCHEN.title)
    expect(items[0]).toHaveTextContent(KITCHEN.explanation)
    expect(items[1]).toHaveTextContent('Guest waiting for an answer (2)')
    expect(items[2]).toHaveTextContent('Your account')
    expect(items[1]).toHaveTextContent('Urgent')
    expect(items[2]).toHaveTextContent('To look at')
  })

  it('never takes the keyboard away from what is being typed', async () => {
    const user = userEvent.setup()
    const { serve } = await openHome()
    await user.type(screen.getByRole('textbox', { name: 'Message to Habitat' }), 'Hello')

    await act(() => serve({ room: homeRoom({ attention: [KITCHEN] }) }))

    expect(await screen.findByRole('button', { name: 'Needs you (1)' })).toBeInTheDocument()
    expect(habitatBox()).toHaveFocus()
    expect(habitatBox()).toHaveValue('Hello')
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('opens what the agent has in the conversation, and stays until it is dealt with', async () => {
    const bea = ROOM_AGENTS[1]!
    const { user, drawer, api, serve } = await openNeeds([KITCHEN], {
      routes: {
        'POST home/open': {
          body: homeReply([agentEntry(bea, 'The counter is not clear in this photo.')], {
            mode: 'agent',
            property_ids: ['prp_2'],
            record: { type: 'photo_check', id: 'chk_1', label: 'Kitchen photo' },
          }),
        },
      },
    })

    await user.click(within(drawer).getByRole('button', { name: /Kitchen photo/ }))

    expect(api.callsTo('POST', 'home/open')[0]?.body).toEqual({ attention_key: 'check:prp_2' })
    expect(await screen.findByText('The counter is not clear in this photo.')).toBeInTheDocument()
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    const audience = screen.getByRole('group', { name: 'Who you are talking to' })
    expect(audience).toHaveTextContent('Bea Baixa Loft')
    expect(await within(audience).findByText(/Kitchen photo/)).toBeInTheDocument()

    // Seen is not solved.
    expect(screen.getByRole('button', { name: 'Needs you (1)' })).toBeInTheDocument()

    await user.click(within(audience).getByRole('button', { name: 'Stop talking about Kitchen photo' }))
    expect(screen.queryByText(/About Kitchen photo/)).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Back to Habitat' }))
    expect(habitatBox()).toBeInTheDocument()

    await act(() => serve({ room: homeRoom({ attention: [] }) }))
    expect(await screen.findByRole('button', { name: 'Needs you' })).toBeInTheDocument()
  })

  it('opens the same thing from the agent’s own line', async () => {
    const user = userEvent.setup()
    const { api } = await openHome({ room: homeRoom({ attention: [KITCHEN] }), routes: { 'POST home/open': { body: homeReply([]) } } })

    await user.click(within(lines()).getByRole('button', { name: /^Bea/ }))

    await waitFor(() => expect(api.callsTo('POST', 'home/open').map((call) => call.body)).toEqual([{ attention_key: 'check:prp_2' }]))
  })

  it('has Habitat say what belongs to no one apartment, and speaks to Habitat about it', async () => {
    const user = userEvent.setup()
    const { api } = await openHome({ room: homeRoom({ attention: [AIRBNB] }), routes: { 'POST home/open': { body: homeReply([]) } } })

    await user.click(within(lines()).getByRole('button', { name: /^Habitat.*Airbnb connection needs attention/ }))

    await waitFor(() => expect(api.callsTo('POST', 'home/open')).toHaveLength(1))
    expect(habitatBox()).toBeInTheDocument()
  })

  it('says how long is left, in the property’s own time, and when it is too late', async () => {
    const soon = new Date(Date.now() + 2 * 3600_000 + 30_000).toISOString()
    const past = new Date(Date.now() - 3600_000).toISOString()
    const { drawer } = await openNeeds([
      { ...KITCHEN, deadline_at: soon, deadline_local: '15:00' },
      { ...GUEST, deadline_at: past, deadline_local: '09:00' },
    ])

    expect(within(drawer).getByText(/^Due in 2 h/)).toHaveTextContent('(15:00)')
    expect(within(drawer).getByText(/^Was due/)).toHaveTextContent('(09:00)')
  })

  it('says so when nothing does', async () => {
    const { drawer } = await openNeeds([])

    expect(drawer).toHaveTextContent('Nothing needs you right now.')
  })
})
