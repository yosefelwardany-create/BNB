import { useState } from 'react'
import { describe, expect, it } from 'vitest'
import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { AgentGroup } from '@/api/types'
import { AgentChecklist, AgentGroupsDialog } from '@/components/AgentGroups'
import { TRIO } from '@/test/agentFixtures'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * Managing the account's groups of agents: make, rename, change who is in
 * it, delete. A group only picks agents; none of this switches anything.
 */
const LISBON: AgentGroup = {
  id: 'grp_1',
  name: 'Lisbon flats',
  property_ids: ['prp_1', 'prp_2'],
  created_by: 'Ana Ferreira',
  updated_at: '2026-12-01T10:00:00Z',
}

function renderGroups(groups: AgentGroup[] = [LISBON]) {
  const server = stubApi({
    'GET auth/me': { body: session() },
    'GET agents/groups': { body: { data: groups } },
  })
  let closed = 0

  renderWithProviders(<AgentGroupsDialog agents={TRIO} onClose={() => (closed += 1)} />)

  return { server, closed: () => closed }
}

describe('groups of agents', () => {
  it('lists each group with its agents', async () => {
    renderGroups()

    const dialog = await screen.findByRole('dialog', { name: 'Groups of agents' })
    const list = await within(dialog).findByRole('list', { name: 'Saved groups' })

    expect(within(list).getByText('Lisbon flats')).toBeInTheDocument()
    expect(within(list).getByText('2 agents: Alex, Bea')).toBeInTheDocument()
  })

  it('renames a group and changes who is in it', async () => {
    const { server } = renderGroups()
    server.on('PATCH agents/groups/grp_1', (call) => ({ body: { data: { ...LISBON, ...(call.body as object) } } }))

    await userEvent.click(await screen.findByRole('button', { name: 'Edit Lisbon flats' }))

    const dialog = screen.getByRole('dialog', { name: 'Edit “Lisbon flats”' })
    const name = within(dialog).getByLabelText('Group name')
    await userEvent.clear(name)
    await userEvent.type(name, 'Old town')
    await userEvent.click(within(dialog).getByRole('button', { name: /Bea/, pressed: true }))
    await userEvent.click(within(dialog).getByRole('button', { name: /Cy/, pressed: false }))
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save group of 2' }))

    expect(server.callsTo('PATCH', 'agents/groups/grp_1')[0]?.body).toEqual({
      name: 'Old town',
      property_ids: ['prp_1', 'prp_3'],
    })
    expect(await screen.findByRole('dialog', { name: 'Groups of agents' })).toBeInTheDocument()
  })

  it('shows the server’s reason when a group cannot be saved', async () => {
    const { server } = renderGroups()
    server.on('POST agents/groups', {
      status: 422,
      body: { message: 'There is already a group with that name.', errors: { name: ['There is already a group with that name.'] } },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'New group' }))
    const dialog = screen.getByRole('dialog', { name: 'New group' })

    // Named and with somebody in it, or not at all.
    const save = within(dialog).getByRole('button', { name: 'Save group of 0' })
    expect(save).toBeDisabled()

    await userEvent.type(within(dialog).getByLabelText('Group name'), 'lisbon FLATS')
    await userEvent.click(within(dialog).getByRole('button', { name: /Alex/, pressed: false }))
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save group of 1' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('There is already a group with that name.')
  })

  it('deletes only after asking, and says the agents are untouched', async () => {
    const { server } = renderGroups()
    server.on('DELETE agents/groups/grp_1', { body: { data: { deleted: true } } })

    await userEvent.click(await screen.findByRole('button', { name: 'Delete Lisbon flats' }))
    const ask = screen.getByRole('group', { name: 'Delete Lisbon flats?' })
    expect(ask).toHaveTextContent('The agents in it are not changed.')
    expect(server.callsTo('DELETE', 'agents/groups/grp_1')).toHaveLength(0)

    await userEvent.click(within(ask).getByRole('button', { name: 'Keep it' }))
    expect(server.callsTo('DELETE', 'agents/groups/grp_1')).toHaveLength(0)

    await userEvent.click(screen.getByRole('button', { name: 'Delete Lisbon flats' }))
    await userEvent.click(screen.getByRole('button', { name: 'Delete group' }))

    expect(server.callsTo('DELETE', 'agents/groups/grp_1')).toHaveLength(1)
    expect(server.calls.some((call) => call.path === 'agents/bulk')).toBe(false)
  })
})

describe('picking agents with toggle buttons', () => {
  it('lights a chosen agent, dims the rest, and flips from the keyboard', async () => {
    const chosen: string[][] = []
    function Picker() {
      const [value, setValue] = useState<string[]>(['prp_1'])

      return (
        <AgentChecklist
          agents={TRIO}
          value={value}
          onChange={(ids) => {
            chosen.push(ids)
            setValue(ids)
          }}
          label="Agents to add it to"
        />
      )
    }
    stubApi({ 'GET auth/me': { body: session() } })
    renderWithProviders(<Picker />)

    const group = screen.getByRole('group', { name: 'Agents to add it to' })
    // Buttons, not a dropdown or checkboxes.
    expect(within(group).queryByRole('combobox')).not.toBeInTheDocument()
    expect(within(group).queryByRole('checkbox')).not.toBeInTheDocument()

    const alex = within(group).getByRole('button', { name: /Alex/ })
    const bea = within(group).getByRole('button', { name: /Bea/ })
    expect(alex).toBePressed()
    expect(alex).toHaveClass('is-on')
    expect(bea).not.toBePressed()
    expect(bea).not.toHaveClass('is-on')
    expect(group).toHaveTextContent('1 of 3 chosen')

    // Tab to the next toggle and Space turns it on; Enter turns it off again.
    alex.focus()
    await userEvent.tab()
    expect(bea).toHaveFocus()
    await userEvent.keyboard(' ')
    expect(bea).toBePressed()
    expect(bea).toHaveClass('is-on')
    expect(group).toHaveTextContent('2 of 3 chosen')
    expect(chosen.at(-1)).toEqual(['prp_1', 'prp_2'])

    await userEvent.keyboard('{Enter}')
    expect(bea).not.toBePressed()
    expect(chosen.at(-1)).toEqual(['prp_1'])

    await userEvent.click(alex)
    expect(alex).not.toBePressed()
    expect(chosen.at(-1)).toEqual([])
  })
})
