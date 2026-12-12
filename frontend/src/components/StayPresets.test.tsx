import { afterEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { ScheduledTemplatesPage } from '@/pages/ScheduledTemplatesPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import type { StayPreset } from '@/api/snippets'

/**
 * The three ready-made stay messages on the scheduled templates screen: each
 * makes a template for the chosen property, switched off. Nothing is
 * switched on or sent from here.
 */
const PRESETS: StayPreset[] = [
  {
    key: 'before_arrival',
    name: '24 hours before arrival',
    description: 'A day before the guest’s arrival time.',
    timing: { anchor: 'check_in', offset_minutes: -1440, time: null, at: null },
    timing_label: '1 day before check-in',
    body: 'Hi {{ guest.first_name }}, the door code is {{ door_code }}.',
  },
  {
    key: 'morning_after_check_in',
    name: 'Morning after check-in',
    description: 'The day after check-in at 10:00.',
    timing: { anchor: 'check_in', offset_minutes: 1440, time: '10:00', at: null },
    timing_label: '1 day after check-in at 10:00',
    body: 'Good morning {{ guest.first_name }}.',
  },
  {
    key: 'checkout_reminder',
    name: 'Checkout reminder',
    description: 'The evening before check-out at 18:00.',
    timing: { anchor: 'check_out', offset_minutes: -1440, time: '18:00', at: null },
    timing_label: '1 day before check-out at 18:00',
    body: 'Check-out tomorrow is by {{ checkout_time }}.',
  },
]

function renderPage(permissions = ['messages.view', 'messages.send', 'templates.manage']) {
  const api = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET scheduled-templates': { body: { data: [], meta: { vocabulary: {}, presets: PRESETS } } },
    'GET properties': {
      body: page([
        { id: 'prp_1', name: 'Lake House' },
        { id: 'prp_2', name: 'City Loft' },
      ]),
    },
    'POST scheduled-templates/from-preset': {
      status: 201,
      body: {
        data: { id: 'tpl_9', name: 'Checkout reminder', activations: [] },
        message: '"Checkout reminder" is ready for City Loft. It is off until you apply it.',
      },
    },
  })

  renderWithProviders(<ScheduledTemplatesPage />)

  return api
}

describe('ready-made stay messages', () => {
  afterEach(() => vi.restoreAllMocks())

  it('shows the three presets as cards with their timing and suggested words', async () => {
    renderPage()

    const section = await screen.findByRole('region', { name: 'Ready-made stay messages' })
    const cards = within(section).getAllByRole('article')
    expect(cards.map((card) => card.getAttribute('aria-label'))).toEqual([
      '24 hours before arrival',
      'Morning after check-in',
      'Checkout reminder',
    ])

    const checkout = within(section).getByRole('article', { name: 'Checkout reminder' })
    expect(within(checkout).getByText('1 day before check-out at 18:00')).toBeInTheDocument()
    expect(within(checkout).getByText('Check-out tomorrow is by {{ checkout_time }}.')).toBeInTheDocument()
    expect(within(section).getByText(/Added switched off/)).toBeInTheDocument()
  })

  it('adds one for a chosen property, switched off, and switches nothing on', async () => {
    const user = userEvent.setup()
    const api = renderPage()

    const card = await screen.findByRole('article', { name: 'Checkout reminder' })
    const add = within(card).getByRole('button', { name: 'Add, switched off' })
    expect(add).toBeDisabled()

    await within(card).findByRole('option', { name: 'City Loft' })
    await user.selectOptions(within(card).getByLabelText('Property for Checkout reminder'), 'prp_2')
    await user.click(add)

    await waitFor(() => expect(api.callsTo('POST', 'scheduled-templates/from-preset')).toHaveLength(1))
    expect(api.callsTo('POST', 'scheduled-templates/from-preset')[0]?.body).toEqual({
      preset: 'checkout_reminder',
      property_id: 'prp_2',
    })
    expect(api.calls.some((call) => call.path.endsWith('/apply') || call.path.endsWith('/activate'))).toBe(false)
  })

  it('is not offered to somebody who may not manage templates', async () => {
    renderPage(['messages.view'])

    await screen.findByRole('heading', { name: 'Scheduled templates' })
    expect(screen.queryByRole('region', { name: 'Ready-made stay messages' })).not.toBeInTheDocument()
  })
})
