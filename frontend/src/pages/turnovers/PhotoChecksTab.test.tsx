import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { CheckSummary, Damage, Finding, PhotoCheck, Place, Shot } from '@/api/photoChecks'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import { PhotoChecksTab } from '@/pages/turnovers/PhotoChecksTab'

/** Operations' photo checks. Every apartment and name here is invented. */

const MANAGER = ['tasks.view', 'tasks.create', 'inspections.manage', 'reservations.update']

const SUMMARY: CheckSummary = {
  id: 'chk_1',
  kind: 'cleaning',
  status: 'needs_fix',
  status_label: 'Needs re-cleaning',
  task_id: 'tsk_1',
  rounds: 1,
  started_at: '2026-12-12T10:00:00+00:00',
  finished_at: null,
}

const PLACE: Place = {
  key: 'prop_33:',
  property_id: 'prop_33',
  unit_id: null,
  name: 'Apartment 33',
  unit_name: null,
  standard: { id: 'std_1', is_active: true, angles: 2, ready_angles: 2 },
  clean: {
    id: 'tsk_1',
    reference: 'TSK-1',
    status: 'in_progress',
    status_label: 'In progress',
    scheduled_start: null,
    due_at: null,
    assignee: 'Rita Moss',
    checks: { cleaning: SUMMARY },
  },
  last_cleaning: null,
  last_checkout: null,
  open_damage: 1,
}

const DIRTY: Finding = {
  id: 'fnd_1',
  kind: 'cleanliness',
  severity: 'moderate',
  note: 'Crumbs on the worktop',
  fix: 'Wipe the worktop',
  location: 'left',
  status: 'open',
  ticket: null,
  fee_claim_id: null,
}
const BROKEN: Finding = { ...DIRTY, id: 'fnd_2', kind: 'damage', note: 'Cracked hob', fix: null, location: null }

const SHOT: Shot = {
  id: 'sht_1',
  angle_id: 'ang_1',
  status: 'fail',
  taken_at: '2026-12-12T10:01:00+00:00',
  taken_by: 'Sam Reed',
  photo: { id: 'sht_1', url: 'https://files.example.test/now?sig=1', width: 100, height: 80 },
  compared_with: { id: 'ref_1', url: 'https://files.example.test/ref?sig=1', width: 100, height: 80, is_standard: true, taken_at: null },
  reason: 'Crumbs were left.',
  summary: 'Crumbs were left.',
  can_recheck: false,
  findings: [DIRTY],
}

const CHECK: PhotoCheck = {
  ...SUMMARY,
  property: { id: 'prop_33', name: 'Apartment 33' },
  unit: null,
  task: {
    id: 'tsk_1',
    reference: 'TSK-1',
    kind: 'cleaning',
    status: 'in_progress',
    status_label: 'In progress',
    assignee: 'Rita Moss',
    reservation_id: 'res_1',
    checklist_open: [],
    blocked_reason: null,
  },
  started_by: 'Sam Reed',
  approved_by: null,
  approval_reason: null,
  angles: [{ id: 'ang_1', room: 'Kitchen', name: 'From the door', guidance: null, reference: SHOT.compared_with, shot: SHOT, earlier: [] }],
}

const DAMAGE: Damage = {
  ...BROKEN,
  check_id: 'chk_1',
  check_kind: 'checkout',
  found_at: null,
  property: { id: 'prop_33', name: 'Apartment 33' },
  unit: null,
  angle: 'Kitchen: From the door',
  reservation: { id: 'res_1', reference: 'HMABC' },
  shot: SHOT,
}

function render(route: string, permissions = MANAGER, check: PhotoCheck = CHECK) {
  const manages = permissions.includes('inspections.manage')
  const api = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET photo-checks/places': {
      body: {
        data: [PLACE, { ...PLACE, key: 'prop_22:', property_id: 'prop_22', name: 'Apartment 22', standard: null, clean: null, open_damage: 0 }],
        meta: { may_manage: manages, photos_notice: null },
      },
    },
    'GET photo-checks/checks/chk_1': { body: { data: check, meta: { may_manage: manages } } },
    'GET photo-checks/damage': { body: { data: [DAMAGE], meta: { total: 1 } } },
    'POST photo-checks/checks/chk_1/approve': { body: { data: { ...check, status: 'approved' } } },
    'POST photo-checks/findings/fnd_2/ticket': { body: { data: { ...BROKEN, ticket: { id: 'tsk_9', reference: 'TSK-9' } } } },
    'POST photo-checks/findings/fnd_2/claim': { body: { data: { ...BROKEN, fee_claim_id: 'clm_1' } } },
    'PATCH photo-checks/findings/fnd_1': { body: { data: { ...DIRTY, status: 'dismissed' } } },
  })
  renderWithProviders(<PhotoChecksTab />, { route })

  return api
}

describe('Photo checks', () => {
  it('shows where each apartment stands', async () => {
    render('/turnovers/photo-checks')

    const card = (await screen.findByRole('heading', { name: 'Apartment 33' })).closest('li') as HTMLElement
    expect(within(card).getByRole('link', { name: 'Needs re-cleaning' })).toHaveAttribute('href', '/turnovers/photo-checks?check=chk_1')
    expect(within(card).getByText(/Check is on/)).toBeInTheDocument()
    const other = screen.getByRole('heading', { name: 'Apartment 22' }).closest('li') as HTMLElement
    expect(within(other).getByRole('button', { name: 'Set up photo checks' })).toBeInTheDocument()
  })

  it('puts each photo beside the standard, with what to fix', async () => {
    render('/turnovers/photo-checks?check=chk_1')

    expect(await screen.findByRole('img', { name: 'Kitchen: From the door, the standard' })).toHaveAttribute('src', 'https://files.example.test/ref?sig=1')
    expect(screen.getByRole('img', { name: 'Kitchen: From the door, now' })).toBeInTheDocument()
    expect(screen.getByText('Crumbs on the worktop')).toBeInTheDocument()
    expect(screen.getByText('To do: Wipe the worktop')).toBeInTheDocument()
  })

  it('approves by hand only with a reason', async () => {
    const api = render('/turnovers/photo-checks?check=chk_1')
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Approve by hand' }))
    const dialog = screen.getByRole('alertdialog')
    expect(within(dialog).getByRole('button', { name: 'Approve' })).toBeDisabled()
    await user.type(within(dialog).getByLabelText('Why'), 'Seen by video call')
    await user.click(within(dialog).getByRole('button', { name: 'Approve' }))

    await waitFor(() => expect(api.callsTo('POST', 'photo-checks/checks/chk_1/approve')).toHaveLength(1))
    expect(api.callsTo('POST', 'photo-checks/checks/chk_1/approve')[0]?.body).toEqual({ reason: 'Seen by video call' })
  })

  it('offers no decisions to somebody who only watches', async () => {
    render('/turnovers/photo-checks?check=chk_1', ['tasks.view', 'inspections.perform'])

    expect(await screen.findByText('Crumbs on the worktop')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Approve by hand' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Not a problem' })).not.toBeInTheDocument()
  })

  it('turns damage into a ticket, and into a claim only once confirmed', async () => {
    const api = render('/turnovers/photo-checks?view=damage')
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Create ticket' }))
    await waitFor(() => expect(api.callsTo('POST', 'photo-checks/findings/fnd_2/ticket')).toHaveLength(1))

    await user.click(await screen.findByRole('button', { name: 'Record claim' }))
    expect(api.callsTo('POST', 'photo-checks/findings/fnd_2/claim')).toHaveLength(0)
    await user.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Record claim' }))
    await waitFor(() => expect(api.callsTo('POST', 'photo-checks/findings/fnd_2/claim')).toHaveLength(1))
  })
})
