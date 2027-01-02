import { afterEach, describe, expect, it, vi } from 'vitest'
import { act, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { HomeFocus } from '@/api/home'
import { isGreen } from '@/lib/isGreen'
import { setMotionLevel } from '@/lib/motionLevel'
import {
  agentEntry,
  attentionItem,
  homeAgent,
  homeDay,
  homeEntry,
  homeReply,
  homeRoom,
  homeSays,
  operatorEntry,
  ROOM_AGENTS,
  TO_HABITAT,
} from '@/test/homeFixtures'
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
const bots = () => screen.getByRole('group', { name: 'Agents' })
/** The agents' colours in the light round the edge of the screen, each once. */
const edge = () => {
  const light = document.querySelector<HTMLElement>('.home-aura')
  const points = Array.from({ length: 13 }, (_, point) => light?.style.getPropertyValue(`--aura-${point + 1}`) ?? '')

  return [...new Set(points)].filter((colour) => colour.startsWith('#'))
}
const YELLOW_AND_BLUE = [
  homeAgent({ avatar: 'saffron' }),
  homeAgent({ property_id: 'prp_2', property_name: 'Baixa Loft', agent_name: 'Bea', avatar: 'cobalt' }),
]
const audience = () => screen.getByRole('group', { name: 'Who you are talking to' })

afterEach(() => {
  act(() => setMotionLevel('full'))
  vi.useRealTimers()
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
  delete (Element.prototype as Partial<Element>).animate
})

describe('the front of Home', () => {
  it('opens on the day, how it stands, and a box that is ready to type in', async () => {
    await openHome()

    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Saturday')
    expect(screen.getByText('Demo Hospitality Group, Lisbon time')).toBeInTheDocument()
    expect(screen.getByText('1 agent needs you now', { selector: '.home-opening__line' })).toBeInTheDocument()
    expect(screen.getByRole('list', { name: 'Today in figures' })).toHaveTextContent('2 arriving1 leaving2 staying tonight')
    expect(screen.getByPlaceholderText('Ask Habitat or tell it what to do…')).toHaveFocus()
    expect(screen.getByText('Private to staff. Nothing reaches a guest unless you confirm it.')).toBeInTheDocument()
  })

  it('draws work only where there is work, and a light for how each agent is', async () => {
    await openHome({
      room: homeRoom({
        agents: [
          ...ROOM_AGENTS,
          // A late activity on an agent that is not working is not work.
          homeAgent({ property_id: 'prp_4', property_name: 'Chiado Corner', agent_name: 'Dara', activity: 'reading' }),
          homeAgent({
            property_id: 'prp_5',
            property_name: 'Lapa',
            agent_name: 'Eli',
            state: 'unknown',
            says: homeSays({ text: 'State not known' }),
          }),
          homeAgent({
            property_id: 'prp_6',
            property_name: 'Estrela',
            agent_name: 'Flo',
            state: 'disconnected',
            says: homeSays({ level: 'note', text: 'Airbnb is not connected' }),
          }),
        ],
      }),
    })
    const bot = (name: string) => within(bots()).getByRole('button', { name }).querySelector('.bot')

    expect(bot('Talk to Alex, Alfama Terrace: Writing to Maria G.')).toHaveClass('bot--good', 'bot--working')
    expect(bot('Talk to Bea, Baixa Loft: Kitchen photo still needs review')).toHaveClass('bot--urgent')
    expect(bot('Talk to Cy, Graça Studio: Off. You answer the guests here')).toHaveClass('bot--off')
    expect(bot('Talk to Dara, Chiado Corner: All quiet')).toHaveClass('bot--good')
    expect(bot('Talk to Eli, Lapa: State not known')).toHaveClass('bot--unknown')
    expect(bot('Talk to Flo, Estrela: Airbnb is not connected')).toHaveClass('bot--note')
    expect(bots().querySelectorAll('.bot--working')).toHaveLength(1)
  })

  it('gives each agent one line, the urgent first, and names the quiet ones together', async () => {
    const user = userEvent.setup()
    await openHome()

    const said = () => within(screen.getByRole('list', { name: 'What your agents say' })).getAllByRole('listitem').map((line) => line.textContent)
    expect(said()).toEqual(['BeaBaixa LoftKitchen photo still needs reviewUrgent', 'AlexAlfama TerraceWriting to Maria G.At work'])
    expect(screen.getByText(/Cy has nothing new\./)).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Show all 3' }))
    expect(said()).toHaveLength(3)
    expect(said()[2]).toBe('CyGraça StudioOff. You answer the guests here')
  })

  it('speaks to the agent whose line is pressed', async () => {
    const user = userEvent.setup()
    await openHome()

    await user.click(within(screen.getByRole('list', { name: 'What your agents say' })).getByRole('button', { name: /Alex/ }))

    expect(screen.getByRole('textbox', { name: 'Message to Alex, Alfama Terrace' })).toBeInTheDocument()
  })

  it('shows the property while its bot is pointed at, and changes nothing else', async () => {
    const user = userEvent.setup()
    const agents = ROOM_AGENTS.map((agent) => ({ ...agent, photo_url: `/photos/${agent.property_id}.jpg` }))
    const { api } = await openHome({ room: homeRoom({ agents }) })
    const bea = within(bots()).getByRole('button', { name: /Talk to Bea/ })

    await user.hover(bea)
    const card = screen.getByRole('tooltip')
    expect(card.querySelector('img')).toHaveAttribute('src', '/photos/prp_2.jpg')
    expect(card).toHaveTextContent('Baixa LoftBea, needs you now')
    expect(card).toHaveTextContent('The cleaner sent it at 11:20 and nobody has looked.')
    expect(toHabitat()).toBeInTheDocument()
    expect(edge()).toEqual([])

    await user.unhover(bea)
    expect(screen.queryByRole('tooltip')).not.toBeInTheDocument()

    // From the keyboard too, until Escape.
    act(() => bea.focus())
    expect(screen.getByRole('tooltip')).toBeInTheDocument()
    await user.keyboard('{Escape}')
    expect(screen.queryByRole('tooltip')).not.toBeInTheDocument()
    expect(api.callsTo('PUT', 'home/focus')).toHaveLength(0)
  })

  it('goes from bot to bot with the arrow keys, from one stop on the way to the box', async () => {
    const user = userEvent.setup()
    await openHome()
    const all = within(bots()).getAllByRole('button')
    expect(all.map((bot) => bot.tabIndex)).toEqual([0, -1, -1])

    act(() => all[0]?.focus())
    await user.keyboard('{ArrowRight}')
    expect(all[1]).toHaveFocus()
    await user.keyboard('{End}{ArrowRight}')
    expect(all[0]).toHaveFocus()
  })

  it('hovers in Full, and holds still in Calm with the same agents in it', async () => {
    const { container } = await openHome()
    expect(container.querySelector('.home')).toHaveAttribute('data-lively')

    act(() => setMotionLevel('calm'))
    expect(container.querySelector('.home')).not.toHaveAttribute('data-lively')
    expect(within(bots()).getAllByRole('button')).toHaveLength(3)
  })

  it('stays still for somebody whose system asks for less motion', async () => {
    systemMotion({ reduce: true })
    const { container } = await openHome()

    expect(container.querySelector('.home')).not.toHaveAttribute('data-lively')
  })

  it('keeps ten bots in view and the rest in the Agents drawer', async () => {
    const user = userEvent.setup()
    const agents = Array.from({ length: 14 }, (_, index) =>
      homeAgent({ property_id: `prp_${index}`, property_name: `Flat ${index}`, agent_name: `Agent ${index}` }),
    )
    await openHome({ room: homeRoom({ agents }) })

    expect(within(bots()).getAllByRole('button')).toHaveLength(10)

    await user.click(screen.getByRole('button', { name: 'Agents' }))
    const drawer = await screen.findByRole('dialog', { name: 'Agents' })
    await user.type(within(drawer).getByRole('searchbox', { name: 'Find an agent or property' }), 'Flat 13')
    await user.click(within(drawer).getByRole('button', { name: 'Agent 13, Flat 13: All quiet' }))

    expect(audience()).toHaveTextContent('Agent 13')
    expect(within(bots()).getByRole('button', { name: /Agent 13/ })).toBeInTheDocument()
  })

  it('opens nothing by itself, however much needs somebody', async () => {
    await openHome({ room: homeRoom({ attention: [attentionItem(), attentionItem({ key: 'guest:prp_1', kind: 'guest_waiting' })] }) })

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(screen.queryByRole('complementary')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Needs you (2)' })).toBeInTheDocument()
  })

  it('reads out what changed since the last visit, and records the visit once', async () => {
    const { api, serve } = await openHome({
      room: homeRoom({
        since_last_visit: {
          at: '2027-01-01T18:00:00+00:00',
          changes: [
            { text: 'Baixa Loft: Kitchen photo still needs review', tone: 'warning', property_id: 'prp_2' },
            { text: 'Alex answered 4 guests', tone: 'good', property_id: 'prp_1' },
          ],
        },
      }),
    })

    expect(await screen.findByText('Alex answered 4 guests')).toBeInTheDocument()
    // What still needs somebody is in that agent's own line, and is not said twice.
    expect(screen.queryByText('Baixa Loft: Kitchen photo still needs review')).not.toBeInTheDocument()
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

  it('has everybody in the row on a phone, and leaves the keyboard down', async () => {
    onAPhone()
    await openHome({
      room: homeRoom({
        agents: [
          ...Array.from({ length: 13 }, (_, index) =>
            homeAgent({ property_id: `more_${index}`, property_name: `More ${index}`, agent_name: `M${index}` }),
          ),
          ...ROOM_AGENTS,
        ],
      }),
    })

    const row = within(bots()).getAllByRole('button')
    expect(row).toHaveLength(16)
    expect(within(bots()).getByRole('button', { name: /Bea/ })).toBeInTheDocument()
    expect(within(bots()).getByRole('button', { name: /Alex/ })).toBeInTheDocument()
    // The keyboard would cover the lines before they are read.
    expect(toHabitat()).not.toHaveFocus()
  })
})

describe('the light round the edge', () => {
  it('is there only while an agent is spoken to, in that agent’s colour alone', async () => {
    const user = userEvent.setup()
    const { container } = await openHome({ room: homeRoom({ agents: YELLOW_AND_BLUE }) })
    expect(edge()).toEqual([])
    expect(container.querySelector('.home')).toHaveAttribute('data-audience', 'habitat')

    await user.click(within(bots()).getByRole('button', { name: /Talk to Alex/ }))
    expect(edge()).toEqual(['#ca8a04'])

    // The next agent's colour replaces it rather than joining it.
    await user.click(within(bots()).getByRole('button', { name: /Talk to Bea/ }))
    expect(edge()).toEqual(['#2563eb'])

    await user.click(screen.getByRole('button', { name: 'Back to Habitat' }))
    expect(edge()).toEqual([])
  })

  it('has every colour of a group at once, and loses one with its agent', async () => {
    const user = userEvent.setup()
    await openHome({ room: homeRoom({ agents: YELLOW_AND_BLUE }) })

    await user.click(screen.getByRole('button', { name: 'Choose agents' }))
    await user.click(within(bots()).getByRole('button', { name: /^Alex/ }))
    await user.click(within(bots()).getByRole('button', { name: /^Bea/ }))
    expect(edge()).toEqual(['#ca8a04', '#2563eb'])

    await user.click(screen.getByRole('button', { name: 'Remove Alex, Alfama Terrace' }))
    expect(edge()).toEqual(['#2563eb'])
  })

  it('is never green, whatever colour an agent was given', async () => {
    const user = userEvent.setup()
    await openHome({ room: homeRoom({ agents: [homeAgent({ avatar: 'fern' }), homeAgent({ property_id: 'prp_2', property_name: 'Baixa Loft', agent_name: 'Bea', color: '#8fb04a' })] }) })

    await user.click(screen.getByRole('button', { name: 'Choose agents' }))
    await user.click(within(bots()).getByRole('button', { name: /^Alex/ }))
    await user.click(within(bots()).getByRole('button', { name: /^Bea/ }))

    expect(edge()).toHaveLength(2)
    expect(edge().filter(isGreen)).toEqual([])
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

  it('goes to the bottom once somebody presses into it, and back up when it is left empty', async () => {
    const user = userEvent.setup()
    const { container } = await openHome()
    const home = container.querySelector('.home')
    expect(toHabitat()).toHaveFocus()
    expect(home).toHaveAttribute('data-box', 'middle')

    await user.click(toHabitat())
    expect(home).toHaveAttribute('data-box', 'low')
    expect(toHabitat()).toHaveFocus()

    await user.keyboard('{Escape}')
    expect(home).toHaveAttribute('data-box', 'middle')

    // Written into without a press, it goes down all the same, and words keep it there.
    await user.keyboard('Hi{Escape}')
    expect(home).toHaveAttribute('data-box', 'low')
  })

  it('slides there in Full, and is simply there in Calm', async () => {
    const user = userEvent.setup()
    const animate = vi.fn()
    Element.prototype.animate = animate
    let top = 300
    vi.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(() => ({ top }) as DOMRect)
    await openHome()

    top = 700
    await user.click(toHabitat())
    expect(animate).toHaveBeenCalledWith([{ transform: 'translateY(-400px)' }, { transform: 'none' }], expect.anything())

    animate.mockClear()
    act(() => setMotionLevel('calm'))
    top = 300
    await user.keyboard('{Escape}')
    expect(animate).not.toHaveBeenCalled()
  })

  it('gives the conversation the page once there is one, and keeps the bots and the same box', async () => {
    const user = userEvent.setup()
    await openHome()
    const box = toHabitat()

    await user.type(box, 'Hello{Enter}')
    expect(await screen.findByRole('region', { name: 'Today’s conversation' })).toBeInTheDocument()
    expect(screen.queryByRole('list', { name: 'What your agents say' })).not.toBeInTheDocument()
    expect(within(bots()).getAllByRole('button')).toHaveLength(3)
    expect(toHabitat()).toBe(box)
  })

  it('writes a suggestion into the box without sending it', async () => {
    const user = userEvent.setup()
    const { api } = await openHome()

    await user.click(screen.getByRole('button', { name: 'How are we doing today?' }))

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

    expect(audience()).toHaveTextContent('Alex Alfama Terrace')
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

    await user.click(screen.getByRole('button', { name: 'Choose agents' }))
    expect(audience()).toHaveTextContent('Nobody is chosen yet')
    await user.type(screen.getByRole('textbox', { name: /chosen|agents/i }), 'Hello')
    expect(screen.getByRole('button', { name: 'Send' })).toBeDisabled()

    await user.click(within(bots()).getByRole('button', { name: /^Alex, Alfama Terrace/ }))
    await user.click(within(bots()).getByRole('button', { name: /^Bea, Baixa Loft/ }))
    await user.click(within(bots()).getByRole('button', { name: /^Cy, Graça Studio/ }))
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

  it('says who hears it from the start, and chooses from the list on a phone', async () => {
    onAPhone()
    const user = userEvent.setup()
    await openHome({ day: homeDay({ entries: [homeEntry({ body: 'Good morning.' })] }) })

    expect(audience()).toHaveTextContent(`To Habitat, for all ${ROOM_AGENTS.length} properties`)
    await user.click(screen.getByRole('button', { name: 'Choose agents' }))
    const sheet = await screen.findByRole('dialog', { name: 'Add agents' })
    await user.click(within(sheet).getByRole('button', { name: /^Alex/ }))
    await user.click(within(sheet).getByRole('button', { name: /^Cy/ }))
    await user.click(within(sheet).getByRole('button', { name: 'Talk to these 2 agents' }))

    expect(audience()).toHaveTextContent('Only these 2 agents get this.')
  })

  it('gives every agent a colour of its own, the same each time', async () => {
    const colours = () =>
      Object.fromEntries(
        within(bots())
          .getAllByRole('button')
          .map((button) => [button.getAttribute('aria-label'), button.querySelector<HTMLElement>('.bot')?.style.getPropertyValue('--agent')]),
      ) as Record<string, string>
    const { unmount } = await openHome({ room: homeRoom() })
    const first = colours()
    expect(new Set(Object.values(first)).size).toBe(3)
    unmount()

    // Listed in another order (one needs somebody), nobody changes colour.
    await openHome({ room: homeRoom({ agents: [...ROOM_AGENTS].reverse() }) })
    expect(colours()).toEqual(first)
  })

  it('adds agents from the list and from a saved group', async () => {
    const user = userEvent.setup()
    await openHome({
      day: homeDay({ focus: { mode: 'group', property_ids: ['prp_1'], record: null } }),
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
