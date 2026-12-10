import { describe, expect, it } from 'vitest'
import { act, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { GuestsPage } from '@/pages/GuestsPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import type { Guest } from '@/api/types'

/**
 * The agents beside each guest on the Guests list, and the private chat about
 * the guest that one of them opens.
 *
 * One face per property the guest stayed at or wrote to, where the property
 * has an agent. The chat names the guest and says it is the manager asking,
 * because the same endpoint answers guests elsewhere, and it says where it
 * cannot be missed that nothing goes to the guest. Every name is made up.
 */

function guest(overrides: Partial<Guest> = {}): Guest {
  return {
    id: 'gst_1',
    first_name: 'Marta',
    last_name: 'Example',
    display_name: 'Marta Example',
    email: null,
    phone: null,
    country_code: null,
    language: null,
    stats: { reservations: 3, nights: 9, lifetime_value: null, first_stay_date: null, last_stay_date: null, is_returning: true },
    property_ids: ['prp_1', 'prp_2', 'prp_3'],
    ...overrides,
  }
}

function hubEntry(overrides: Record<string, unknown> = {}) {
  const none = { count: 0, items: [] }

  return {
    property_id: 'prp_1',
    property: { id: 'prp_1', name: 'Yellow Room', city: 'Porto', status: 'active' },
    name: 'Clara',
    initial: 'C',
    avatar: 'nova',
    avatar_url: null,
    enabled: true,
    automatic_replies: false,
    auto_send: [],
    replies_on_its_own: false,
    auto_reply_blocker: null,
    provider: { key: 'echo', name: 'Echo', is_default: true },
    status: 'drafting_only',
    notable: { held: none, errors: none, handoffs: none, approvals: none, total: 0 },
    ...overrides,
  }
}

const AGENTS = [
  hubEntry(),
  hubEntry({ property_id: 'prp_2', property: { id: 'prp_2', name: 'Blue House', city: 'Lisbon', status: 'active' }, name: 'Leo', initial: 'L' }),
  // Never named and switched off: not an agent anybody set up.
  hubEntry({ property_id: 'prp_3', property: { id: 'prp_3', name: 'Green Flat', city: 'Faro', status: 'active' }, name: null, initial: null, enabled: false }),
]

function answer(reply: string) {
  return {
    data: {
      answer: {
        reply,
        intent: 'operator_question',
        confidence: 0.9,
        would_auto_send: false,
        held_because: null,
        withheld: [],
        used_facts: [],
        is_simulated: false,
        simulation_reason: null,
        provider: 'echo',
        model: null,
        tokens: 0,
      },
      guest: { id: 'gst_1' },
      was_sent: false,
    },
  }
}

function renderGuests({
  permissions = ['*'],
  rows = [guest()],
}: { permissions?: string[]; rows?: Guest[] } = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET guests': { body: page(rows) },
    'GET agents': { body: { data: AGENTS, meta: { inbox_items_visible: true, switches: [] } } },
  })

  renderWithProviders(<GuestsPage />, { route: '/guests' })

  return server
}

describe('the agents beside a guest', () => {
  it('shows the agent of each property the guest stayed at or wrote to, and none for a property without one', async () => {
    renderGuests()

    const row = (await screen.findByText('Marta Example')).closest('tr') as HTMLElement
    const clara = await within(row).findByRole('button', { name: 'Ask Clara about Marta Example' })
    const leo = within(row).getByRole('button', { name: 'Ask Leo about Marta Example' })

    // The agent's chosen face, drawn, and its name.
    expect(within(clara).getByText('Clara')).toBeInTheDocument()
    expect(clara.querySelector('svg circle')).toHaveAttribute('fill', '#6366f1')
    expect(within(leo).getByText('Leo')).toBeInTheDocument()
    // Green Flat's agent was never set up: no face for it.
    expect(within(row).getAllByRole('button', { name: /^Ask / })).toHaveLength(2)
    expect(screen.getByRole('columnheader', { name: 'Agent' })).toBeInTheDocument()
  })

  it('says what pressing it does on hover and on keyboard focus', async () => {
    renderGuests()

    const clara = await screen.findByRole('button', { name: 'Ask Clara about Marta Example' })

    await userEvent.hover(clara)
    expect(screen.getByRole('tooltip')).toHaveTextContent('Ask Clara about Marta Example')
    expect(screen.getByRole('tooltip')).toHaveTextContent('Yellow Room')
    expect(screen.getByRole('tooltip')).toHaveTextContent('nothing is sent to the guest')

    await userEvent.unhover(clara)
    expect(screen.queryByRole('tooltip')).not.toBeInTheDocument()

    act(() => clara.focus())
    expect(screen.getByRole('tooltip')).toHaveTextContent('Ask Clara about Marta Example')
    expect(clara).toHaveAttribute('aria-describedby', screen.getByRole('tooltip').id)
  })

  it('opens a private chat about the guest and asks as the manager, naming the guest', async () => {
    const server = renderGuests()
    server.on('POST properties/prp_1/agent/ask', { body: answer('She asked for a cot last time.') })
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Ask Clara about Marta Example' }))

    const chat = screen.getByRole('dialog', { name: 'Ask Clara about Marta Example' })
    expect(within(chat).getByText('Only you see this; nothing is sent to the guest.')).toBeInTheDocument()
    expect(within(chat).getByText(/Yellow Room · 3 stays on record/)).toBeInTheDocument()
    const box = within(chat).getByRole('textbox', { name: 'Your question for Clara' })
    expect(box).toHaveFocus()

    await user.type(box, 'What did she ask for before?{Enter}')

    expect(await within(chat).findByText('She asked for a cot last time.')).toBeInTheDocument()
    expect(server.callsTo('POST', 'properties/prp_1/agent/ask')[0]?.body).toEqual({
      question: 'What did she ask for before?',
      audience: 'operator',
      guest_id: 'gst_1',
      history: [],
    })
  })

  it('asks the agent of the property that was chosen, and closes on Escape back to its face', async () => {
    const server = renderGuests()
    server.on('POST properties/prp_2/agent/ask', { body: answer('One stay, in May.') })
    const user = userEvent.setup()

    const leo = await screen.findByRole('button', { name: 'Ask Leo about Marta Example' })
    await user.click(leo)

    const chat = screen.getByRole('dialog', { name: 'Ask Leo about Marta Example' })
    await user.click(within(chat).getByRole('button', { name: 'What has this guest asked for before?' }))

    await waitFor(() => expect(server.callsTo('POST', 'properties/prp_2/agent/ask')).toHaveLength(1))
    expect(server.callsTo('POST', 'properties/prp_2/agent/ask')[0]?.body).toMatchObject({ audience: 'operator', guest_id: 'gst_1' })
    expect(server.callsTo('POST', 'properties/prp_1/agent/ask')).toHaveLength(0)

    await user.keyboard('{Escape}')
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(leo).toHaveFocus()
  })

  it('shows nothing for a guest with no property that has an agent', async () => {
    renderGuests({ rows: [guest(), guest({ id: 'gst_2', display_name: 'Rui Example', property_ids: ['prp_3'] })] })

    await screen.findByRole('button', { name: 'Ask Clara about Marta Example' })

    const rui = screen.getByText('Rui Example').closest('tr') as HTMLElement
    expect(within(rui).queryByRole('button', { name: /^Ask / })).not.toBeInTheDocument()
  })

  it('offers no agent, and does not even ask for them, to somebody who may not change a property', async () => {
    const server = renderGuests({ permissions: ['guests.view', 'properties.view'] })

    const row = (await screen.findByText('Marta Example')).closest('tr') as HTMLElement
    expect(within(row).queryByRole('button', { name: /^Ask / })).not.toBeInTheDocument()
    expect(screen.queryByRole('columnheader', { name: 'Agent' })).not.toBeInTheDocument()
    expect(server.callsTo('GET', 'agents')).toHaveLength(0)
  })
})
