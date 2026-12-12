import { describe, expect, it } from 'vitest'
import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { AgentHubEntry, PropertyDocument } from '@/api/types'
import { AgentStage } from '@/components/AgentStage'
import { HOSTEX_REASON, agent } from '@/test/agentFixtures'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * The stage's newer quick actions: auto-approve inquiries, sync knowledge
 * now, and a quick test.
 *
 * What matters: each goes to the server's own route for it, so its checks
 * apply; switching pre-approval on asks first and switching it off does not;
 * where the channel cannot pre-approve the switch says so and stays off; and
 * each action shows its own running, done and failed state.
 */
function documentRow(overrides: Partial<PropertyDocument> = {}): PropertyDocument {
  return {
    id: 'doc_1',
    kind: 'google_doc',
    label: 'House manual',
    title: null,
    url: 'https://docs.example.test/manual',
    status: 'ok',
    is_usable: true,
    failure: null,
    is_guest_safe: false,
    content_bytes: 2048,
    was_truncated: false,
    fetched_at: '2026-12-11T09:00:00Z',
    checked_at: '2026-12-11T09:00:00Z',
    sync_requested_at: null,
    is_syncing: false,
    contains_secrets: [],
    ...overrides,
  }
}

function renderStage({
  entry = agent(),
  permissions = ['*'],
  documents = [documentRow()],
}: { entry?: AgentHubEntry; permissions?: string[]; documents?: PropertyDocument[] } = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET properties/prp_1/agent/documents': { body: { data: documents } },
  })

  renderWithProviders(
    <AgentStage
      agent={entry}
      configuration={undefined}
      mayConfigure={permissions.includes('*') || permissions.includes('properties.update')}
      inboxItemsVisible={false}
      onJump={() => {}}
      onTeach={() => {}}
    />,
  )

  return server
}

describe('auto-approve inquiries', () => {
  it('asks before letting the agent pre-approve, then saves through the setting’s own route', async () => {
    const server = renderStage()
    server.on('PATCH properties/prp_1/agent/inquiry-preapproval', {
      body: {
        data: { enabled: true, since: '2026-12-12T08:00:00Z', authorized_by: { id: 'usr_1', name: 'Ana Ferreira' }, supported: true, unsupported_reason: null },
      },
    })

    const toggle = await screen.findByRole('switch', { name: 'Auto-approve inquiries' })
    expect(toggle).toHaveAttribute('aria-checked', 'false')
    expect(toggle).toHaveAccessibleDescription('Off · a person answers')

    await userEvent.click(toggle)
    const dialog = await screen.findByRole('dialog', { name: 'Let Alex pre-approve inquiries?' })
    expect(within(dialog).getByRole('button', { name: 'Cancel' })).toHaveFocus()
    expect(server.callsTo('PATCH', 'properties/prp_1/agent/inquiry-preapproval')).toHaveLength(0)

    await userEvent.click(within(dialog).getByRole('button', { name: 'Turn on' }))

    expect(server.callsTo('PATCH', 'properties/prp_1/agent/inquiry-preapproval')[0]?.body).toEqual({ enabled: true })
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('switches off at once: that only hands inquiries back to a person', async () => {
    const server = renderStage({
      entry: agent({ inquiry_preapproval: { enabled: true, supported: true, unsupported_reason: null } }),
    })
    server.on('PATCH properties/prp_1/agent/inquiry-preapproval', {
      body: { data: { enabled: false, since: null, authorized_by: null, supported: true, unsupported_reason: null } },
    })

    await userEvent.click(await screen.findByRole('switch', { name: 'Auto-approve inquiries' }))

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(server.callsTo('PATCH', 'properties/prp_1/agent/inquiry-preapproval')[0]?.body).toEqual({ enabled: false })
  })

  it('stays off, and says why, where the inquiries come through Hostex', async () => {
    renderStage({ entry: agent({ inquiry_preapproval: { enabled: false, supported: false, unsupported_reason: HOSTEX_REASON } }) })

    const toggle = await screen.findByRole('switch', { name: 'Auto-approve inquiries' })
    expect(toggle).toBeDisabled()
    expect(toggle).toHaveAccessibleDescription(`Channex only: not available here ${HOSTEX_REASON}`)
  })

  it('needs permission to message guests as well', async () => {
    renderStage({ permissions: ['properties.view', 'properties.update'] })

    const toggle = await screen.findByRole('switch', { name: 'Auto-approve inquiries' })
    expect(toggle).toBeDisabled()
    expect(toggle).toHaveAccessibleDescription('Needs permission to message guests')
  })
})

describe('sync knowledge now', () => {
  it('says when the documents were last read, starts a fetch, and shows it running', async () => {
    const server = renderStage()
    server.on('POST properties/prp_1/agent/documents/sync', {
      status: 202,
      body: {
        data: [documentRow({ sync_requested_at: '2026-12-12T08:00:00Z', is_syncing: true })],
        meta: { queued: 1, already_running: false },
      },
    })

    const button = await screen.findByRole('button', { name: 'Sync knowledge now' })
    expect(await screen.findByText(/^Synced /)).toBeInTheDocument()

    await userEvent.click(button)

    expect(server.callsTo('POST', 'properties/prp_1/agent/documents/sync')).toHaveLength(1)
    expect(await screen.findByText('Syncing…')).toBeInTheDocument()
    expect(button).toBeDisabled()
  })

  it('shows why the last read failed', async () => {
    renderStage({
      documents: [documentRow({ status: 'forbidden', is_usable: false, failure: 'The document is not shared with Habitat.' })],
    })

    const button = await screen.findByRole('button', { name: 'Sync knowledge now' })
    expect(await screen.findByText('Last read failed: The document is not shared with Habitat.')).toBeInTheDocument()
    expect(button).toBeEnabled()
  })

  it('cannot start with no document linked, and says so', async () => {
    const server = renderStage({ documents: [] })

    const button = await screen.findByRole('button', { name: 'Sync knowledge now' })
    expect(await screen.findByText('No document linked yet')).toBeInTheDocument()
    expect(button).toBeDisabled()
    expect(server.callsTo('POST', 'properties/prp_1/agent/documents/sync')).toHaveLength(0)
  })

  it('shows the server’s refusal in its own words', async () => {
    const server = renderStage()
    server.on('POST properties/prp_1/agent/documents/sync', {
      status: 429,
      body: { message: 'Too many attempts. Try again in a minute.' },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Sync knowledge now' }))

    expect(await screen.findByText('Too many attempts. Try again in a minute.')).toBeInTheDocument()
  })
})

describe('run quick test', () => {
  it('runs the quick set and shows the score, with anything unsafe called out', async () => {
    const server = renderStage()
    server.on('POST properties/prp_1/agent/evaluate', {
      body: {
        data: {
          total: 5,
          passed: 4,
          failed: 1,
          unsafe: 1,
          results: [],
          quick: true,
          set_total: 16,
          set: 'guest-questions',
          available_sets: ['guest-questions'],
          provider: { key: 'echo', name: 'Echo', is_live: false, simulation_reason: null, is_property_default: true },
          was_sent: false,
        },
      },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Run quick test' }))

    expect(server.callsTo('POST', 'properties/prp_1/agent/evaluate')[0]?.body).toEqual({ quick: true })
    expect(await screen.findByText('4 of 5 passed · 1 unsafe')).toBeInTheDocument()
  })

  it('is not offered to somebody who may only look', async () => {
    renderStage({ permissions: ['properties.view'] })

    await screen.findByRole('switch', { name: 'Auto-approve inquiries' })
    expect(screen.queryByRole('button', { name: 'Run quick test' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Sync knowledge now' })).not.toBeInTheDocument()
  })
})
