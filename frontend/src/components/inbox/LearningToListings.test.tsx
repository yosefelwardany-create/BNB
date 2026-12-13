import { describe, expect, it } from 'vitest'
import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { LearningPrompt } from '@/components/inbox/LearningPrompt'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi, type StubbedResponse } from '@/test/server'

/**
 * "Apply to listings" on the learning card: this conversation's listing is
 * always included, others are picked one by one or all at once, and the saved
 * panel says how many listings now know it and which ones did not take it.
 */
const PROPERTIES = [
  { id: 'prp_1', name: 'Blue Room', status: 'active' },
  { id: 'prp_2', name: 'Green Room', status: 'active' },
  { id: 'prp_3', name: 'Grey Room', status: 'active' },
  { id: 'prp_4', name: 'Old Loft', status: 'archived' },
]

const ENTRY = {
  id: 'kn_1',
  topic: 'Overnight parking',
  content: 'The garage on the corner is open all night.',
  guest_safe: true,
  source: 'manual',
  updated_by: 'Ana Ferreira',
  updated_at: '2026-12-13T08:00:00Z',
}

function renderPrompt(save: StubbedResponse | (() => Promise<StubbedResponse>)) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['*'] }) },
    'GET properties': { body: { data: PROPERTIES, meta: { current_page: 1, last_page: 1, total: 4 } } },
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
    'POST properties/prp_1/agent/knowledge': save,
  })
  let done = 0

  renderWithProviders(
    <LearningPrompt conversationId="con_1" messageId="msg_1" propertyId="prp_1" onDone={() => (done += 1)} />,
  )

  return { server, done: () => done }
}

describe('applying a learning to other listings', () => {
  it('keeps this listing in, leaves archived ones out, and saves to the ones picked', async () => {
    const { server } = renderPrompt({
      status: 201,
      body: {
        data: ENTRY,
        meta: {
          outcome: 'created',
          saved_count: 2,
          listings: [
            { property_id: 'prp_1', property_name: 'Blue Room', status: 'saved', ok: true, reason: null },
            { property_id: 'prp_3', property_name: 'Grey Room', status: 'added', ok: true, reason: null },
          ],
        },
      },
    })

    const group = await screen.findByRole('group', { name: 'Apply to listings' })
    const here = within(group).getByRole('checkbox', { name: 'Blue Room' })
    expect(here).toBeChecked()
    expect(here).toBeDisabled()
    expect(within(group).queryByRole('checkbox', { name: 'Old Loft' })).not.toBeInTheDocument()
    expect(within(group).getByText('Saves to this listing only.')).toBeInTheDocument()

    await userEvent.click(within(group).getByRole('checkbox', { name: 'Grey Room' }))
    expect(within(group).getByText('Saves to 2 listings.')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Save to knowledge base' }))

    expect(await screen.findByText('Saved to 2 listings.')).toBeInTheDocument()
    const call = server.callsTo('POST', 'properties/prp_1/agent/knowledge')[0]!
    expect(call.body).toMatchObject({ topic: 'Overnight parking', guest_safe: true, property_ids: ['prp_3'] })
    expect(call.body).not.toHaveProperty('all_listings')
    // Saved to several listings already: no second offer to share it.
    expect(screen.queryByRole('button', { name: 'Also add to other agents' })).not.toBeInTheDocument()
  })

  it('asks for every listing with one switch, and names a listing that did not take it', async () => {
    const { server, done } = renderPrompt({
      status: 201,
      body: {
        data: ENTRY,
        meta: {
          outcome: 'created',
          saved_count: 2,
          listings: [
            { property_id: 'prp_1', property_name: 'Blue Room', status: 'saved', ok: true, reason: null },
            { property_id: 'prp_2', property_name: 'Green Room', status: 'added', ok: true, reason: null },
            {
              property_id: 'prp_3',
              property_name: 'Grey Room',
              status: 'refused',
              ok: false,
              reason: 'It already has its own entry under this topic, and it says something else.',
            },
          ],
        },
      },
    })

    const group = await screen.findByRole('group', { name: 'Apply to listings' })
    await userEvent.click(within(group).getByRole('switch', { name: /All listings/ }))
    expect(within(group).getByRole('checkbox', { name: 'Green Room' })).toBeChecked()
    expect(within(group).getByRole('checkbox', { name: 'Green Room' })).toBeDisabled()
    expect(within(group).getByText('Saves to 3 listings.')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Save to knowledge base' }))

    expect(await screen.findByText('Saved to 2 listings.')).toBeInTheDocument()
    expect(screen.getByText(/already has its own entry under this topic/)).toBeInTheDocument()
    const call = server.callsTo('POST', 'properties/prp_1/agent/knowledge')[0]!
    expect(call.body).toMatchObject({ all_listings: true })
    expect(call.body).not.toHaveProperty('property_ids')

    await userEvent.click(screen.getByRole('button', { name: 'Done' }))
    expect(done()).toBe(1)
  })

  it('shows Saving… while it saves and an inline error when it cannot', async () => {
    let answer: (value: { status: number; body: unknown }) => void = () => {}
    renderPrompt(() => new Promise((resolve) => (answer = resolve)))

    const save = await screen.findByRole('button', { name: 'Save to knowledge base' })
    await userEvent.click(save)

    const busy = await screen.findByRole('button', { name: 'Saving…' })
    expect(busy).toBeDisabled()
    expect(busy).toHaveAttribute('aria-busy', 'true')

    answer({ status: 422, body: { message: 'The topic is too long.', errors: { topic: ['The topic is too long.'] } } })

    expect(await screen.findByRole('alert')).toHaveTextContent('The topic is too long.')
    // Still there to fix and try again.
    expect(screen.getByRole('button', { name: 'Save to knowledge base' })).toBeEnabled()
  })

  it('marks both panels so the conversation does not jump to its latest message', async () => {
    renderPrompt({ status: 201, body: { data: ENTRY, meta: { outcome: 'created', saved_count: 1, listings: [] } } })

    const form = await screen.findByRole('region', { name: 'Anything new the agent should learn from this?' })
    expect(form).toHaveAttribute('data-keep-scroll')

    await userEvent.click(screen.getByRole('button', { name: 'Save to knowledge base' }))
    const saved = await screen.findByRole('region', { name: 'Saved to this agent’s knowledge base.' })
    expect(saved).toHaveAttribute('data-keep-scroll')
  })
})
