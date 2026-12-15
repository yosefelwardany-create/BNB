import { describe, expect, it } from 'vitest'
import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { ShareLearning } from '@/components/ShareLearning'
import { SWITCHES, TRIO } from '@/test/agentFixtures'
import { useAuth } from '@/lib/auth'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * "Also add to other agents".
 *
 * What matters: it is never automatic. Choosing agents sends nothing; the
 * preview shows exactly the text and what will happen at each agent and
 * writes nothing; only the last click adds, and an agent that already knows
 * it is left alone and says so.
 */
const META = {
  entry_id: 'kn_1',
  topic: 'Overnight parking',
  content: 'The garage on the corner is open all night.',
  guest_safe: true,
  from_property_id: 'prp_1',
}

function renderShare(permissions: string[] = ['*']) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET agents': { body: { data: TRIO, meta: { inbox_items_visible: true, switches: SWITCHES } } },
    'GET agents/groups': {
      body: { data: [{ id: 'grp_1', name: 'Riverside', property_ids: ['prp_1', 'prp_3'], created_by: null, updated_at: null }] },
    },
    'POST agents/knowledge-shares/preview': (call) => ({
      body: {
        data: (call.body as { target_property_ids: string[] }).target_property_ids.map((id) =>
          id === 'prp_2'
            ? { property_id: id, property_name: 'Baixa Loft', agent_name: 'Bea', status: 'already_knows', ok: true, reason: 'Already knows this.' }
            : { property_id: id, property_name: 'Graça Studio', agent_name: 'Cy', status: 'will_add', ok: true, reason: null },
        ),
        meta: META,
      },
    }),
    'POST agents/knowledge-shares': {
      body: {
        data: [
          { property_id: 'prp_2', property_name: 'Baixa Loft', agent_name: 'Bea', status: 'already_knows', ok: true, reason: 'Already knows this.' },
          { property_id: 'prp_3', property_name: 'Graça Studio', agent_name: 'Cy', status: 'added', ok: true, reason: null, entry_id: 'kn_7' },
        ],
        meta: { ...META, added: 1, already_knew: 1, refused: 0 },
      },
    },
  })

  renderWithProviders(
    <>
      <SignedIn />
      <ShareLearning propertyId="prp_1" entryId="kn_1" topic="Overnight parking" />
    </>,
  )

  return server
}

/** Says when the session has arrived, so an absence can be asserted after it. */
function SignedIn() {
  const { can } = useAuth()

  return can('properties.view') ? <span>Signed in</span> : null
}

describe('sharing a learning with other agents', () => {
  it('chooses, previews the exact text, and adds only on the last click', async () => {
    const server = renderShare()

    await userEvent.click(await screen.findByRole('button', { name: 'Also add to other agents' }))
    const dialog = await screen.findByRole('dialog', { name: 'Also add “Overnight parking” to other agents' })

    // The agent it was learned by is not offered to itself.
    expect(await within(dialog).findByRole('button', { name: /Bea/, pressed: false })).toBeInTheDocument()
    expect(within(dialog).queryByRole('button', { name: /Alex/ })).not.toBeInTheDocument()

    // A saved group picks its members that can take it, in one click.
    await userEvent.click(await within(dialog).findByRole('button', { name: /Riverside/ }))
    expect(within(dialog).getByRole('button', { name: /Cy/ })).toBePressed()
    expect(within(dialog).getByRole('button', { name: /Bea/ })).not.toBePressed()

    await userEvent.click(within(dialog).getByRole('button', { name: /All agents/ }))
    expect(within(dialog).getByRole('button', { name: /Bea/ })).toBePressed()
    expect(server.calls.filter((call) => call.method === 'POST')).toHaveLength(0)

    await userEvent.click(within(dialog).getByRole('button', { name: 'Review for 2 agents' }))

    expect(server.callsTo('POST', 'agents/knowledge-shares/preview')[0]?.body).toEqual({
      property_id: 'prp_1',
      entry_id: 'kn_1',
      target_property_ids: ['prp_2', 'prp_3'],
    })
    expect(await within(dialog).findByText('Exactly what will be added')).toBeInTheDocument()
    expect(within(dialog).getByText('The garage on the corner is open all night.')).toBeInTheDocument()

    const plan = within(dialog).getByRole('list', { name: 'What will happen' })
    expect(within(plan).getByText('Already knows this.')).toBeInTheDocument()
    expect(within(plan).getByText('Will be added to its knowledge base.')).toBeInTheDocument()
    expect(server.callsTo('POST', 'agents/knowledge-shares')).toHaveLength(0)

    await userEvent.click(within(dialog).getByRole('button', { name: 'Add to 1 agent' }))

    expect(await within(dialog).findByRole('heading', { name: 'Added to 1 of 2' })).toBeInTheDocument()
    expect(server.callsTo('POST', 'agents/knowledge-shares')[0]?.body).toEqual({
      property_id: 'prp_1',
      entry_id: 'kn_1',
      target_property_ids: ['prp_2', 'prp_3'],
      guest_safe: true,
    })

    const done = within(dialog).getByRole('list', { name: 'What happened' })
    expect(within(done).getByText('Added to its knowledge base.')).toBeInTheDocument()
    expect(within(done).getByText('Already knows this.')).toBeInTheDocument()
  })

  it('lets the person keep the shared copies from guests', async () => {
    const server = renderShare()

    await userEvent.click(await screen.findByRole('button', { name: 'Also add to other agents' }))
    const dialog = await screen.findByRole('dialog')
    await userEvent.click(await within(dialog).findByRole('button', { name: /Cy/, pressed: false }))
    await userEvent.click(within(dialog).getByRole('button', { name: 'Review for 1 agent' }))

    const safe = await within(dialog).findByRole('switch', { name: 'The agents may tell guests this' })
    expect(safe).toBeChecked()
    await userEvent.click(safe)
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add to 1 agent' }))

    expect(server.callsTo('POST', 'agents/knowledge-shares')[0]?.body).toMatchObject({ guest_safe: false })
  })

  it('is not offered to somebody who may not change knowledge bases', async () => {
    renderShare(['properties.view'])

    await screen.findByText('Signed in')
    expect(screen.queryByRole('button', { name: 'Also add to other agents' })).not.toBeInTheDocument()
  })
})
