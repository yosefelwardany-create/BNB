import { afterEach, describe, expect, it, vi } from 'vitest'
import { act, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { agentEntry, attentionItem, homeReply, homeRoom, ROOM_AGENTS } from '@/test/homeFixtures'
import { onAPhone, openHome } from '@/test/homeServer'

/**
 * What needs a person, coming forward on Home.
 *
 * Looking at a notice explains it and nothing else. Only a press changes who
 * is being spoken to, and only the records can say it is dealt with.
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
const REVIEWS = attentionItem({ key: 'reviews:prp_3', kind: 'reviews', severity: 'quiet', property_id: 'prp_3', property_name: 'Graça Studio', agent_name: 'Cy', title: 'A review to answer', explanation: 'It has a draft waiting.' })
const AIRBNB = attentionItem({ key: 'channel', kind: 'channel_error', property_id: null, property_name: null, agent_name: null, title: 'Airbnb connection needs attention', explanation: 'Airbnb refused the last three updates.' })

const notices = () => screen.getByRole('complementary', { name: 'Needs you now' })
const habitatBox = () => screen.queryByRole('textbox', { name: 'Message to Habitat' })

afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

describe('what needs a person', () => {
  it('brings the urgent forward and leaves the rest in the list', async () => {
    const user = userEvent.setup()
    await openHome({ room: homeRoom({ attention: [KITCHEN, GUEST, REVIEWS] }) })

    expect(within(notices()).getByText('Kitchen photo still needs review')).toBeInTheDocument()
    expect(within(notices()).getByText('Bea · Baixa Loft')).toBeInTheDocument()
    expect(within(notices()).getByText(/Guest waiting for an answer/)).toHaveTextContent('(2)')
    expect(within(notices()).queryByText('A review to answer')).not.toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Needs you (3)' }))
    const list = await screen.findByRole('dialog', { name: 'Needs you' })
    expect(within(list).getByText('A review to answer')).toBeInTheDocument()
    expect(within(list).getByText('It has a draft waiting.')).toBeInTheDocument()
  })

  it('never takes the keyboard away from what is being typed', async () => {
    const user = userEvent.setup()
    const { serve } = await openHome()
    await user.type(screen.getByRole('textbox', { name: 'Message to Habitat' }), 'Hello')

    await act(() => serve({ room: homeRoom({ attention: [KITCHEN] }) }))

    expect(await screen.findByText('Kitchen photo still needs review')).toBeInTheDocument()
    expect(habitatBox()).toHaveFocus()
    expect(habitatBox()).toHaveValue('Hello')
  })

  it('explains itself when pointed at, and does not change who is spoken to', async () => {
    const user = userEvent.setup()
    const { api, container } = await openHome({ room: homeRoom({ attention: [KITCHEN] }) })
    const notice = within(notices()).getByRole('button', { name: /^Bea · Baixa Loft/ })

    await user.hover(notice)
    expect(within(notices()).getByText(KITCHEN.explanation)).toBeInTheDocument()
    expect(container.querySelector('.home')).toHaveAttribute('data-tint', 'preview')
    expect(habitatBox()).toBeInTheDocument()

    await user.unhover(notice)
    expect(within(notices()).queryByText(KITCHEN.explanation)).not.toBeInTheDocument()
    expect(container.querySelector('.home')).not.toHaveAttribute('data-tint')
    expect(api.callsTo('PUT', 'home/focus')).toHaveLength(0)
    expect(api.callsTo('POST', 'home/open')).toHaveLength(0)
  })

  it('explains itself to the keyboard too, until Escape', async () => {
    await openHome({ room: homeRoom({ attention: [KITCHEN] }) })
    const user = userEvent.setup()

    act(() => within(notices()).getByRole('button', { name: /^Bea · Baixa Loft/ }).focus())
    expect(within(notices()).getByText(KITCHEN.explanation)).toBeInTheDocument()
    expect(habitatBox()).toBeInTheDocument()

    await user.keyboard('{Escape}')
    expect(within(notices()).queryByText(KITCHEN.explanation)).not.toBeInTheDocument()
  })

  it('steps up to the agent when pressed, with what it has in the conversation', async () => {
    const user = userEvent.setup()
    const bea = ROOM_AGENTS[1]!
    const { api } = await openHome({
      room: homeRoom({ attention: [KITCHEN] }),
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

    await user.click(within(notices()).getByRole('button', { name: /^Bea · Baixa Loft/ }))

    expect(api.callsTo('POST', 'home/open')[0]?.body).toEqual({ attention_key: 'check:prp_2' })
    expect(await screen.findByText('The counter is not clear in this photo.')).toBeInTheDocument()
    const audience = screen.getByRole('group', { name: 'Who you are talking to' })
    expect(audience).toHaveTextContent('Bea')
    expect(audience).toHaveTextContent('Baixa Loft')
    expect(await within(audience).findByText(/Kitchen photo/)).toBeInTheDocument()

    // Seen is not solved.
    expect(screen.getByRole('button', { name: 'Needs you (1)' })).toBeInTheDocument()

    await user.click(within(audience).getByRole('button', { name: 'Stop talking about Kitchen photo' }))
    expect(screen.queryByText(/About Kitchen photo/)).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Back to Habitat' }))
    expect(habitatBox()).toBeInTheDocument()
  })

  it('puts a notice away into the list, where it stays until it is dealt with', async () => {
    const user = userEvent.setup()
    const { serve } = await openHome({ room: homeRoom({ attention: [KITCHEN] }) })

    await user.click(screen.getByRole('button', { name: 'Put away for now: Kitchen photo still needs review, Bea · Baixa Loft' }))
    expect(screen.queryByRole('complementary', { name: 'Needs you now' })).not.toBeInTheDocument()
    // Its desk is back in its place.
    expect(screen.getByRole('button', { name: /Talk to Bea/ })).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Needs you (1)' }))
    expect(within(await screen.findByRole('dialog', { name: 'Needs you' })).getByText('Kitchen photo still needs review')).toBeInTheDocument()
    await user.keyboard('{Escape}')

    await act(() => serve({ room: homeRoom({ attention: [] }) }))
    expect(await screen.findByRole('button', { name: 'Needs you (0)' })).toBeInTheDocument()

    // The same trouble a second time is news again.
    await act(() => serve({ room: homeRoom({ attention: [KITCHEN] }) }))
    expect(await screen.findByRole('complementary', { name: 'Needs you now' })).toBeInTheDocument()
  })

  it('says how long is left, in the property’s own time, and when it is too late', async () => {
    const soon = new Date(Date.now() + 2 * 3600_000 + 30_000).toISOString()
    const past = new Date(Date.now() - 3600_000).toISOString()
    await openHome({
      room: homeRoom({
        attention: [
          { ...KITCHEN, deadline_at: soon, deadline_local: '15:00' },
          { ...GUEST, deadline_at: past, deadline_local: '09:00' },
        ],
      }),
    })

    expect(within(notices()).getByText(/^Due in 2 h/)).toHaveTextContent('(15:00)')
    expect(within(notices()).getByText(/^Was due/)).toHaveTextContent('(09:00)')
  })

  it('speaks to Habitat about trouble that belongs to no one apartment', async () => {
    const user = userEvent.setup()
    const { api } = await openHome({
      room: homeRoom({ attention: [AIRBNB] }),
      routes: { 'POST home/open': { body: homeReply([]) } },
    })

    await user.click(within(notices()).getByRole('button', { name: /^Your account/ }))
    await waitFor(() => expect(api.callsTo('POST', 'home/open')).toHaveLength(1))
    expect(habitatBox()).toBeInTheDocument()
  })

  it('brings one forward on a phone and keeps the count of the rest', async () => {
    onAPhone()
    await openHome({ room: homeRoom({ attention: [KITCHEN, GUEST, AIRBNB] }) })

    expect(within(notices()).getAllByRole('listitem')).toHaveLength(1)
    expect(screen.getByRole('button', { name: 'Needs you (3)' })).toBeInTheDocument()
  })
})
