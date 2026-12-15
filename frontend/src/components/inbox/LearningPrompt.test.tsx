import { describe, expect, it } from 'vitest'
import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { LearningPrompt } from '@/components/inbox/LearningPrompt'
import { SWITCHES, TRIO } from '@/test/agentFixtures'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * After a learning is saved from a sent reply, the prompt offers to add it to
 * other agents. An offer only: nothing reaches another agent from here
 * without the chooser, its preview and a confirm.
 */
function renderPrompt() {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['*'] }) },
    'POST conversations/con_1/messages/msg_1/learning': {
      body: {
        data: {
          topic: 'Overnight parking',
          content: 'The garage on the corner is open all night.',
          kind: 'new_entry',
          current_content: null,
        },
      },
    },
    'POST properties/prp_1/agent/knowledge': {
      status: 201,
      body: {
        data: {
          id: 'kn_1',
          topic: 'Overnight parking',
          content: 'The garage on the corner is open all night.',
          guest_safe: true,
          source: 'manual',
          updated_by: 'Ana Ferreira',
          updated_at: '2026-12-12T08:00:00Z',
        },
        meta: { outcome: 'created' },
      },
    },
    'GET agents': { body: { data: TRIO, meta: { inbox_items_visible: true, switches: SWITCHES } } },
    'GET agents/groups': { body: { data: [] } },
  })
  let done = 0

  renderWithProviders(
    <LearningPrompt conversationId="con_1" messageId="msg_1" propertyId="prp_1" onDone={() => (done += 1)} />,
  )

  return { server, done: () => done }
}

describe('sharing what was just learned', () => {
  it('offers the other agents once saved, and shares nothing on its own', async () => {
    const { server, done } = renderPrompt()

    await userEvent.click(await screen.findByRole('button', { name: 'Save to knowledge base' }))

    expect(await screen.findByText('Saved to this agent’s knowledge base.')).toBeInTheDocument()
    expect(done()).toBe(0)
    expect(server.callsTo('POST', 'agents/knowledge-shares/preview')).toHaveLength(0)
    expect(server.callsTo('POST', 'agents/knowledge-shares')).toHaveLength(0)

    await userEvent.click(await screen.findByRole('button', { name: 'Also add to other agents' }))
    const dialog = await screen.findByRole('dialog', { name: 'Also add “Overnight parking” to other agents' })
    expect(await within(dialog).findByRole('button', { name: /Bea/, pressed: false })).toBeInTheDocument()

    // Closing the chooser shares nothing.
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }))
    expect(server.callsTo('POST', 'agents/knowledge-shares')).toHaveLength(0)

    await userEvent.click(screen.getByRole('button', { name: 'Done' }))
    expect(done()).toBe(1)
  })
})
