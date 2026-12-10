import { describe, expect, it } from 'vitest'
import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { AgentActivity, AgentReplyExample } from '@/api/types'
import { AgentActivityLog } from '@/components/AgentActivityLog'
import { AgentReplyExamples } from '@/components/AgentReplyExamples'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * What the agent learned from a reply a person sent, where staff look.
 *
 * It learns without anybody approving it, so the log has to say that it did,
 * from whose reply, and link back to the conversation — and the examples it
 * keeps have to be listed where somebody can take one back.
 */
function learned(overrides: Partial<AgentActivity> = {}): AgentActivity {
  return {
    id: 'act_1',
    property_id: 'prp_1',
    kind: 'learned_from_reply',
    summary: 'Learned how staff answer “Is there parking near the flat?”, from suggestion 2, edited before it was sent.',
    detail: { picked_index: 1, edited: true },
    agent_name: 'Juniper',
    is_autonomous: false,
    occurred_at: '2025-06-01T10:10:00+00:00',
    ask_id: null,
    reservation_id: null,
    conversation_id: 'con_1',
    url: '/inbox?conversation=con_1',
    actor: 'Ana Ferreira',
    ...overrides,
  }
}

function example(overrides: Partial<AgentReplyExample> = {}): AgentReplyExample {
  return {
    id: 'rex_1',
    guest_text: 'Is there parking near the flat?',
    staff_text: 'The car park on Mill Lane is free overnight.',
    topics: [],
    conversation_id: 'con_1',
    created_by: 'Ana Ferreira',
    created_at: '2025-06-01T10:10:00+00:00',
    ...overrides,
  }
}

describe('the activity log', () => {
  it('says the agent learned from a reply, whose it was, and links to the thread', async () => {
    stubApi({
      'GET auth/me': { body: session() },
      'GET properties/prp_1/agent/activity': { body: { data: [learned()], meta: { autonomous_count: 0 } } },
    })

    renderWithProviders(<AgentActivityLog propertyId="prp_1" />)

    const row = (await screen.findByText(/Learned how staff answer/)).closest('.bordered') as HTMLElement

    expect(within(row).getByText('Learned from a reply')).toBeInTheDocument()
    expect(within(row).getByText(/sent by Ana Ferreira/)).toBeInTheDocument()
    expect(within(row).getByRole('link', { name: 'Open the conversation' })).toHaveAttribute(
      'href',
      '/inbox?conversation=con_1',
    )
  })
})

describe('how staff answered', () => {
  it('lists what the agent keeps, and lets somebody who may configure it take one back', async () => {
    const user = userEvent.setup()
    const server = stubApi({
      'GET auth/me': { body: session() },
      'GET properties/prp_1/agent/reply-examples': { body: { data: [example()] } },
      'DELETE properties/prp_1/agent/reply-examples/rex_1': { body: { data: { deleted: true } } },
    })

    renderWithProviders(<AgentReplyExamples propertyId="prp_1" mayEdit />)

    expect(await screen.findByText('The car park on Mill Lane is free overnight.')).toBeInTheDocument()
    expect(screen.getByText('Is there parking near the flat?')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Forget this example' }))

    expect(server.callsTo('DELETE', 'properties/prp_1/agent/reply-examples/rex_1')).toHaveLength(1)
  })

  it('offers no delete to somebody who may only look', async () => {
    stubApi({
      'GET auth/me': { body: session() },
      'GET properties/prp_1/agent/reply-examples': { body: { data: [example()] } },
    })

    renderWithProviders(<AgentReplyExamples propertyId="prp_1" mayEdit={false} />)

    await screen.findByText('The car park on Mill Lane is free overnight.')

    expect(screen.queryByRole('button', { name: 'Forget this example' })).toBeNull()
  })
})
