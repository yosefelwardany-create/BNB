import { afterEach, describe, expect, it, vi } from 'vitest'
import { act, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { HomeFocus } from '@/api/home'
import { setMotionLevel } from '@/lib/motionLevel'
import { agentEntry, homeAgent, homeDay, homeEntry, homeReply, homeRoom, operatorEntry, ROOM_AGENTS, TO_HABITAT } from '@/test/homeFixtures'
import { onAPhone, openHome } from '@/test/homeServer'
import { systemMotion } from '@/test/motion'

/**
 * Habitat Home: the room, and speaking in it.
 *
 * What matters most is that words go where the person thinks they go, that
 * nothing typed is lost, and that the room never shows work nobody is doing.
 */

const TO_ALEX: HomeFocus = { mode: 'agent', property_ids: ['prp_1'], record: null }

const toHabitat = () => screen.getByRole('textbox', { name: 'Message to Habitat' })
const desks = () => screen.getByRole('group', { name: 'Agents at their desks' })
const audience = () => screen.getByRole('group', { name: 'Who you are talking to' })

afterEach(() => {
  act(() => setMotionLevel('full'))
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

describe('the room', () => {
  it('opens on the day, one sentence about it, and a box that is ready to type in', async () => {
    await openHome()

    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Saturday')
    expect(screen.getByText('Lisbon time, WET')).toBeInTheDocument()
    expect(screen.getByText('Two guests arrive today, and one apartment still needs you.')).toBeInTheDocument()
    expect(screen.getByPlaceholderText('Ask Habitat or tell it what to do…')).toHaveFocus()
    expect(screen.getByText('Private to staff. Nothing reaches a guest unless you confirm it.')).toBeInTheDocument()
  })

  it('says in words how every agent is, and draws work only where there is work', async () => {
    await openHome({
      room: homeRoom({
        agents: [
          ...ROOM_AGENTS,
          // A late activity on an agent that is not working is not work.
          homeAgent({ property_id: 'prp_4', property_name: 'Chiado Corner', agent_name: 'Dara', activity: 'reading' }),
          homeAgent({ property_id: 'prp_5', property_name: 'Lapa', agent_name: 'Eli', state: 'unknown', state_label: 'State not known' }),
        ],
      }),
    })

    expect(screen.getByRole('button', { name: 'Talk to Alex, Alfama Terrace: Writing to Maria G.' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Talk to Bea, Baixa Loft: Kitchen photo needs you, 1 thing needs you' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Talk to Cy, Graça Studio: Off' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Talk to Eli, Lapa: State not known' })).toBeInTheDocument()

    const atWork = desks().querySelectorAll('.desk--working')
    expect(atWork).toHaveLength(1)
    expect(atWork[0]).toHaveClass('desk--typing')
    expect(desks().querySelector('.desk--reading')).toBeNull()
  })

  it('turns the web in Full, and holds it still in Calm with the same agents in it', async () => {
    const { container } = await openHome()
    const web = () => container.querySelector('.home-web')

    expect(web()).toHaveClass('is-turning')
    expect(container.querySelector('.home')).toHaveAttribute('data-lively')

    act(() => setMotionLevel('calm'))
    expect(web()).not.toHaveClass('is-turning')
    expect(container.querySelector('.home')).not.toHaveAttribute('data-lively')
    expect(within(desks()).getAllByRole('button')).toHaveLength(3)
  })

  it('stays still for somebody whose system asks for less motion', async () => {
    systemMotion({ reduce: true })
    const { container } = await openHome()

    expect(container.querySelector('.is-turning')).toBeNull()
    expect(container.querySelector('.home')).not.toHaveAttribute('data-lively')
  })

  it('holds the web steady while somebody types or looks at a desk', async () => {
    const user = userEvent.setup()
    const { container } = await openHome()

    await user.hover(screen.getByRole('button', { name: /Talk to Cy/ }))
    expect(container.querySelector('.is-turning')).toBeNull()
    await user.unhover(screen.getByRole('button', { name: /Talk to Cy/ }))
    expect(container.querySelector('.is-turning')).not.toBeNull()

    await user.type(toHabitat(), 'H')
    expect(container.querySelector('.is-turning')).toBeNull()
  })

  it('keeps ten desks in view and the rest behind All agents', async () => {
    const user = userEvent.setup()
    const agents = Array.from({ length: 14 }, (_, index) =>
      homeAgent({ property_id: `prp_${index}`, property_name: `Flat ${index}`, agent_name: `Agent ${index}`, state_label: 'Ready' }),
    )
    await openHome({ room: homeRoom({ agents }) })

    expect(within(desks()).getAllByRole('button')).toHaveLength(10)

    await user.click(screen.getByRole('button', { name: 'All agents (14)' }))
    const sheet = await screen.findByRole('dialog', { name: 'All agents' })
    await user.type(within(sheet).getByRole('searchbox', { name: 'Find an agent or property' }), 'Flat 13')
    await user.click(within(sheet).getByRole('button', { name: 'Agent 13, Flat 13: Ready' }))

    expect(audience()).toHaveTextContent('Agent 13')
    expect(within(desks()).getByRole('button', { name: /Agent 13/ })).toBeInTheDocument()
  })

  it('reads out what changed since the last visit, and records the visit once', async () => {
    const { api, serve } = await openHome({
      room: homeRoom({
        since_last_visit: {
          at: '2027-01-01T18:00:00+00:00',
          changes: [{ text: 'Alex answered 4 guests', tone: 'good', property_id: 'prp_1' }],
        },
      }),
    })

    expect(await screen.findByText('Alex answered 4 guests')).toBeInTheDocument()
    await waitFor(() => expect(api.callsTo('POST', 'home/visit')).toHaveLength(1))

    // The next poll has nothing new to say; what was read on the way in stays.
    await act(() => serve({ room: homeRoom({ since_last_visit: null }) }))
    expect(screen.getByText('Alex answered 4 guests')).toBeInTheDocument()
    expect(api.callsTo('POST', 'home/visit')).toHaveLength(1)
  })

  it('says what could not be read and that answers are simulated', async () => {
    await openHome({
      room: homeRoom({ live_ai: false, stale: [{ label: 'Airbnb calendar', message: 'last read yesterday at 23:10' }] }),
    })

    expect(screen.getByText('Airbnb calendar: last read yesterday at 23:10')).toBeInTheDocument()
    expect(screen.getByText(/No live AI model is connected/)).toBeInTheDocument()
  })

  it('can still be spoken to when the agents cannot be loaded', async () => {
    const user = userEvent.setup()
    const { api } = await openHome({ routes: { 'GET home/room': { status: 500, body: { message: 'x' } } }, room: homeRoom({ agents: [] }) })

    expect(await screen.findByText(/Your agents could not be loaded/)).toBeInTheDocument()
    await user.type(toHabitat(), 'How are we?{Enter}')
    await waitFor(() => expect(api.callsTo('POST', 'home/messages')).toHaveLength(1))
  })

  it('shows a phone a few desks in a row, with everyone else one press away', async () => {
    onAPhone()
    const user = userEvent.setup()
    const { container } = await openHome({
      room: homeRoom({
        agents: [
          homeAgent({ property_id: 'quiet_1', property_name: 'Quiet One', agent_name: 'Q', state_label: 'Ready' }),
          homeAgent({ property_id: 'quiet_2', property_name: 'Quiet Two', agent_name: 'R', state_label: 'Ready' }),
          ...ROOM_AGENTS,
          ...Array.from({ length: 6 }, (_, index) =>
            homeAgent({ property_id: `more_${index}`, property_name: `More ${index}`, agent_name: `M${index}`, state_label: 'Ready' }),
          ),
        ],
      }),
    })

    expect(container.querySelector('.home-web')).toBeNull()
    const strip = screen.getByRole('group', { name: 'Agents' })
    // Who needs a person and who is at work come before who is quiet.
    expect(within(strip).getByRole('button', { name: /Bea/ })).toBeInTheDocument()
    expect(within(strip).getByRole('button', { name: /Alex/ })).toBeInTheDocument()
    expect(within(strip).getAllByRole('button').length).toBeLessThan(11)
    // The keyboard would cover the brief before it is read.
    expect(toHabitat()).not.toHaveFocus()

    await user.click(within(strip).getByRole('button', { name: /All agents \(11\)/ }))
    expect(await screen.findByRole('dialog', { name: 'All agents' })).toBeInTheDocument()
  })
})

describe('speaking', () => {
  it('sends to Habitat on Enter, and lets Shift+Enter make a new line', async () => {
    const user = userEvent.setup()
    const { api } = await openHome()

    await user.type(toHabitat(), 'How are we{Shift>}{Enter}{/Shift}doing?{Enter}')

    await waitFor(() => expect(api.callsTo('POST', 'home/messages')).toHaveLength(1))
    expect(api.callsTo('POST', 'home/messages')[0]?.body).toMatchObject({
      body: 'How are we\ndoing?',
      mode: 'habitat',
      property_ids: [],
      record: null,
      client_key: expect.any(String) as string,
    })
    expect(toHabitat()).toHaveValue('')
    expect(await screen.findByText(/^About "How are we/)).toBeInTheDocument()
  })

  it('moves the desks aside once there is a conversation, and keeps the same box', async () => {
    const user = userEvent.setup()
    const { container } = await openHome()
    const box = toHabitat()

    await user.type(box, 'Hello{Enter}')
    expect(await screen.findByRole('region', { name: 'Today’s conversation' })).toBeInTheDocument()
    expect(container.querySelector('.home-web')).toBeNull()
    expect(screen.getByRole('group', { name: 'Agents, left' })).toBeInTheDocument()
    expect(toHabitat()).toBe(box)
  })

  it('writes a suggestion into the box without sending it', async () => {
    const user = userEvent.setup()
    const { api } = await openHome()

    await user.click(screen.getByRole('button', { name: 'How are we doing today? What needs me before the next check-in?' }))

    expect(toHabitat()).toHaveValue('How are we doing today? What needs me before the next check-in?')
    expect(toHabitat()).toHaveFocus()
    expect(api.callsTo('POST', 'home/messages')).toHaveLength(0)
  })

  it('keeps the words when sending fails, and says them once when tried again', async () => {
    const user = userEvent.setup()
    const { api } = await openHome({ routes: { 'POST home/messages': () => Promise.reject(new TypeError('Failed to fetch')) } })

    await user.type(toHabitat(), 'Pause Alfama{Enter}')
    expect(await screen.findByRole('alert')).toHaveTextContent('Your text is still here')
    expect(toHabitat()).toHaveValue('Pause Alfama')

    api.on('POST home/messages', { body: homeReply([operatorEntry('Pause Alfama')]) })
    await user.click(screen.getByRole('button', { name: 'Try again' }))
    await waitFor(() => expect(toHabitat()).toHaveValue(''))

    const keys = api.callsTo('POST', 'home/messages').map((call) => (call.body as { client_key: string }).client_key)
    expect(keys).toHaveLength(2)
    expect(keys[1]).toBe(keys[0])
  })

  it('takes a changed message as a new one', async () => {
    const user = userEvent.setup()
    const { api } = await openHome({ routes: { 'POST home/messages': { status: 503, body: { message: 'Busy.' } } } })

    await user.type(toHabitat(), 'Pause Alfama{Enter}')
    await screen.findByRole('alert')
    await user.type(toHabitat(), ' now{Enter}')
    await waitFor(() => expect(api.callsTo('POST', 'home/messages')).toHaveLength(2))

    const keys = api.callsTo('POST', 'home/messages').map((call) => (call.body as { client_key: string }).client_key)
    expect(keys[1]).not.toBe(keys[0])
  })

  it('keeps a separate draft for each agent', async () => {
    const user = userEvent.setup()
    const { api } = await openHome()

    await user.type(toHabitat(), 'For everybody')
    await user.click(screen.getByRole('button', { name: /Talk to Alex/ }))

    const box = screen.getByRole('textbox', { name: /Alex/ })
    expect(box).toHaveValue('')
    await user.type(box, 'Only for Alex')

    await user.click(screen.getByRole('button', { name: 'Back to Habitat' }))
    expect(toHabitat()).toHaveValue('For everybody')
    await user.click(screen.getByRole('button', { name: /Talk to Alex/ }))
    expect(screen.getByRole('textbox', { name: /Alex/ })).toHaveValue('Only for Alex')

    await waitFor(
      () =>
        expect(api.callsTo('PUT', 'home/drafts').map((call) => call.body)).toEqual(
          expect.arrayContaining([
            { scope_key: 'habitat', body: 'For everybody' },
            { scope_key: 'agent:prp_1', body: 'Only for Alex' },
          ]),
        ),
      { timeout: 3000 },
    )
  })

  it('brings back a draft from another device, unless this box has been typed in', async () => {
    const user = userEvent.setup()
    const { serve } = await openHome({
      day: homeDay({ drafts: { habitat: { body: 'From my phone', updated_at: '2027-01-02T09:00:00+00:00' } } }),
    })
    expect(toHabitat()).toHaveValue('From my phone')

    await user.type(toHabitat(), ', edited')
    await act(() => serve({ day: homeDay({ drafts: { habitat: { body: 'Older words', updated_at: '2099-01-02T09:00:00+00:00' } } }) }))
    expect(toHabitat()).toHaveValue('From my phone, edited')
  })

  it('comes back to the agent and draft that were left', async () => {
    await openHome({
      day: homeDay({ focus: TO_ALEX, drafts: { 'agent:prp_1': { body: 'Half a thought', updated_at: '2027-01-02T09:00:00+00:00' } } }),
    })

    expect(audience()).toHaveTextContent('AlexAlfama Terrace')
    expect(screen.getByRole('textbox', { name: /Alex/ })).toHaveValue('Half a thought')
  })

  it('moves to the new day at midnight without losing the draft, and says so', async () => {
    const user = userEvent.setup()
    const { serve } = await openHome({ day: homeDay({ entries: [homeEntry({ body: 'Said on Saturday.' })] }) })
    await user.type(toHabitat(), 'Almost done')

    await act(() => serve({ day: homeDay({ date: '2027-01-03', focus: TO_HABITAT, entries: [] }), room: homeRoom({ today: '2027-01-03' }) }))

    expect(await screen.findByText(/a new day/)).toBeInTheDocument()
    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Sunday')
    expect(screen.queryByText('Said on Saturday.')).not.toBeInTheDocument()
    expect(toHabitat()).toHaveValue('Almost done')

    await user.click(screen.getByRole('button', { name: 'Got it' }))
    expect(screen.queryByText(/a new day/)).not.toBeInTheDocument()
  })
})

describe('speaking to several agents', () => {
  it('sends to exactly the chosen agents, and says so before it is sent', async () => {
    const user = userEvent.setup()
    const { api } = await openHome()

    await user.click(screen.getByRole('button', { name: 'Choose several agents' }))
    expect(audience()).toHaveTextContent('Nobody is chosen yet')
    await user.type(screen.getByRole('textbox', { name: /chosen|agents/i }), 'Hello')
    expect(screen.getByRole('button', { name: 'Send' })).toBeDisabled()

    await user.click(screen.getByRole('button', { name: /^Alex, Alfama Terrace/ }))
    await user.click(screen.getByRole('button', { name: /^Bea, Baixa Loft/ }))
    await user.click(screen.getByRole('button', { name: /^Cy, Graça Studio/ }))
    expect(audience()).toHaveTextContent('Only these 3 agents get this.')
    expect(screen.getByRole('button', { name: /^Cy, Graça Studio/ })).toHaveAttribute('aria-pressed', 'true')

    await user.click(screen.getByRole('button', { name: 'Remove Bea, Baixa Loft' }))
    expect(audience()).toHaveTextContent('Only these 2 agents get this.')
    expect(within(screen.getByRole('list', { name: 'Chosen agents' })).queryByText('Bea')).not.toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Send' }))
    await waitFor(() => expect(api.callsTo('POST', 'home/messages')).toHaveLength(1))
    expect(api.callsTo('POST', 'home/messages')[0]?.body).toMatchObject({
      body: 'Hello',
      mode: 'group',
      property_ids: ['prp_1', 'prp_3'],
    })
  })

  it('says who hears it from the start, and chooses from the list once the conversation is under way', async () => {
    const user = userEvent.setup()
    await openHome({ day: homeDay({ entries: [homeEntry({ body: 'Good morning.' })] }) })

    expect(audience()).toHaveTextContent(`To Habitat, for all ${ROOM_AGENTS.length} properties`)
    await user.click(screen.getByRole('button', { name: 'Choose several agents' }))
    const sheet = await screen.findByRole('dialog', { name: 'Add agents' })
    await user.click(within(sheet).getByRole('button', { name: /^Alex/ }))
    await user.click(within(sheet).getByRole('button', { name: /^Cy/ }))
    await user.click(within(sheet).getByRole('button', { name: 'Talk to these 2 agents' }))

    expect(audience()).toHaveTextContent('Only these 2 agents get this.')
  })

  it('gives every agent a colour of its own, the same each time', async () => {
    const agents = ROOM_AGENTS.slice(0, 3).map((agent) => ({ ...agent, color: null, avatar: null }))
    const colours = () =>
      Object.fromEntries(
        screen
          .getAllByRole('button')
          .map((button) => [button.getAttribute('aria-label') ?? button.textContent, button.querySelector<SVGElement>('svg.desk')] as const)
          .flatMap(([name, desk]) => (desk === null ? [] : [[name, desk.style.getPropertyValue('--desk-accent')]])),
      ) as Record<string, string>
    const { unmount } = await openHome({ room: homeRoom({ agents }) })
    const first = colours()
    expect(new Set(Object.values(first)).size).toBe(3)
    unmount()

    // Listed in another order (one needs somebody), nobody changes colour.
    await openHome({ room: homeRoom({ agents: [...agents].reverse() }) })
    expect(colours()).toEqual(first)
  })

  it('adds agents from the list and from a saved group', async () => {
    const user = userEvent.setup()
    await openHome({
      day: homeDay({ focus: TO_ALEX }),
      routes: { 'GET agents/groups': { body: { data: [{ id: 'grp_1', name: 'Old town', property_ids: ['prp_2', 'prp_3'] }] } } },
    })

    await user.click(screen.getByRole('button', { name: 'Add agents' }))
    const sheet = await screen.findByRole('dialog', { name: 'Add agents' })
    expect(within(sheet).getByRole('button', { name: /^Alex/ })).toHaveAttribute('aria-pressed', 'true')
    await user.click(await within(sheet).findByRole('button', { name: /Old town/ }))
    await user.click(within(sheet).getByRole('button', { name: /^Talk to th/ }))

    expect(audience()).toHaveTextContent(/Only these \d agents get this\./)
    expect(within(screen.getByRole('list', { name: 'Chosen agents' })).getByText('Bea')).toBeInTheDocument()
    expect(within(screen.getByRole('list', { name: 'Chosen agents' })).getByText('Cy')).toBeInTheDocument()
  })

  it('labels each answer with its agent and property, under one summary', async () => {
    const [alex, bea] = ROOM_AGENTS
    await openHome({
      day: homeDay({
        entries: [
          operatorEntry('Ready for tonight?', {
            mode: 'group',
            properties: [
              { id: 'prp_1', name: 'Alfama Terrace', agent_name: 'Alex' },
              { id: 'prp_2', name: 'Baixa Loft', agent_name: 'Bea' },
            ],
          }),
          agentEntry(alex!, 'Yes, the door code is sent.', { reply_to_id: 'ent_said' }),
          agentEntry(bea!, 'Not yet.', { reply_to_id: 'ent_said' }),
          homeEntry({ id: 'sum', body: 'One of two is ready.', mode: 'group', reply_to_id: 'ent_said' }),
        ],
      }),
    })

    expect(screen.getByText(/To Alex at Alfama Terrace and Bea at Baixa Loft/)).toBeInTheDocument()
    const set = screen.getByRole('region', { name: 'Answers from 2 agents' })
    const answers = within(set).getAllByRole('article')
    expect(answers[0]).toHaveTextContent('One of two is ready.')
    expect(answers[1]).toHaveAccessibleName(/^Alex at Alfama Terrace/)
    expect(answers[1]).toHaveTextContent('Yes, the door code is sent.')
    expect(answers[2]).toHaveAccessibleName(/^Bea at Baixa Loft/)
  })
})
