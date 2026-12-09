import { afterEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { ScheduledTemplatesPage } from '@/pages/ScheduledTemplatesPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import type { ScheduledTemplate, ScheduledTemplatePreview } from '@/api/scheduling'

/**
 * Templates sent at a point of every stay: off until a person switches one
 * on for a property, after seeing exactly who would get it.
 */
function template(overrides: Partial<ScheduledTemplate> = {}): ScheduledTemplate {
  return {
    id: 'tpl_1',
    name: 'Arrival details',
    body: 'Hi {{ guest.first_name }}, see you tomorrow.',
    property: { id: 'prp_1', name: 'Lake House', timezone: 'America/Toronto' },
    timing: { anchor: 'check_in', offset_minutes: -1440, time: '10:00', at: null },
    timing_label: '1 day before check-in at 10:00',
    activations: [],
    waiting: 0,
    updated_at: '2026-12-09T10:00:00+00:00',
    ...overrides,
  }
}

const PREVIEW: ScheduledTemplatePreview = {
  will_queue: 2,
  skipped: { already_queued: 0, history: 3, time_passed: 1, no_conversation: 0 },
  timing_label: '1 day before check-in at 10:00',
  sample: [
    {
      reservation_id: 'res_1',
      conversation_id: 'con_1',
      guest_first_name: 'Ana',
      property_name: 'Lake House',
      check_in: '2026-12-20',
      check_out: '2026-12-23',
      send_at: '2026-12-19T15:00:00+00:00',
      timezone: 'America/Toronto',
      body: 'Hi Ana, see you tomorrow.',
    },
  ],
}

function renderPage(
  options: { templates?: ScheduledTemplate[]; permissions?: string[]; extra?: Parameters<typeof stubApi>[0] } = {},
) {
  const api = stubApi({
    'GET auth/me': {
      body: session({ permissions: options.permissions ?? ['messages.view', 'messages.send', 'templates.manage'] }),
    },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET scheduled-templates': {
      body: { data: options.templates ?? [template()], meta: { vocabulary: { Guest: { 'guest.first_name': 'First name' } } } },
    },
    'GET properties': {
      body: page([
        { id: 'prp_1', name: 'Lake House' },
        { id: 'prp_2', name: 'City Loft' },
      ]),
    },
    ...options.extra,
  })

  renderWithProviders(<ScheduledTemplatesPage />)

  return api
}

describe('scheduled templates', () => {
  afterEach(() => vi.restoreAllMocks())

  it('says a template is off everywhere until somebody switches it on', async () => {
    renderPage()

    const card = await screen.findByRole('article', { name: 'Arrival details' })

    expect(within(card).getByText(/1 day before check-in at 10:00/)).toBeInTheDocument()
    expect(within(card).getByText(/Off everywhere/)).toBeInTheDocument()
  })

  it('shows where it is on, since when and who switched it on', async () => {
    renderPage({
      templates: [
        template({
          activations: [
            {
              property: { id: 'prp_1', name: 'Lake House' },
              activated_by: { id: 'usr_1', name: 'Ana Ferreira' },
              activated_at: '2026-12-09T10:00:00+00:00',
            },
          ],
          waiting: 4,
        }),
      ],
    })

    const on = await screen.findByLabelText('Switched on for')

    expect(within(on).getByText('Lake House')).toBeInTheDocument()
    expect(within(on).getByText(/by Ana Ferreira/)).toBeInTheDocument()
    expect(screen.getByText('4 messages waiting to go.')).toBeInTheDocument()
  })

  it('previews who would get it, and switches it on only after a confirmation', async () => {
    const api = renderPage({
      extra: {
        'POST scheduled-templates/tpl_1/preview': { body: { data: PREVIEW } },
        'POST scheduled-templates/tpl_1/activate': {
          body: { data: { queued: 2 }, message: 'Switched on for 2 properties; 2 messages queued.' },
        },
      },
    })
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Apply to…' }))
    const dialog = await screen.findByRole('dialog', { name: 'Apply to properties' })

    // Written for Lake House, so that is chosen to start with; add the other.
    await user.click(await within(dialog).findByRole('checkbox', { name: 'City Loft' }))
    await user.click(within(dialog).getByRole('button', { name: 'Preview who would get it' }))

    const preview = await within(dialog).findByRole('region', { name: 'Preview' })
    expect(api.callsTo('POST', 'scheduled-templates/tpl_1/preview')[0]?.body).toEqual({ property_ids: ['prp_1', 'prp_2'] })
    expect(within(preview).getByText('2 guests')).toBeInTheDocument()
    expect(within(preview).getByText(/3 skipped: conversation is from before go-live/)).toBeInTheDocument()
    expect(within(preview).getByText('Hi Ana, see you tomorrow.')).toBeInTheDocument()

    const switchOn = within(preview).getByRole('button', { name: 'Switch on for 2 properties' })
    expect(switchOn).toBeDisabled()
    expect(api.callsTo('POST', 'scheduled-templates/tpl_1/activate')).toHaveLength(0)

    await user.click(within(preview).getByRole('checkbox', { name: /I have checked/ }))
    await user.click(switchOn)

    await waitFor(() => expect(api.callsTo('POST', 'scheduled-templates/tpl_1/activate')).toHaveLength(1))
    expect(api.callsTo('POST', 'scheduled-templates/tpl_1/activate')[0]?.body).toEqual({
      property_ids: ['prp_1', 'prp_2'],
      confirm: true,
    })
  })

  it('does not offer to switch one on to somebody who may not send messages', async () => {
    renderPage({
      permissions: ['messages.view', 'templates.manage'],
      extra: { 'POST scheduled-templates/tpl_1/preview': { body: { data: PREVIEW } } },
    })
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Apply to…' }))
    const dialog = await screen.findByRole('dialog', { name: 'Apply to properties' })
    await user.click(within(dialog).getByRole('button', { name: 'Preview who would get it' }))

    await within(dialog).findByRole('region', { name: 'Preview' })
    expect(within(dialog).queryByRole('button', { name: /Switch on/ })).not.toBeInTheDocument()
    expect(within(dialog).getByText(/your login may not send messages/)).toBeInTheDocument()
  })

  it('writes a new one with its timing rule', async () => {
    const api = renderPage({
      templates: [],
      extra: { 'POST scheduled-templates': { status: 201, body: { data: template() } } },
    })
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'New scheduled template' }))
    const dialog = await screen.findByRole('dialog', { name: 'New scheduled template' })

    await user.type(within(dialog).getByLabelText('Name'), 'Check-out reminder')
    await user.selectOptions(await within(dialog).findByLabelText('Written for'), 'prp_1')
    await user.selectOptions(within(dialog).getByLabelText('Counted from'), 'check_out')
    fireEvent.change(within(dialog).getByLabelText('Time of day'), { target: { value: '18:00' } })
    await user.click(within(dialog).getByRole('button', { name: 'Save' }))

    await waitFor(() => expect(api.callsTo('POST', 'scheduled-templates')).toHaveLength(1))
    expect(api.callsTo('POST', 'scheduled-templates')[0]?.body).toEqual({
      name: 'Check-out reminder',
      body: 'Hi {{ guest.first_name }}, ',
      property_id: 'prp_1',
      timing: { anchor: 'check_out', offset_minutes: -1440, time: '18:00', at: null },
    })
  })

  it('switches off for a property after asking', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const api = renderPage({
      templates: [
        template({
          activations: [
            {
              property: { id: 'prp_1', name: 'Lake House' },
              activated_by: { id: 'usr_1', name: 'Ana Ferreira' },
              activated_at: '2026-12-09T10:00:00+00:00',
            },
          ],
        }),
      ],
      extra: {
        'POST scheduled-templates/tpl_1/deactivate': {
          body: { data: { cancelled: 1 }, message: 'Switched off; 1 waiting message cancelled.' },
        },
      },
    })
    const user = userEvent.setup()

    await user.click(await screen.findByRole('button', { name: 'Switch off for Lake House' }))

    await waitFor(() => expect(api.callsTo('POST', 'scheduled-templates/tpl_1/deactivate')).toHaveLength(1))
    expect(api.callsTo('POST', 'scheduled-templates/tpl_1/deactivate')[0]?.body).toEqual({ property_id: 'prp_1' })
  })
})
