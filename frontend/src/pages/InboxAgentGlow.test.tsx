import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InboxPage } from '@/pages/InboxPage'
import type { AgentPauseState, Conversation, Property } from '@/api/types'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'

/**
 * A soft glow on the agent's face where it is answering the guest on its
 * own — on the row and in the thread's header — and none where it is paused,
 * handed over or switched off. It follows the server's `agent_active`, and
 * changes when pausing the agent refreshes the list and the thread.
 */
const PROPERTY = {
  id: 'prp_1',
  name: 'Casa Example',
  timezone: 'UTC',
  agent: { name: 'Alex', initial: 'A', avatar: null, avatar_url: null, enabled: true, can_answer: true },
} as unknown as Property

const AGENT = { name: 'Alex', initial: 'A', avatar: null, avatar_url: null, enabled: true }

const ANSWERING_ON_ITS_OWN: AgentPauseState = {
  paused: false,
  reasons: [],
  since: null,
  resumed: null,
  answers_on_its_own: true,
}

function rowsFor(active: boolean): Conversation[] {
  return [
    conversation({
      agent: AGENT,
      agent_active: active,
      agent_state: active ? 'active' : 'paused',
      agent_state_reason: active ? 'Agent is answering this guest' : 'Paused by Ana Example',
    }),
    conversation({
      id: 'con_2',
      title: 'Rowan Example',
      agent: { ...AGENT, name: 'Sol', initial: 'S' },
      agent_active: false,
      agent_state: 'paused',
      agent_state_reason: 'Paused: Review risk',
    }),
  ]
}

function renderInbox() {
  let active = true

  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations/summary': { body: { data: {} } },
    'GET conversations': () => ({ body: page(rowsFor(active)) }),
    'GET conversations/con_1': () => ({
      body: {
        data: conversation({
          property: PROPERTY,
          messages: [message()],
          reservation: null,
          agent_pause: active ? ANSWERING_ON_ITS_OWN : { ...ANSWERING_ON_ITS_OWN, paused: true },
          agent_active: active,
          agent_state_reason: active ? 'Agent is answering this guest' : 'Paused by Ana Example',
        }),
      },
    }),
    'GET conversations/con_1/scheduled': { body: { data: [] } },
    'GET conversations/con_1/reply-suggestions': { body: { data: null } },
    'POST conversations/con_1/agent-pause': () => {
      active = false

      return { body: { data: { ...ANSWERING_ON_ITS_OWN, paused: true } } }
    },
  })

  renderWithProviders(<InboxPage />)

  return server
}

function glowing(element: HTMLElement): boolean {
  return element.querySelector('.agent-glow--on') !== null
}

describe('the agent’s glow', () => {
  it('glows on the row whose agent is answering, says so, and not on the paused one', async () => {
    renderInbox()

    const list = await screen.findByRole('complementary')
    const answering = await within(list).findByTitle('Agent is answering this guest')
    const paused = within(list).getByTitle('Sol: Paused: Review risk')

    expect(glowing(answering)).toBe(true)
    expect(answering).toHaveTextContent('Agent is answering this guest')
    expect(glowing(paused)).toBe(false)
    expect(paused).not.toHaveTextContent('Agent is answering this guest')
  })

  it('glows on the thread header’s agent too, and stops once the agent is paused', async () => {
    const user = userEvent.setup()
    renderInbox()

    const header = (await screen.findByRole('button', { name: 'Back to conversations' })).closest('header')!
    const chip = await within(header).findByTitle('Agent is answering this guest')
    expect(chip).toHaveTextContent('Alex')
    expect(glowing(chip)).toBe(true)

    // Pausing refreshes the thread and the list: the glow goes from both.
    const bar = screen.getByLabelText('Agent for this guest')
    await user.click(within(bar).getByRole('button', { name: 'Pause the agent for this guest' }))
    await user.click(within(bar).getByRole('button', { name: 'Pause' }))

    await waitFor(() => expect(within(header).getByTitle('Alex: Paused by Ana Example')).toBeInTheDocument())
    expect(glowing(header)).toBe(false)

    const list = screen.getByRole('complementary')
    await waitFor(() => expect(list.querySelector('.agent-glow--on')).toBeNull())
  })
})
