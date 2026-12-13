import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { Cleaner, CleanerOption, CleanersResponse, PropertyCleaners } from '@/api/cleaners'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import { CleanersTab } from '@/pages/turnovers/CleanersTab'

/**
 * The host's Cleaners screen. Every name, address and link here is invented.
 */

const HOST = ['tasks.view', 'tasks.assign', 'users.view', 'users.invite', 'users.update', 'users.deactivate', 'properties.update', 'checklists.manage']

function cleaner(overrides: Partial<Cleaner> = {}): Cleaner {
  return {
    id: 'usr_rita',
    kind: 'member',
    membership_id: 'mem_rita',
    invitation_id: null,
    name: 'Rita Moss',
    first_name: 'Rita',
    last_name: 'Moss',
    initials: 'RM',
    email: 'rita@example.test',
    phone: '+351 900 000 001',
    notes: null,
    pay_rate: { amount: 2500, currency: 'EUR', formatted: '25.00', unit: 'per_turnover' },
    status: 'active',
    properties: [
      { id: 'prop_azul', name: 'Casa Azul', rank: 'primary' },
      { id: 'prop_verde', name: 'Casa Verde', rank: 'backup' },
    ],
    upcoming_turnovers: 3,
    last_login_at: null,
    joined_at: '2026-11-01T10:00:00+00:00',
    invitation_expires_at: null,
    ...overrides,
  }
}

const INVITED = cleaner({
  id: 'inv_joao',
  kind: 'invitation',
  membership_id: null,
  invitation_id: 'inv_joao',
  name: 'Joao Pires',
  first_name: 'Joao',
  last_name: 'Pires',
  initials: 'JP',
  email: 'joao@example.test',
  phone: null,
  pay_rate: null,
  status: 'invited',
  properties: [],
  upcoming_turnovers: 0,
  invitation_expires_at: '2026-12-28T10:00:00+00:00',
})

function list(data: Cleaner[], can: Partial<CleanersResponse['meta']['can']> = {}): CleanersResponse {
  return {
    data,
    meta: {
      currencies: ['EUR', 'USD'],
      default_currency: 'EUR',
      pay_rate_units: ['per_hour', 'per_turnover'],
      can: { create: true, update: true, deactivate: true, assign: true, ...can },
    },
  }
}

const OPTIONS: CleanerOption[] = [
  { id: 'usr_ana', name: 'Ana Brito', initials: 'AB', rank: null, active: true },
  { id: 'usr_rita', name: 'Rita Moss', initials: 'RM', rank: null, active: true },
]

const AZUL: PropertyCleaners = {
  id: 'prop_azul',
  name: 'Casa Azul',
  cleaner_access_notes: null,
  primary: { id: 'usr_rita', name: 'Rita Moss', initials: 'RM', active: true },
  backups: [],
  contacts: [{ id: 'hlp_1', name: 'Night cover', phone: '+351 900 000 009', is_primary: false }],
}

function render(permissions: string[] = HOST, cleaners: CleanersResponse = list([cleaner(), INVITED])) {
  const api = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET operations/cleaners': { body: cleaners },
    'GET operations/cleaners/assignments': { body: { data: [AZUL] } },
    'GET operations/cleaners/options': { body: { data: OPTIONS } },
  })

  renderWithProviders(<CleanersTab />, { route: '/turnovers/cleaners' })

  return api
}

describe('Cleaners', () => {
  it('shows each cleaner with their status, contact, properties, upcoming work and pay', async () => {
    render()

    const rita = await screen.findByRole('article', { name: 'Rita Moss' })
    expect(within(rita).getByText('RM')).toBeInTheDocument()
    expect(within(rita).getByText('Active')).toBeInTheDocument()
    expect(within(rita).getByRole('link', { name: /rita@example\.test/ })).toHaveAttribute('href', 'mailto:rita@example.test')
    expect(within(rita).getByRole('link', { name: /900 000 001/ })).toHaveAttribute('href', 'tel:+351900000001')
    expect(within(rita).getByText('Casa Azul')).toBeInTheDocument()
    expect(within(rita).getByText('Casa Verde')).toBeInTheDocument()
    expect(within(rita).getByText('3 turnovers')).toBeInTheDocument()
    expect(within(rita).getByText(/€25\.00 per turnover/)).toBeInTheDocument()

    const joao = screen.getByRole('article', { name: 'Joao Pires' })
    expect(within(joao).getByText('Invited')).toBeInTheDocument()
    expect(within(joao).getByRole('button', { name: 'New invitation link' })).toBeInTheDocument()
  })

  it('filters by status', async () => {
    render()
    await screen.findByRole('article', { name: 'Rita Moss' })

    await userEvent.click(screen.getByRole('radio', { name: 'Invited' }))

    expect(screen.queryByRole('article', { name: 'Rita Moss' })).not.toBeInTheDocument()
    expect(screen.getByRole('article', { name: 'Joao Pires' })).toBeInTheDocument()
  })

  it('adds a cleaner by invitation and shows the link once, to copy', async () => {
    const api = render()
    api.on('POST operations/cleaners', (call) => ({
      status: 201,
      body: {
        message: 'Invitation ready for lia@example.test. Send them the link.',
        data: cleaner({ ...INVITED, id: 'inv_lia', name: 'Lia Sol', email: (call.body as { email: string }).email }),
        meta: { accept_url: 'https://app.example.test/invitations/sample-token' },
      },
    }))

    await userEvent.click(await screen.findByRole('button', { name: 'Add cleaner' }))
    const dialog = screen.getByRole('dialog', { name: 'Add cleaner' })

    await userEvent.type(within(dialog).getByLabelText(/First name/), 'Lia')
    await userEvent.type(within(dialog).getByLabelText(/Last name/), 'Sol')
    await userEvent.type(within(dialog).getByLabelText(/Email/), 'lia@example.test')
    await userEvent.selectOptions(within(dialog).getByLabelText('Casa Azul'), 'backup')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add and get link' }))

    expect(await screen.findByText('https://app.example.test/invitations/sample-token')).toBeInTheDocument()
    expect(screen.getByText(/Send Lia Sol this link/)).toBeInTheDocument()

    const sent = api.callsTo('POST', 'operations/cleaners')[0]?.body as Record<string, unknown>
    expect(sent).toMatchObject({
      first_name: 'Lia',
      last_name: 'Sol',
      email: 'lia@example.test',
      access: 'invite',
      properties: [{ property_id: 'prop_azul', rank: 'backup' }],
    })
    expect(sent).not.toHaveProperty('password')

    await userEvent.click(screen.getByRole('button', { name: 'I have sent it' }))
    expect(screen.queryByText('https://app.example.test/invitations/sample-token')).not.toBeInTheDocument()
  })

  it('adds a cleaner with a password set now, at least 10 characters, and never shows it back', async () => {
    const api = render()
    api.on('POST operations/cleaners', {
      status: 201,
      body: { message: 'Lia can sign in now with the password you set.', data: cleaner({ id: 'usr_lia', name: 'Lia Sol' }), meta: { accept_url: null } },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Add cleaner' }))
    const dialog = screen.getByRole('dialog', { name: 'Add cleaner' })

    await userEvent.type(within(dialog).getByLabelText(/First name/), 'Lia')
    await userEvent.type(within(dialog).getByLabelText(/Email/), 'lia@example.test')
    await userEvent.click(within(dialog).getByRole('radio', { name: 'Set a password now' }))

    const password = within(dialog).getByLabelText(/^Password/)
    expect(password).toHaveAttribute('type', 'password')
    expect(password).toHaveAttribute('autocomplete', 'new-password')

    await userEvent.type(password, 'short')
    expect(within(dialog).getByRole('button', { name: 'Add cleaner' })).toBeDisabled()
    expect(within(dialog).getByText('At least 10 characters.')).toBeInTheDocument()

    await userEvent.type(password, '-enough-now')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add cleaner' }))

    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Add cleaner' })).not.toBeInTheDocument())
    expect(api.callsTo('POST', 'operations/cleaners')[0]?.body).toMatchObject({ access: 'password', password: 'short-enough-now' })
    expect(screen.queryByText('short-enough-now')).not.toBeInTheDocument()
    expect(screen.queryByText(/Send .* this link/)).not.toBeInTheDocument()
  })

  it('shows the server\'s reason on the field it belongs to', async () => {
    const api = render()
    api.on('POST operations/cleaners', {
      status: 422,
      body: { message: 'Invalid.', errors: { email: ['Somebody already signs in with that email.'] } },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Add cleaner' }))
    const dialog = screen.getByRole('dialog', { name: 'Add cleaner' })
    await userEvent.type(within(dialog).getByLabelText(/First name/), 'Lia')
    await userEvent.type(within(dialog).getByLabelText(/Email/), 'taken@example.test')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add and get link' }))

    expect(await within(dialog).findByText('Somebody already signs in with that email.')).toBeInTheDocument()
  })

  it('edits only what changed', async () => {
    const api = render()
    api.on('PATCH operations/cleaners/usr_rita', { body: { message: 'Saved.', data: cleaner({ phone: '+351 900 000 002' }) } })

    const rita = await screen.findByRole('article', { name: 'Rita Moss' })
    await userEvent.click(within(rita).getByRole('button', { name: 'Edit' }))
    const dialog = screen.getByRole('dialog', { name: 'Edit Rita Moss' })
    expect(within(dialog).queryByLabelText(/Email/)).not.toBeInTheDocument()

    const phone = within(dialog).getByLabelText('Phone')
    await userEvent.clear(phone)
    await userEvent.type(phone, '+351 900 000 002')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save' }))

    await waitFor(() => expect(api.callsTo('PATCH', 'operations/cleaners/usr_rita')).toHaveLength(1))
    expect(api.callsTo('PATCH', 'operations/cleaners/usr_rita')[0]?.body).toEqual({ phone: '+351 900 000 002' })
  })

  it('switches a cleaner off only after saying what happens to their turnovers', async () => {
    const api = render()
    api.on('POST operations/cleaners/usr_rita/deactivate', {
      body: {
        message: 'Switched off. 2 turnovers went to the next cleaner; 1 has nobody and is unassigned.',
        data: cleaner({ status: 'deactivated' }),
        meta: { moved: 2, unassigned: 1 },
      },
    })

    const rita = await screen.findByRole('article', { name: 'Rita Moss' })
    await userEvent.click(within(rita).getByRole('button', { name: 'Switch off' }))

    const confirm = screen.getByRole('alertdialog', { name: 'Switch Rita Moss off?' })
    expect(within(confirm).getByText(/Their 3 upcoming turnovers go to each property/)).toBeInTheDocument()
    expect(within(confirm).getByRole('button', { name: 'Cancel' })).toHaveFocus()
    expect(api.callsTo('POST', 'operations/cleaners/usr_rita/deactivate')).toHaveLength(0)

    await userEvent.click(within(confirm).getByRole('button', { name: 'Switch off' }))

    await waitFor(() => expect(api.callsTo('POST', 'operations/cleaners/usr_rita/deactivate')).toHaveLength(1))
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument())
  })

  it('makes a new invitation link and shows it to copy', async () => {
    const api = render()
    api.on('POST operations/cleaners/inv_joao/invitation', {
      body: { message: 'New invitation link ready.', data: INVITED, meta: { accept_url: 'https://app.example.test/invitations/fresh-token' } },
    })

    const joao = await screen.findByRole('article', { name: 'Joao Pires' })
    await userEvent.click(within(joao).getByRole('button', { name: 'New invitation link' }))
    await userEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Make a new link' }))

    expect(await screen.findByText('https://app.example.test/invitations/fresh-token')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Copy link' })).toBeInTheDocument()
  })

  it('assigns unassigned turnovers after a confirm, and says how many', async () => {
    const api = render()
    api.on('POST operations/cleaners/assign-unassigned', {
      body: { message: 'Assigned 4 turnovers. 1 still needs a cleaner: set a primary or a backup for its property.', data: { assigned: 4, unassigned: 1 } },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Assign unassigned turnovers' }))
    const confirm = screen.getByRole('alertdialog', { name: 'Assign unassigned turnovers?' })
    await userEvent.click(within(confirm).getByRole('button', { name: 'Assign them' }))

    expect(await screen.findByText(/Assigned 4 turnovers\. 1 still needs a cleaner/)).toBeInTheDocument()
    expect(api.callsTo('POST', 'operations/cleaners/assign-unassigned')).toHaveLength(1)
  })

  it('sets who cleans where per property, from the cleaner options, and saves that row', async () => {
    const api = render()
    api.on('PUT operations/cleaners/assignments/prop_azul', (call) => ({
      body: {
        message: 'Saved.',
        data: {
          ...AZUL,
          primary: { id: 'usr_ana', name: 'Ana Brito', initials: 'AB', active: true },
          backups: [{ id: 'usr_rita', name: 'Rita Moss', initials: 'RM', active: true }],
          cleaner_access_notes: (call.body as { cleaner_access_notes: string }).cleaner_access_notes,
        },
      },
    }))

    const row = await screen.findByRole('region', { name: 'Casa Azul' })
    expect(within(row).getByText(/Night cover · \+351 900 000 009/)).toBeInTheDocument()
    expect(within(row).getByRole('button', { name: 'Save Casa Azul' })).toBeDisabled()

    await userEvent.selectOptions(within(row).getByLabelText('Primary'), 'usr_ana')
    await userEvent.selectOptions(within(row).getByLabelText('Add a backup for Casa Azul'), 'usr_rita')
    await userEvent.type(within(row).getByLabelText('Access notes for cleaners'), 'Key in the blue lockbox.')
    await userEvent.click(within(row).getByRole('button', { name: 'Save Casa Azul' }))

    await waitFor(() => expect(api.callsTo('PUT', 'operations/cleaners/assignments/prop_azul')).toHaveLength(1))
    expect(api.callsTo('PUT', 'operations/cleaners/assignments/prop_azul')[0]?.body).toEqual({
      primary_id: 'usr_ana',
      backup_ids: ['usr_rita'],
      cleaner_access_notes: 'Key in the blue lockbox.',
    })
    expect(api.callsTo('GET', 'operations/cleaners/options').length).toBeGreaterThan(0)
  })

  it('reorders backups with the keyboard-reachable buttons', async () => {
    const api = render()
    api.on('GET operations/cleaners/assignments', {
      body: {
        data: [{
          ...AZUL,
          backups: [
            { id: 'usr_ana', name: 'Ana Brito', initials: 'AB', active: true },
            { id: 'usr_lia', name: 'Lia Sol', initials: 'LS', active: false },
          ],
        }],
      },
    })
    api.on('PUT operations/cleaners/assignments/prop_azul', { body: { message: 'Saved.', data: AZUL } })

    const row = await screen.findByRole('region', { name: 'Casa Azul' })
    expect(within(row).getByText('Lia Sol (switched off)')).toBeInTheDocument()

    await userEvent.click(within(row).getByRole('button', { name: 'Move Lia Sol (switched off) up' }))
    await userEvent.click(within(row).getByRole('button', { name: 'Save Casa Azul' }))

    await waitFor(() => expect(api.callsTo('PUT', 'operations/cleaners/assignments/prop_azul')).toHaveLength(1))
    expect((api.callsTo('PUT', 'operations/cleaners/assignments/prop_azul')[0]?.body as { backup_ids: string[] }).backup_ids).toEqual(['usr_lia', 'usr_ana'])
  })

  it('offers only what this host may do', async () => {
    render(['users.view'], list([cleaner(), INVITED], { create: false, update: false, deactivate: false, assign: false }))

    const rita = await screen.findByRole('article', { name: 'Rita Moss' })
    expect(within(rita).queryByRole('button')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Add cleaner' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Assign unassigned turnovers' })).not.toBeInTheDocument()
    expect(screen.queryByText('Who cleans where')).not.toBeInTheDocument()
  })
})
