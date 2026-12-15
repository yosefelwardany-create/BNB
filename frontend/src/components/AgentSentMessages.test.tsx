import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { AgentSentMessage, AgentSentMessagesResponse } from '@/api/agentMessages'
import { AgentActivityLog } from '@/components/AgentActivityLog'
import { AgentSentMessages } from '@/components/AgentSentMessages'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * Messages each agent sent, day by day, and each one with what it answered.
 *
 * What matters: the counts are per agent per day with quiet days as zero; each
 * message says what it was answering and how it went out, and links to its
 * thread; "All agents" and the range ask the server again; and it is shown
 * only to somebody who may read the inbox, because it quotes guests.
 */
function sent(overrides: Partial<AgentSentMessage> = {}): AgentSentMessage {
  return {
    id: 'msg_9',
    sent_at: '2026-12-14T09:01:00+00:00',
    property: { id: 'prp_1', name: 'Alfama Terrace' },
    agent_name: 'Juniper',
    conversation: { id: 'con_1', title: 'Marta Example', participant_type: 'guest', url: '/inbox?conversation=con_1' },
    preview: 'Street parking is free after 6pm.',
    delivery: 'sent',
    how: 'on_its_own',
    approved_by: null,
    answering: { kind: 'message', text: 'Is there parking near the flat?', at: '2026-12-14T09:00:00+00:00' },
    ...overrides,
  }
}

function response(overrides: Partial<AgentSentMessagesResponse['meta']> = {}, data = [sent()]): AgentSentMessagesResponse {
  return {
    data,
    meta: {
      from: '2026-12-13',
      to: '2026-12-15',
      timezone: 'Europe/Lisbon',
      total: data.length,
      current_page: 1,
      last_page: 1,
      per_page: 20,
      days: [
        { date: '2026-12-13', total: 0, by_agent: {} },
        { date: '2026-12-14', total: 3, by_agent: { prp_1: 2, prp_2: 1 } },
        { date: '2026-12-15', total: 1, by_agent: { prp_1: 1 } },
      ],
      agents: [
        { property_id: 'prp_1', property_name: 'Alfama Terrace', agent_name: 'Juniper', total: 3 },
        { property_id: 'prp_2', property_name: 'Baixa Loft', agent_name: null, total: 1 },
      ],
      ...overrides,
    },
  }
}

describe('messages each agent sent', () => {
  it('counts each agent per day, quiet days as zero, and logs each message with what it answered', async () => {
    const server = stubApi({
      'GET auth/me': { body: session({ permissions: ['*'] }) },
      'GET agents/sent-messages': {
        body: response({}, [
          sent(),
          sent({
            id: 'msg_10',
            how: 'action',
            delivery: 'simulated',
            preview: 'Your cleaner arrives at 11.',
            answering: { kind: 'event', text: 'Tell the guest when the cleaner arrives', at: null },
          }),
        ]),
      },
    })

    renderWithProviders(<AgentSentMessages propertyId="prp_1" />)

    const table = await screen.findByRole('table', { name: 'Messages sent per day' })
    const juniper = within(table).getByRole('row', { name: /Juniper/ })
    expect(within(juniper).getAllByRole('cell').map((cell) => cell.textContent)).toEqual(['0', '2', '1', '3'])
    const baixa = within(table).getByRole('row', { name: /Baixa Loft/ })
    expect(within(baixa).getAllByRole('cell').map((cell) => cell.textContent)).toEqual(['0', '1', '0', '1'])

    const log = screen.getByRole('list', { name: 'Each message sent' })
    const [first, second] = within(log).getAllByRole('listitem') as [HTMLElement, HTMLElement]
    expect(within(first).getByText('Is there parking near the flat?')).toBeInTheDocument()
    expect(within(first).getByText('Street parking is free after 6pm.')).toBeInTheDocument()
    expect(within(first).getByText('Sent on its own')).toBeInTheDocument()
    expect(within(first).getByRole('link', { name: 'Open the thread with Marta Example' })).toHaveAttribute(
      'href',
      '/inbox?conversation=con_1',
    )
    expect(within(second).getByText(/Because of:/)).toBeInTheDocument()
    expect(within(second).getByText('Not sent: simulated')).toBeInTheDocument()

    // This agent, the last 14 days, by default.
    const [call] = server.callsTo('GET', 'agents/sent-messages')
    expect(call?.query.get('property_id')).toBe('prp_1')
    expect(call?.query.get('days')).toBe('14')
  })

  it('asks again for every agent, for another range, and for older pages', async () => {
    const server = stubApi({
      'GET auth/me': { body: session({ permissions: ['*'] }) },
      'GET agents/sent-messages': (call) => ({
        body: response({ current_page: Number(call.query.get('page')), last_page: 2 }),
      }),
    })
    const user = userEvent.setup()

    renderWithProviders(<AgentSentMessages propertyId="prp_1" />)
    await screen.findByRole('table', { name: 'Messages sent per day' })

    await user.click(screen.getByRole('radio', { name: 'All agents' }))
    await waitFor(() => expect(server.callsTo('GET', 'agents/sent-messages').at(-1)?.query.has('property_id')).toBe(false))

    await user.click(screen.getByRole('radio', { name: '30 days' }))
    await waitFor(() => expect(server.callsTo('GET', 'agents/sent-messages').at(-1)?.query.get('days')).toBe('30'))

    await user.click(await screen.findByRole('button', { name: 'Older' }))
    await waitFor(() => expect(server.callsTo('GET', 'agents/sent-messages').at(-1)?.query.get('page')).toBe('2'))
    expect(await screen.findByText('Page 2 of 2')).toBeInTheDocument()
  })

  it('says so when nothing was sent', async () => {
    stubApi({
      'GET auth/me': { body: session({ permissions: ['*'] }) },
      'GET agents/sent-messages': { body: response({ total: 0, agents: [] }, []) },
    })

    renderWithProviders(<AgentSentMessages propertyId="prp_1" />)

    expect(await screen.findByText(/Nothing sent between/)).toBeInTheDocument()
    expect(screen.queryByRole('table')).not.toBeInTheDocument()
  })

  it('is part of the activity log only for somebody who may read the inbox', async () => {
    const server = stubApi({
      'GET auth/me': { body: session({ permissions: ['properties.view', 'messages.view'] }) },
      'GET properties/prp_1/agent/activity': { body: { data: [], meta: { autonomous_count: 0 } } },
      'GET agents/sent-messages': { body: response() },
    })

    renderWithProviders(<AgentActivityLog propertyId="prp_1" />)

    expect(await screen.findByRole('table', { name: 'Messages sent per day' })).toBeInTheDocument()
    expect(server.callsTo('GET', 'agents/sent-messages')).toHaveLength(1)
  })

  it('is left out for somebody who may not read the inbox', async () => {
    const server = stubApi({
      'GET auth/me': { body: session({ permissions: ['properties.view'] }) },
      'GET properties/prp_1/agent/activity': { body: { data: [], meta: { autonomous_count: 0 } } },
    })

    renderWithProviders(<AgentActivityLog propertyId="prp_1" />)

    expect(await screen.findByText(/Nothing yet/)).toBeInTheDocument()
    expect(screen.queryByText('Messages sent')).not.toBeInTheDocument()
    expect(server.callsTo('GET', 'agents/sent-messages')).toHaveLength(0)
  })
})
