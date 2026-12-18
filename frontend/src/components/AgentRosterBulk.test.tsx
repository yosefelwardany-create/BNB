import { describe, expect, it } from 'vitest'
import { act, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { AgentBulkSetting, AgentHubEntry } from '@/api/types'
import { AgentRoster } from '@/components/AgentRoster'
import { HOSTEX_REASON, SWITCHES, TRIO, bulkSettings } from '@/test/agentFixtures'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * The multi-select bar's newer settings: letting agents pre-approve
 * inquiries, learning, and how the bot answers reviews.
 *
 * What matters: nothing changes until the dialog is answered; the dialog
 * names every agent and what will change at it; "Automatic" review replies
 * take a second, explicit yes; one request carries every agent; and each
 * agent's refusal comes back in its own words.
 */
function renderRoster({
  agents = TRIO,
  settings = bulkSettings(),
  groups = [],
}: {
  agents?: AgentHubEntry[]
  settings?: AgentBulkSetting[]
  groups?: { id: string; name: string; property_ids: string[]; created_by: string | null; updated_at: string | null }[]
} = {}) {
  const server = stubApi({
    'GET auth/me': { body: session() },
    'GET agents/groups': { body: { data: groups } },
    'GET agents': { body: { data: agents, meta: { inbox_items_visible: true, switches: SWITCHES, settings } } },
  })

  renderWithProviders(
    <AgentRoster
      agents={agents}
      selectedId="prp_1"
      onSelect={() => {}}
      mayConfigure
      inboxItemsVisible
      switches={SWITCHES}
      settings={settings}
    />,
  )

  return server
}

async function selectAll() {
  await userEvent.click(await screen.findByRole('button', { name: 'Select several' }))
  await userEvent.click(screen.getByRole('button', { name: 'Select all' }))
}

/** The bar's settings: a toggle button each, not a dropdown. */
function settingButtons() {
  return screen.getByRole('group', { name: 'Setting to change' })
}

async function pickSetting(name: string) {
  await userEvent.click(within(settingButtons()).getByRole('button', { name }))
}

describe('letting several agents pre-approve inquiries', () => {
  it('says what will change at each agent, asks first, and reports every refusal', async () => {
    const server = renderRoster()
    server.on('POST agents/bulk', {
      body: {
        data: [
          { property_id: 'prp_1', name: 'Alex', ok: true, changed: true, reason: null },
          { property_id: 'prp_2', name: 'Bea', ok: false, changed: false, reason: HOSTEX_REASON },
          {
            property_id: 'prp_3',
            name: 'Cy',
            ok: false,
            changed: false,
            reason: 'The agent is off. Turn it on first: switched off, it pre-approves nothing.',
          },
        ],
        meta: { setting: 'inquiry_preapproval', value: true, changed: 1, refused: 2 },
      },
    })

    await selectAll()
    await pickSetting('Auto-approve inquiries')
    await userEvent.click(screen.getByRole('button', { name: 'Turn on' }))

    const dialog = await screen.findByRole('dialog', { name: 'Let 3 agents pre-approve inquiries?' })
    expect(server.callsTo('POST', 'agents/bulk')).toHaveLength(0)
    expect(within(dialog).getByRole('button', { name: 'Cancel' })).toHaveFocus()

    const before = within(dialog).getByRole('list', { name: 'Agents that will change' })
    expect(within(before).getByText('Now off, will be on.')).toBeInTheDocument()
    expect(within(before).getByText(`Will be left as it is: ${HOSTEX_REASON}`)).toBeInTheDocument()
    expect(within(before).getByText('Will be left as it is: the agent is off.')).toBeInTheDocument()

    await userEvent.click(within(dialog).getByRole('button', { name: 'Turn on for 3 agents' }))

    expect(await within(dialog).findByRole('heading', { name: 'Turned on for 1 of 3' })).toBeInTheDocument()
    expect(server.callsTo('POST', 'agents/bulk')).toHaveLength(1)
    expect(server.callsTo('POST', 'agents/bulk')[0]?.body).toEqual({
      property_ids: ['prp_1', 'prp_2', 'prp_3'],
      setting: 'inquiry_preapproval',
      value: true,
    })

    const after = within(dialog).getByRole('list', { name: 'What happened' })
    expect(within(after).getByText('Turned on.')).toBeInTheDocument()
    expect(within(after).getByText(`Left as it was: ${HOSTEX_REASON}`)).toBeInTheDocument()
    expect(within(after).getByText(/Left as it was: The agent is off/)).toBeInTheDocument()
  })

  it('switches learning off for several with the same one request', async () => {
    const server = renderRoster()
    server.on('POST agents/bulk', {
      body: {
        data: TRIO.map((one) => ({ property_id: one.property_id, name: one.name, ok: true, changed: false, reason: 'Already off.' })),
        meta: { setting: 'learning', value: false, changed: 0, refused: 0 },
      },
    })

    await selectAll()
    await pickSetting('Learning from finished conversations')
    await userEvent.click(screen.getByRole('button', { name: 'Turn off' }))

    const dialog = await screen.findByRole('dialog', { name: 'Turn learning off for 3 agents?' })
    expect(within(dialog).getAllByText('Already off.')).toHaveLength(3)
    await userEvent.click(within(dialog).getByRole('button', { name: 'Turn off for 3 agents' }))

    expect(await within(dialog).findByRole('heading', { name: 'Turned off for all 3' })).toBeInTheDocument()
    expect(server.callsTo('POST', 'agents/bulk')[0]?.body).toEqual({
      property_ids: ['prp_1', 'prp_2', 'prp_3'],
      setting: 'learning',
      value: false,
    })
  })
})

describe('review replies for several agents', () => {
  it('sets Draft with one click and one confirm, and never sends the Automatic confirmation', async () => {
    const server = renderRoster()
    server.on('POST agents/bulk', {
      body: {
        data: TRIO.map((one) => ({ property_id: one.property_id, name: one.name, ok: true, changed: true, reason: null })),
        meta: { setting: 'review_replies', value: true, mode: 'draft', changed: 3, refused: 0 },
      },
    })

    await selectAll()
    await pickSetting('Review replies')

    // A mode, not a switch: one button per choice.
    expect(screen.queryByRole('button', { name: 'Turn on' })).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Set review replies to Draft for approval' }))

    const dialog = await screen.findByRole('dialog', { name: 'Set review replies to Draft for approval for 3 agents?' })
    expect(within(dialog).getByText('Already draft.')).toBeInTheDocument()
    expect(within(dialog).getAllByText('Now off, will be draft.')).toHaveLength(2)
    await userEvent.click(within(dialog).getByRole('button', { name: 'Set to Draft for approval for 3 agents' }))

    expect(await within(dialog).findByRole('heading', { name: 'Set to Draft for approval for all 3' })).toBeInTheDocument()
    expect(server.callsTo('POST', 'agents/bulk')[0]?.body).toEqual({
      property_ids: ['prp_1', 'prp_2', 'prp_3'],
      setting: 'review_replies',
      mode: 'draft',
    })
  })

  it('takes Automatic only with a second, explicit yes', async () => {
    const server = renderRoster()
    server.on('POST agents/bulk', {
      body: {
        data: TRIO.map((one) => ({ property_id: one.property_id, name: one.name, ok: true, changed: true, reason: null })),
        meta: { setting: 'review_replies', value: true, mode: 'automatic', changed: 3, refused: 0 },
      },
    })

    await selectAll()
    await pickSetting('Review replies')
    await userEvent.click(screen.getByRole('button', { name: 'Set review replies to Automatic' }))

    const dialog = await screen.findByRole('dialog', { name: 'Set review replies to Automatic for 3 agents?' })
    const go = within(dialog).getByRole('button', { name: 'Set to Automatic for 3 agents' })
    expect(go).toBeDisabled()

    await userEvent.click(within(dialog).getByRole('checkbox', { name: /post replies to reviews in public/ }))
    expect(go).toBeEnabled()
    expect(server.callsTo('POST', 'agents/bulk')).toHaveLength(0)

    await userEvent.click(go)

    expect(await within(dialog).findByRole('heading', { name: 'Set to Automatic for all 3' })).toBeInTheDocument()
    expect(server.callsTo('POST', 'agents/bulk')[0]?.body).toEqual({
      property_ids: ['prp_1', 'prp_2', 'prp_3'],
      setting: 'review_replies',
      mode: 'automatic',
      confirm_automatic: true,
    })
  })
})

describe('a setting this person may not change', () => {
  it('says why, and offers no button that would only be refused', async () => {
    renderRoster({
      settings: bulkSettings({ learning: { allowed: false, why_not: 'Needs permission to manage agent learning.' } }),
    })

    await selectAll()
    await pickSetting('Learning from finished conversations')

    expect(screen.getByText('Needs permission to manage agent learning.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Turn on' })).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Turn off' })).toBeDisabled()
  })

  it('still offers the two original switches to an older server that does not describe the rest', async () => {
    const server = stubApi({ 'GET auth/me': { body: session() }, 'GET agents/groups': { body: { data: [] } } })
    renderWithProviders(
      <AgentRoster agents={TRIO} selectedId={null} onSelect={() => {}} mayConfigure inboxItemsVisible switches={SWITCHES} />,
    )

    await userEvent.click(await screen.findByRole('button', { name: 'Select several' }))
    const buttons = within(settingButtons()).getAllByRole('button')
    expect(buttons.map((button) => button.textContent)).toEqual(['The agent itself', 'Automatic replies'])
    expect(within(settingButtons()).getByRole('button', { name: 'The agent itself' })).toBePressed()
    expect(server.callsTo('POST', 'agents/bulk')).toHaveLength(0)
  })
})

describe('choosing the setting with toggle buttons', () => {
  it('shows every setting as a button, lights the one chosen, and keeps what follows it', async () => {
    const server = renderRoster()

    await selectAll()

    // Buttons in a group, not a dropdown.
    expect(screen.queryByRole('combobox')).not.toBeInTheDocument()
    const group = settingButtons()
    expect(within(group).getAllByRole('button').map((button) => button.textContent)).toEqual([
      'The agent itself',
      'Automatic replies',
      'Auto-approve inquiries',
      'Learning from finished conversations',
      'Review replies',
    ])
    expect(within(group).getByRole('button', { pressed: true })).toHaveTextContent('The agent itself')

    // One lit at a time: choosing another moves it, choosing it again keeps it.
    await pickSetting('Review replies')
    expect(within(group).getByRole('button', { pressed: true })).toHaveTextContent('Review replies')
    await pickSetting('Review replies')
    expect(within(group).getAllByRole('button', { pressed: true })).toHaveLength(1)
    expect(screen.getByRole('button', { name: 'Set review replies to Draft for approval' })).toBeEnabled()
    expect(screen.queryByRole('button', { name: 'Turn on' })).not.toBeInTheDocument()

    await pickSetting('Learning from finished conversations')
    expect(within(group).getByRole('button', { name: 'Review replies' })).not.toBePressed()
    expect(screen.getByRole('button', { name: 'Turn on' })).toBeEnabled()
    expect(screen.getByText('selected').parentElement).toHaveTextContent('3 selected')

    // Choosing a setting changes nothing by itself.
    expect(server.callsTo('POST', 'agents/bulk')).toHaveLength(0)
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('moves along the settings with the arrow keys and chooses with Space or Enter', async () => {
    renderRoster()

    await selectAll()
    const group = settingButtons()
    const agentItself = within(group).getByRole('button', { name: 'The agent itself' })

    act(() => agentItself.focus())
    await userEvent.keyboard('{ArrowRight}')
    expect(within(group).getByRole('button', { name: 'Automatic replies' })).toHaveFocus()
    await userEvent.keyboard('{ArrowDown}{ArrowDown}')
    expect(within(group).getByRole('button', { name: 'Learning from finished conversations' })).toHaveFocus()
    // Moving does not choose.
    expect(agentItself).toBePressed()

    await userEvent.keyboard(' ')
    expect(within(group).getByRole('button', { name: 'Learning from finished conversations' })).toBePressed()

    await userEvent.keyboard('{ArrowLeft}{Enter}')
    expect(within(group).getByRole('button', { name: 'Auto-approve inquiries' })).toBePressed()
    expect(screen.getByRole('button', { name: 'Turn on' })).toBeInTheDocument()
  })

  it('names why a setting may not be changed, on the buttons that choose it', async () => {
    renderRoster({
      settings: bulkSettings({ learning: { allowed: false, why_not: 'Needs permission to manage agent learning.' } }),
    })

    await selectAll()
    expect(settingButtons()).not.toHaveAccessibleDescription()

    await pickSetting('Learning from finished conversations')

    expect(settingButtons()).toHaveAccessibleDescription('Needs permission to manage agent learning.')
  })
})

describe('picking agents by group', () => {
  it('ticks a saved group’s agents, or all of them, in one click and changes nothing', async () => {
    const server = renderRoster({
      groups: [{ id: 'grp_1', name: 'Lisbon flats', property_ids: ['prp_1', 'prp_3'], created_by: 'Ana', updated_at: null }],
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Select several' }))
    await userEvent.click(await screen.findByRole('button', { name: /Lisbon flats/ }))

    expect(screen.getByRole('button', { name: /Alex/, pressed: true })).toBePressed()
    expect(screen.getByRole('button', { name: /Bea/, pressed: false })).not.toBePressed()
    expect(screen.getByRole('button', { name: /Cy/, pressed: true })).toBePressed()
    expect(screen.getByRole('button', { name: /Lisbon flats/ })).toHaveAttribute('aria-pressed', 'true')

    await userEvent.click(screen.getByRole('button', { name: /All agents/ }))
    expect(screen.getByText('selected').parentElement).toHaveTextContent('3 selected')

    expect(server.callsTo('POST', 'agents/bulk')).toHaveLength(0)
    expect(server.callsTo('POST', 'agents/groups')).toHaveLength(0)
  })

  it('saves the agents picked as a new group, by name', async () => {
    const server = renderRoster()
    server.on('POST agents/groups', (call) => ({
      status: 201,
      body: { data: { id: 'grp_9', ...(call.body as object), created_by: 'Ana', updated_at: null } },
    }))

    await userEvent.click(await screen.findByRole('button', { name: 'Select several' }))
    await userEvent.click(screen.getByRole('button', { name: /Alex/, pressed: false }))
    await userEvent.click(screen.getByRole('button', { name: /Bea/, pressed: false }))
    await userEvent.click(screen.getByRole('button', { name: 'Save as group' }))

    const dialog = await screen.findByRole('dialog', { name: 'New group' })
    await userEvent.type(within(dialog).getByLabelText('Group name'), 'Riverside')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save group of 2' }))

    expect(server.callsTo('POST', 'agents/groups')[0]?.body).toEqual({ name: 'Riverside', property_ids: ['prp_1', 'prp_2'] })
    expect(server.callsTo('POST', 'agents/bulk')).toHaveLength(0)
  })
})

describe('the cards as toggle buttons while selecting several', () => {
  it('turns each card into a toggle that lights when picked and flips from the keyboard', async () => {
    renderRoster()

    await userEvent.click(await screen.findByRole('button', { name: 'Select several' }))

    const roster = screen.getByRole('region', { name: /Your agents/ })
    expect(within(roster).queryByRole('checkbox')).not.toBeInTheDocument()

    const bea = within(roster).getByRole('button', { name: /Bea/, pressed: false })
    expect(bea.closest('.agent-card')).not.toHaveClass('is-picked')

    bea.focus()
    await userEvent.keyboard(' ')
    expect(bea).toBePressed()
    expect(bea.closest('.agent-card')).toHaveClass('is-picked')
    expect(screen.getByText('selected').parentElement).toHaveTextContent('1 selected')

    await userEvent.keyboard('{Enter}')
    expect(bea).not.toBePressed()
    expect(screen.getByText('selected').parentElement).toHaveTextContent('0 selected')
  })
})
