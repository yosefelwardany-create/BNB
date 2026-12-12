import { describe, expect, it } from 'vitest'
import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AgentLearning } from '@/components/AgentLearning'
import type { AgentLearningSettings, LearningProposal, LearningRun } from '@/api/learning'
import { diffWords } from '@/lib/textDiff'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * The learning section of the Agents screen.
 *
 * What matters: it is off until somebody switches it on; a proposal shows
 * exactly what it would write and exactly what that replaces; Approve and
 * Reject go to the server and nowhere else; a proposal whose entry has moved
 * on offers no Approve; and the review log says what each review did.
 */
function settings(overrides: Partial<AgentLearningSettings> = {}): AgentLearningSettings {
  return {
    property_id: 'prp_1',
    enabled: false,
    days: [1, 4],
    hour: 6,
    timezone: 'Europe/Lisbon',
    enabled_by: null,
    enabled_at: null,
    disabled_by: null,
    disabled_at: null,
    next_run_at: null,
    provider: { key: 'echo', name: 'Echo', is_live: false, simulation_reason: 'Local.' },
    may_manage: true,
    ...overrides,
  }
}

function proposal(overrides: Partial<LearningProposal> = {}): LearningProposal {
  return {
    id: 'lp_1',
    property_id: 'prp_1',
    run_id: 'run_1',
    kind: 'change_entry',
    kind_label: 'Change to an entry',
    topic: 'Parking',
    summary: 'Staff explained the garage in two conversations after the agent handed over.',
    proposed_text: 'Garage under the building, space 12.',
    current_text: 'Street parking only.',
    replaces_text: true,
    sources: [
      { conversation_id: 'cnv_1', url: '/inbox?conversation=cnv_1' },
      { conversation_id: 'cnv_2', url: '/inbox?conversation=cnv_2' },
    ],
    confidence: 0.82,
    origin: 'model',
    provider: 'claude',
    status: 'proposed',
    is_open: true,
    is_stale: false,
    stale_reason: null,
    rejection_reason: null,
    decided_by: null,
    decided_at: null,
    expires_at: '2026-12-28T06:05:00+00:00',
    created_at: '2026-12-14T06:05:00+00:00',
    ...overrides,
  }
}

function run(overrides: Partial<LearningRun> = {}): LearningRun {
  return {
    id: 'run_1',
    trigger: 'scheduled',
    status: 'completed',
    period_from: '2026-11-30T06:05:00+00:00',
    period_to: '2026-12-14T06:05:00+00:00',
    threads_read: 7,
    threads_with_staff: 4,
    threads_handed_off: 2,
    proposals_made: 1,
    method: 'heuristic',
    provider: 'echo',
    note: 'No language model is configured, so only simple pattern notes were drawn from staff replies.',
    skipped: { rejected_before: 1 },
    errors: [],
    requested_by: null,
    started_at: '2026-12-14T06:05:00+00:00',
    finished_at: '2026-12-14T06:05:02+00:00',
    ...overrides,
  }
}

function renderLearning({
  current = settings(),
  proposals = [proposal()],
  runs = [run()],
  permissions = ['*'],
}: {
  current?: AgentLearningSettings
  proposals?: LearningProposal[]
  runs?: LearningRun[]
  permissions?: string[]
} = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET properties/prp_1/agent/learning': { body: { data: current } },
    'PATCH properties/prp_1/agent/learning': (call) => ({
      body: { data: { ...current, ...(call.body as object) } },
    }),
    'GET properties/prp_1/agent/learning/proposals': {
      body: { data: proposals, meta: { waiting: proposals.filter((row) => row.is_open).length } },
    },
    'GET properties/prp_1/agent/learning/runs': { body: { data: runs } },
    'POST properties/prp_1/agent/learning/proposals/lp_1/approve': {
      body: { data: proposal({ status: 'approved', is_open: false }) },
    },
    'POST properties/prp_1/agent/learning/proposals/lp_1/reject': {
      body: { data: proposal({ status: 'rejected', is_open: false }) },
    },
  })

  renderWithProviders(<AgentLearning propertyId="prp_1" />)

  return server
}

describe('the switch', () => {
  it('is off by default and says that nothing is read while off', async () => {
    renderLearning({ proposals: [], runs: [] })

    const toggle = await screen.findByRole('switch', { name: 'Learn from finished conversations' })
    expect(toggle).not.toBeChecked()
    expect(screen.getByText(/Nothing is read and nothing is proposed/)).toBeInTheDocument()
    expect(screen.getByText('No reviews yet.')).toBeInTheDocument()
  })

  it('switches on through the API when somebody may manage agents', async () => {
    const server = renderLearning({ proposals: [], runs: [] })

    await userEvent.click(await screen.findByRole('switch', { name: 'Learn from finished conversations' }))

    const calls = server.callsTo('PATCH', 'properties/prp_1/agent/learning')
    expect(calls).toHaveLength(1)
    expect(calls[0]?.body).toEqual({ enabled: true })
  })

  it('cannot be switched by somebody who may not manage agents', async () => {
    renderLearning({ current: settings({ may_manage: false }), permissions: ['properties.view'] })

    expect(await screen.findByRole('switch', { name: 'Learn from finished conversations' })).toBeDisabled()
    expect(screen.queryByRole('button', { name: /Approve/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Turn it down/ })).not.toBeInTheDocument()
    expect(screen.getByText(/Only somebody allowed to manage agents/)).toBeInTheDocument()
  })

  it('says who switched it on', async () => {
    renderLearning({
      current: settings({ enabled: true, enabled_by: 'Yasser Example', enabled_at: '2026-12-09T10:00:00+00:00' }),
    })

    expect(await screen.findByRole('switch', { name: 'Learn from finished conversations' })).toBeChecked()
    expect(screen.getByText(/Switched on by Yasser Example/)).toBeInTheDocument()
  })
})

describe('a proposal', () => {
  it('shows the exact text before and after, with what goes and what arrives marked', async () => {
    renderLearning()

    const before = await screen.findByRole('figure', { name: 'Before' })
    const after = screen.getByRole('figure', { name: 'After' })

    expect(before).toHaveTextContent('Street parking only.')
    expect(after).toHaveTextContent('Garage under the building, space 12.')
    expect(before.querySelector('del')).not.toBeNull()
    expect(after.querySelector('ins')).not.toBeNull()
    expect(within(after).queryByText('Street')).not.toBeInTheDocument()
  })

  it('shows a new entry against nothing', async () => {
    renderLearning({ proposals: [proposal({ kind: 'new_entry', kind_label: 'New knowledge-base entry', current_text: null, replaces_text: false })] })

    expect(await screen.findByText('No entry yet.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Approve and add' })).toBeInTheDocument()
  })

  it('links its source threads without quoting them, and says where it came from', async () => {
    renderLearning({ proposals: [proposal({ origin: 'heuristic', provider: 'echo' })] })

    const link = await screen.findByRole('link', { name: 'conversation 1' })
    expect(link).toHaveAttribute('href', '/inbox?conversation=cnv_1')
    expect(screen.getByRole('link', { name: 'conversation 2' })).toBeInTheDocument()
    expect(screen.getByText(/Local pattern note — no AI/)).toBeInTheDocument()
  })

  it('approves through the API, guest-safe only when ticked', async () => {
    const server = renderLearning({ proposals: [proposal({ kind: 'new_entry', current_text: null, replaces_text: false })] })

    await userEvent.click(await screen.findByRole('checkbox', { name: 'The agent may tell guests this' }))
    await userEvent.click(screen.getByRole('button', { name: 'Approve and add' }))

    const calls = server.callsTo('POST', 'properties/prp_1/agent/learning/proposals/lp_1/approve')
    expect(calls).toHaveLength(1)
    expect(calls[0]?.body).toEqual({ guest_safe: true })
  })

  it('rejects through the API with the reason', async () => {
    const server = renderLearning()

    await userEvent.click(await screen.findByRole('button', { name: /Turn it down/ }))
    await userEvent.type(screen.getByRole('textbox'), 'The garage closes in January.')
    await userEvent.click(screen.getByRole('button', { name: /Confirm turning it down/ }))

    const calls = server.callsTo('POST', 'properties/prp_1/agent/learning/proposals/lp_1/reject')
    expect(calls).toHaveLength(1)
    expect(calls[0]?.body).toEqual({ because: 'The garage closes in January.' })
    expect(server.callsTo('POST', 'properties/prp_1/agent/learning/proposals/lp_1/approve')).toHaveLength(0)
  })

  it('offers no Approve once the entry has moved on', async () => {
    renderLearning({
      proposals: [proposal({ is_stale: true, stale_reason: 'The entry has been edited since this was proposed.' })],
    })

    expect(await screen.findByText(/edited since this was proposed/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Approve/ })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Turn it down/ })).toBeInTheDocument()
  })

  it('shows the conflict the server reports', async () => {
    const server = renderLearning()
    server.on('POST properties/prp_1/agent/learning/proposals/lp_1/approve', {
      status: 409,
      body: { message: 'The entry has been edited since this was proposed. Nothing was changed.' },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Approve and replace' }))

    expect(await screen.findByText(/Nothing was changed/)).toBeInTheDocument()
  })
})

describe('the review log', () => {
  it('says what each review read and proposed, and why things were left out', async () => {
    renderLearning({
      runs: [
        run(),
        run({
          id: 'run_0',
          status: 'skipped',
          threads_read: 0,
          proposals_made: 0,
          method: null,
          note: 'Learning is off for this property, so nothing was read and nothing was proposed.',
          skipped: { learning_off: 1 },
        }),
      ],
    })

    const log = await screen.findByRole('list', { name: 'Review log' })
    expect(within(log).getByText(/7 threads read/)).toBeInTheDocument()
    expect(within(log).getByText(/4 with staff replies/)).toBeInTheDocument()
    expect(within(log).getByText(/2 after a hand-off/)).toBeInTheDocument()
    expect(within(log).getByText(/1 proposal/)).toBeInTheDocument()
    expect(within(log).getByText(/turned down before \(1\)/)).toBeInTheDocument()
    expect(within(log).getByText('Skipped')).toBeInTheDocument()
    expect(within(log).getByText(/Learning is off for this property/)).toBeInTheDocument()
  })
})

describe('the word diff', () => {
  it('rebuilds both texts exactly', () => {
    const before = 'Street parking only.\nAsk the host.'
    const after = 'Garage under the building.\nAsk the host.'
    const pieces = diffWords(before, after)

    expect(pieces.filter((p) => p.type !== 'added').map((p) => p.text).join('')).toBe(before)
    expect(pieces.filter((p) => p.type !== 'removed').map((p) => p.text).join('')).toBe(after)
    expect(pieces.some((p) => p.type === 'same' && p.text.includes('Ask the host.'))).toBe(true)
  })

  it('treats a new entry as wholly added', () => {
    expect(diffWords('', 'Garage.')).toEqual([{ type: 'added', text: 'Garage.' }])
  })
})

describe('sharing an approved learning', () => {
  it('offers to add what an approval wrote to other agents, and adds nothing by itself', async () => {
    const server = renderLearning()
    server.on('POST properties/prp_1/agent/learning/proposals/lp_1/approve', {
      body: { data: proposal({ status: 'approved', is_open: false, applied_entry_id: 'kn_5' }) },
    })

    await userEvent.click(await screen.findByRole('button', { name: /Approve and replace/ }))

    const offer = await screen.findByText(/Added “Parking” to this agent’s knowledge base/)
    const note = offer.closest('.share-offer') as HTMLElement
    expect(within(note).getByRole('button', { name: 'Also add to other agents' })).toBeInTheDocument()
    expect(server.calls.some((call) => call.path.startsWith('agents/knowledge-shares'))).toBe(false)

    await userEvent.click(within(note).getByRole('button', { name: 'Dismiss' }))
    expect(screen.queryByText(/Added “Parking” to this agent’s knowledge base/)).not.toBeInTheDocument()
  })
})
