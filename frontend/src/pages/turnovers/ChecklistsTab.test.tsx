import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { ChecklistTemplate, StarterRoom } from '@/api/checklists'
import { ChecklistsTab } from '@/pages/turnovers/ChecklistsTab'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'

/**
 * The checklist builder: rooms, steps, proof, order, and copying or applying
 * a checklist, each confirmed first. Invented places throughout.
 */

const MANAGER = ['tasks.view', 'tasks.create', 'tasks.assign', 'checklists.manage', 'properties.view', 'users.view']

const STARTERS: StarterRoom[] = [
  { section: 'Kitchen', items: [{ label: 'Wipe counters', proof: 'none' }, { label: 'Empty the dishwasher', proof: 'photo' }] },
  { section: 'Bathroom', items: [{ label: 'Scrub the shower', proof: 'photo' }] },
  { section: 'Staging / Final check', items: [{ label: 'Walk-through video', proof: 'video' }] },
]

function template(overrides: Partial<ChecklistTemplate> = {}): ChecklistTemplate {
  return {
    id: 'tpl_general',
    name: 'Turnover clean',
    kind: 'cleaning',
    description: null,
    property_id: null,
    items: [
      { section: 'Kitchen', label: 'Wipe counters', proof: 'none', requires_photo: false },
      { section: 'Kitchen', label: 'Empty the dishwasher', proof: 'photo', requires_photo: true },
      { section: 'Bathroom', label: 'Scrub the shower', proof: 'photo', requires_photo: true },
    ],
    items_count: 3,
    is_default: true,
    is_active: true,
    created_at: '2026-12-01T10:00:00+00:00',
    ...overrides,
  }
}

const PROPERTIES = page([
  { id: 'prop_1', name: 'Alfama Loft' },
  { id: 'prop_2', name: 'Baixa Flat' },
  { id: 'prop_3', name: 'Chiado Studio' },
])

function setUp(templates: ChecklistTemplate[], routes: Parameters<typeof stubApi>[0] = {}) {
  const api = stubApi({
    'GET auth/me': { body: session({ permissions: MANAGER }) },
    'GET checklist-templates': { body: page(templates) },
    'GET checklist-templates/starters': { body: { data: STARTERS } },
    'GET properties': { body: PROPERTIES },
    ...routes,
  })
  renderWithProviders(<ChecklistsTab />, { route: '/turnovers/checklists' })

  return api
}

/** Choose a listing once the list has arrived. */
async function choose(propertyId: string, name: RegExp) {
  await screen.findByRole('option', { name })
  await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Checklist for' }), propertyId)
}

const stepLabels = () => screen.getAllByPlaceholderText('What to do').map((input) => (input as HTMLInputElement).value)

describe('Checklists', () => {
  it('builds a checklist room by room, with the proof each step asks for, and saves it', async () => {
    const api = setUp([], {
      'POST checklist-templates': { status: 201, body: { data: template() } },
    })

    expect(await screen.findByText('No rooms yet')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Try it as a cleaner/ })).toHaveAttribute('href', '/turnovers?view_as=sample')

    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Add a room' }), 'Kitchen')
    expect(stepLabels()).toEqual(['Wipe counters', 'Empty the dishwasher'])

    // A room of your own, with a step typed in.
    await userEvent.type(screen.getByRole('textbox', { name: 'Name of a new room' }), 'Terrace')
    await userEvent.click(screen.getByRole('button', { name: /Add room/ }))
    await userEvent.type(screen.getByRole('textbox', { name: 'Step 1 in Terrace' }), 'Sweep the terrace')
    await userEvent.click(within(screen.getByRole('radiogroup', { name: 'Proof for Sweep the terrace' })).getByRole('radio', { name: 'Photo or video' }))

    await userEvent.click(within(screen.getByRole('radiogroup', { name: 'Proof for Wipe counters' })).getByRole('radio', { name: 'Video' }))
    await userEvent.click(screen.getByRole('button', { name: 'Delete Empty the dishwasher' }))

    await userEvent.click(screen.getByRole('button', { name: 'Save checklist' }))

    await waitFor(() => expect(api.callsTo('POST', 'checklist-templates')).toHaveLength(1))
    expect(api.callsTo('POST', 'checklist-templates')[0]?.body).toEqual({
      name: 'Turnover clean',
      property_id: null,
      kind: 'cleaning',
      items: [
        { section: 'Kitchen', label: 'Wipe counters', proof: 'video' },
        { section: 'Terrace', label: 'Sweep the terrace', proof: 'any' },
      ],
    })
  })

  it('will not save a step with no words', async () => {
    setUp([])
    await userEvent.type(await screen.findByRole('textbox', { name: 'Name of a new room' }), 'Terrace')
    await userEvent.click(screen.getByRole('button', { name: /Add room/ }))

    expect(screen.getByText('Every step needs a few words.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Save checklist' })).toBeDisabled()
  })

  it("edits a listing's own checklist and moves steps and rooms with the keyboard", async () => {
    const own = template({ id: 'tpl_alfama', name: 'Alfama Loft cleaning checklist', property_id: 'prop_1', is_default: false })
    const api = setUp([template(), own], {
      'PATCH checklist-templates/tpl_alfama': { body: { data: own } },
    })

    await choose('prop_1', /Alfama Loft/)
    expect(await screen.findByDisplayValue('Wipe counters')).toBeInTheDocument()

    const down = screen.getByRole('button', { name: 'Move Wipe counters down' })
    down.focus()
    await userEvent.keyboard('{Enter}')
    expect(stepLabels()).toEqual(['Empty the dishwasher', 'Wipe counters', 'Scrub the shower'])
    expect(screen.getByRole('button', { name: 'Move Wipe counters up' })).toBeEnabled()

    await userEvent.click(screen.getByRole('button', { name: 'Move Bathroom up' }))
    expect(stepLabels()).toEqual(['Scrub the shower', 'Empty the dishwasher', 'Wipe counters'])

    // Copying and applying wait until the change is saved.
    expect(screen.getByRole('button', { name: /Duplicate to listings/ })).toBeDisabled()
    expect(screen.getByText('Unsaved changes. Save before copying or applying.')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Save checklist' }))
    await waitFor(() => expect(api.callsTo('PATCH', 'checklist-templates/tpl_alfama')).toHaveLength(1))
    expect(api.callsTo('PATCH', 'checklist-templates/tpl_alfama')[0]?.body).toEqual({
      name: 'Alfama Loft cleaning checklist',
      items: [
        { section: 'Bathroom', label: 'Scrub the shower', proof: 'photo' },
        { section: 'Kitchen', label: 'Empty the dishwasher', proof: 'photo' },
        { section: 'Kitchen', label: 'Wipe counters', proof: 'none' },
      ],
    })
  })

  it('starts a listing without its own from the general checklist, and saving makes it its own', async () => {
    const api = setUp([template()], {
      'POST checklist-templates': { status: 201, body: { data: template({ id: 'tpl_baixa', property_id: 'prop_2' }) } },
    })

    await choose('prop_2', /Baixa Flat/)
    expect(screen.getByText(/Baixa Flat uses the general checklist/)).toBeInTheDocument()
    expect(stepLabels()).toEqual(['Wipe counters', 'Empty the dishwasher', 'Scrub the shower'])

    await userEvent.click(screen.getByRole('button', { name: 'Save checklist' }))
    await waitFor(() => expect(api.callsTo('POST', 'checklist-templates')).toHaveLength(1))
    expect(api.callsTo('POST', 'checklist-templates')[0]?.body).toMatchObject({
      name: 'Baixa Flat cleaning checklist',
      property_id: 'prop_2',
      kind: 'cleaning',
    })
  })

  it('copies to other listings only after showing what will be replaced and what created', async () => {
    const own = template({ id: 'tpl_alfama', name: 'Alfama Loft cleaning checklist', property_id: 'prop_1', is_default: false })
    const plan = {
      replaced: [{ property_id: 'prop_2', property_name: 'Baixa Flat', template_id: 'tpl_baixa' }],
      created: [{ property_id: 'prop_3', property_name: 'Chiado Studio', template_id: null }],
      skipped: [],
    }
    const api = setUp([template(), own], {
      'POST checklist-templates/tpl_alfama/duplicate': { body: { data: plan } },
    })

    await choose('prop_1', /Alfama Loft/)
    await userEvent.click(await screen.findByRole('button', { name: /Duplicate to listings/ }))

    const dialog = await screen.findByRole('dialog', { name: 'Duplicate to listings' })
    // The listing being copied from is not offered.
    expect(within(dialog).queryByRole('checkbox', { name: 'Alfama Loft' })).toBeNull()
    await userEvent.click(within(dialog).getByRole('button', { name: 'Choose all' }))
    await userEvent.click(within(dialog).getByRole('button', { name: 'Review 2 listings' }))

    expect(await within(dialog).findByText('Replaces the checklist at')).toBeInTheDocument()
    expect(within(dialog).getByText('Baixa Flat')).toBeInTheDocument()
    expect(within(dialog).getByText('Creates a checklist at')).toBeInTheDocument()
    expect(within(dialog).getByText('Chiado Studio')).toBeInTheDocument()
    expect(api.callsTo('POST', 'checklist-templates/tpl_alfama/duplicate')[0]?.body).toEqual({ property_ids: ['prop_2', 'prop_3'], dry_run: true })

    await userEvent.click(within(dialog).getByRole('button', { name: 'Copy to 2 listings' }))
    await waitFor(() => expect(api.callsTo('POST', 'checklist-templates/tpl_alfama/duplicate')).toHaveLength(2))
    expect(api.callsTo('POST', 'checklist-templates/tpl_alfama/duplicate')[1]?.body).toEqual({ property_ids: ['prop_2', 'prop_3'], dry_run: false })
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Duplicate to listings' })).toBeNull())
  })

  it('applies to upcoming turnovers after confirming how many will change', async () => {
    const api = setUp([template()], {
      'GET checklist-templates/tpl_general/upcoming': { body: { data: { count: 3 } } },
      'POST checklist-templates/tpl_general/apply': { body: { data: { updated: 3 } } },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Apply to upcoming turnovers' }))
    const confirm = await screen.findByRole('alertdialog', { name: 'Apply to upcoming turnovers?' })
    expect(within(confirm).getByText(/3 upcoming cleans at listings that use the general checklist/)).toBeInTheDocument()
    expect(within(confirm).getByText(/Work in progress and finished cleans are never touched/)).toBeInTheDocument()

    await userEvent.click(within(confirm).getByRole('button', { name: 'Update 3 cleans' }))
    await waitFor(() => expect(api.callsTo('POST', 'checklist-templates/tpl_general/apply')).toHaveLength(1))
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull())
  })

  it('says so when no upcoming clean would change, and offers nothing to press', async () => {
    const api = setUp([template()], {
      'GET checklist-templates/tpl_general/upcoming': { body: { data: { count: 0 } } },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Apply to upcoming turnovers' }))
    const confirm = await screen.findByRole('alertdialog', { name: 'Apply to upcoming turnovers?' })
    expect(within(confirm).getByText('There is no upcoming clean this checklist would change.')).toBeInTheDocument()
    expect(within(confirm).getByRole('button', { name: 'Nothing to update' })).toBeDisabled()
    expect(api.callsTo('POST', 'checklist-templates/tpl_general/apply')).toHaveLength(0)
  })
})
