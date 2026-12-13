import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { MarkReadyResponse, Turnover, TurnoversResponse } from '@/api/turnovers'
import { TodayTurnovers } from '@/pages/turnovers/TodayTurnovers'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * Today's turnovers, as a cleaner holds it: a phone, one column, and a
 * button that will not say "ready" without a photo.
 *
 * Round 9 gave cleaners their own portal at /turnovers (see
 * pages/turnovers/CleanerPortal.test.tsx); this screen is the host's Today
 * tab now, and the same screen still serves somebody who sees only their own
 * cleans. So it is rendered directly here, with the same cleaner's
 * permissions as before.
 *
 * Invented places and people throughout.
 */

const CLEANER = ['tasks.view_own', 'tasks.update', 'tasks.complete', 'calendar.view', 'properties.view', 'units.view']

function turnover(overrides: Partial<Turnover> = {}): Turnover {
  return {
    id: 'res_out_1',
    date: '2026-12-12',
    timezone: 'Europe/Lisbon',
    property: { id: 'prop_1', name: 'Alfama Loft', photo_url: null },
    unit: null,
    departure: {
      reservation_id: 'res_out_1',
      guest_first_name: 'Noor',
      guests: 2,
      at: '2026-12-12T13:00:00+00:00',
      late_checkout: true,
      checked_out: false,
    },
    next_arrival: {
      reservation_id: 'res_in_1',
      guest_first_name: 'Theo',
      guests: 3,
      nights: 4,
      date: '2026-12-12',
      at: '2026-12-12T14:00:00+00:00',
      same_day: true,
      early_check_in: true,
    },
    window: {
      from: '2026-12-12T13:00:00+00:00',
      until: '2026-12-12T14:00:00+00:00',
      minutes: 60,
      estimated_minutes: 120,
      too_short: true,
    },
    changes: [
      {
        reservation_id: 'res_in_1',
        which: 'arrival',
        summary: 'Extended by 1 night',
        changed_at: '2026-12-12T09:14:00+00:00',
        today: true,
      },
    ],
    notes: [
      { kind: 'pets', which: 'arrival', label: 'Pets', text: 'Arriving with 1 pet' },
      { kind: 'note', which: 'arrival', label: 'Guest request', text: 'Please leave a cot in the bedroom.' },
    ],
    task: {
      id: 'tsk_1',
      reference: 'TSK-0101',
      kind: 'cleaning',
      status: 'assigned',
      status_label: 'Assigned',
      status_colour: 'sky',
      assignee: { id: 'usr_1', name: 'Rita Moss' },
      team: null,
      estimated_minutes: 120,
      scheduled_start: '2026-12-12T13:00:00+00:00',
      due_at: '2026-12-12T14:00:00+00:00',
      checklist: { total: 0, done: 0 },
      checklist_items: [],
      photos: 0,
      ready: null,
      can_mark_ready: true,
      cannot_mark_ready_reason: null,
    },
    ...overrides,
  }
}

function listOf(cards: Turnover[], meta: Partial<TurnoversResponse['meta']> = {}): TurnoversResponse {
  return {
    data: cards,
    meta: {
      date: null,
      offset: 0,
      dates: ['2026-12-12'],
      timezones: ['Europe/Lisbon'],
      sees_all: false,
      photos_notice: null,
      ...meta,
    },
  }
}

const READY: MarkReadyResponse = {
  data: {
    id: 'tsk_1',
    reference: 'TSK-0101',
    status: 'completed',
    status_label: 'Completed',
    status_colour: 'emerald',
    completed_at: '2026-12-12T13:40:00+00:00',
    ready: { at: '2026-12-12T13:40:00+00:00', by_id: 'usr_1', by_name: 'Rita Moss', photos: 1, note: null },
  },
  already_ready: false,
}

function photo(name = 'bedroom.jpg') {
  return new File(['not really a jpeg'], name, { type: 'image/jpeg' })
}

const phone = { width: window.innerWidth, height: window.innerHeight }

beforeEach(() => {
  // An iPhone held upright.
  Object.defineProperty(window, 'innerWidth', { configurable: true, value: 390 })
  Object.defineProperty(window, 'innerHeight', { configurable: true, value: 844 })
  window.dispatchEvent(new Event('resize'))
})

afterEach(() => {
  Object.defineProperty(window, 'innerWidth', { configurable: true, value: phone.width })
  Object.defineProperty(window, 'innerHeight', { configurable: true, value: phone.height })
})

function setUp(routes: Parameters<typeof stubApi>[0] = {}, cards = [turnover()]) {
  return stubApi({
    'GET auth/me': { body: session({ permissions: CLEANER }) },
    'GET operations/turnovers': { body: listOf(cards) },
    ...routes,
  })
}

describe("Today's turnovers", () => {
  it('draws a card per turnover on a phone, with every heads-up a cleaner needs', async () => {
    setUp()
    renderWithProviders(<TodayTurnovers />, { route: '/turnovers' })

    const cards = await screen.findAllByTestId('turnover-card')
    expect(cards).toHaveLength(1)
    expect(window.innerWidth).toBe(390)

    const first = cards[0]!
    const card = within(first)
    expect(screen.getByRole('heading', { level: 1, name: "Today's turnovers" })).toBeInTheDocument()
    expect(card.getByRole('heading', { name: 'Alfama Loft' })).toBeInTheDocument()
    expect(card.getByText('Late checkout until 13:00')).toBeInTheDocument()
    expect(card.getByText('Same-day check-in')).toBeInTheDocument()
    expect(card.getByText('Early check-in from 14:00')).toBeInTheDocument()
    expect(card.getByText('Noor · 2 guests')).toBeInTheDocument()
    expect(card.getByText(/Theo · 3 guests · 4 nights/)).toBeInTheDocument()
    expect(card.getByText('Extended by 1 night')).toBeInTheDocument()
    expect(card.getByText(/changed today 09:14/)).toBeInTheDocument()
    expect(card.getByText('Arriving with 1 pet')).toBeInTheDocument()
    expect(card.getByText(/1 h to turn it · the clean takes about 2 h/)).toBeInTheDocument()
    expect(first.querySelector('.turnover__window--tight')).not.toBeNull()
    expect(card.getByRole('button', { name: 'Mark unit ready' })).toBeInTheDocument()
    // Which zone the times are in is said once, for the one zone shown.
    expect(screen.getByText(/times in Lisbon time/)).toBeInTheDocument()
  })

  it('switches between yesterday, today and tomorrow', async () => {
    const api = setUp()
    renderWithProviders(<TodayTurnovers />, { route: '/turnovers' })

    await screen.findAllByTestId('turnover-card')
    expect(api.callsTo('GET', 'operations/turnovers')[0]?.query.get('offset')).toBe('0')

    await userEvent.click(screen.getByRole('radio', { name: 'Tomorrow' }))
    await screen.findByRole('heading', { level: 1, name: "Tomorrow's turnovers" })
    await waitFor(() => expect(api.callsTo('GET', 'operations/turnovers').at(-1)?.query.get('offset')).toBe('1'))
    expect(screen.getByRole('radio', { name: 'Tomorrow' })).toHaveAttribute('aria-checked', 'true')

    await userEvent.click(screen.getByRole('radio', { name: 'Yesterday' }))
    await waitFor(() => expect(api.callsTo('GET', 'operations/turnovers').at(-1)?.query.get('offset')).toBe('-1'))
  })

  it('opens a named date from a notification and draws out the clean it is about', async () => {
    const api = setUp()
    renderWithProviders(<TodayTurnovers />, { route: '/turnovers?date=2026-12-12&task=tsk_1' })

    const [card] = await screen.findAllByTestId('turnover-card')
    expect(card).toBeDefined()
    expect(card).toHaveClass('turnover--highlight')
    expect(api.callsTo('GET', 'operations/turnovers')[0]?.query.get('date')).toBe('2026-12-12')
    expect(screen.queryByRole('radiogroup')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Back to today' })).toBeInTheDocument()
  })

  it('says plainly when nothing has been given to this cleaner', async () => {
    setUp({}, [])
    renderWithProviders(<TodayTurnovers />, { route: '/turnovers' })

    expect(await screen.findByText('No clean on this day has been given to you.')).toBeInTheDocument()
  })

  it('will not confirm "ready" until there is a photo', async () => {
    const api = setUp({ 'POST operations/turnovers/tsk_1/ready': { body: READY } })
    renderWithProviders(<TodayTurnovers />, { route: '/turnovers' })

    await userEvent.click(await screen.findByRole('button', { name: 'Mark unit ready' }))
    const sheet = await screen.findByRole('dialog', { name: 'Mark unit ready' })
    const confirm = within(sheet).getByRole('button', { name: /Confirm: unit ready/ })

    expect(confirm).toBeDisabled()
    expect(within(sheet).getByText('Add at least one photo of the finished unit to confirm.')).toBeInTheDocument()

    const camera = within(sheet).getByLabelText('Take photos')
    expect(camera).toHaveAttribute('accept', 'image/*')
    expect(camera).toHaveAttribute('capture', 'environment')
    expect(camera).toHaveAttribute('multiple')

    await userEvent.upload(camera, [photo('bedroom.jpg'), photo('kitchen.jpg')])

    expect(await within(sheet).findByRole('button', { name: 'Remove photo 2' })).toBeInTheDocument()
    expect(confirm).toBeEnabled()

    await userEvent.type(within(sheet).getByLabelText(/Note for the team/), 'Low on towels')
    await userEvent.click(confirm)

    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Mark unit ready' })).not.toBeInTheDocument())
    expect(api.callsTo('POST', 'operations/turnovers/tsk_1/ready')).toHaveLength(1)
  })

  it('keeps the photos when the upload fails, and offers Retry', async () => {
    let attempts = 0
    const api = setUp({
      'POST operations/turnovers/tsk_1/ready': () => {
        attempts += 1
        // The first try dies in a basement with no signal.
        return attempts === 1 ? Promise.reject(new TypeError('Failed to fetch')) : { body: READY }
      },
    })
    renderWithProviders(<TodayTurnovers />, { route: '/turnovers' })

    await userEvent.click(await screen.findByRole('button', { name: 'Mark unit ready' }))
    const sheet = await screen.findByRole('dialog', { name: 'Mark unit ready' })
    await userEvent.upload(within(sheet).getByLabelText('Take photos'), photo())
    await userEvent.type(within(sheet).getByLabelText(/Note for the team/), 'Spare key on the hook')
    await userEvent.click(within(sheet).getByRole('button', { name: /Confirm: unit ready/ }))

    expect(await within(sheet).findByRole('alert')).toHaveTextContent('The upload did not go through')
    expect(within(sheet).getByText(/Your photos and note are kept here/)).toBeInTheDocument()
    expect(within(sheet).getByRole('button', { name: 'Remove photo 1' })).toBeInTheDocument()
    expect(within(sheet).getByLabelText(/Note for the team/)).toHaveValue('Spare key on the hook')

    const retry = within(sheet).getByRole('button', { name: /Retry/ })
    expect(retry).toBeEnabled()
    await userEvent.click(retry)

    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Mark unit ready' })).not.toBeInTheDocument())
    expect(api.callsTo('POST', 'operations/turnovers/tsk_1/ready')).toHaveLength(2)
  })

  it('keeps the photos when the sheet is closed and opened again', async () => {
    setUp()
    renderWithProviders(<TodayTurnovers />, { route: '/turnovers' })

    await userEvent.click(await screen.findByRole('button', { name: 'Mark unit ready' }))
    let sheet = await screen.findByRole('dialog', { name: 'Mark unit ready' })
    await userEvent.upload(within(sheet).getByLabelText('Take photos'), photo())
    await userEvent.click(within(sheet).getByRole('button', { name: 'Close' }))

    await userEvent.click(screen.getByRole('button', { name: 'Mark unit ready' }))
    sheet = await screen.findByRole('dialog', { name: 'Mark unit ready' })
    expect(within(sheet).getByRole('button', { name: 'Remove photo 1' })).toBeInTheDocument()
  })

  it('shows the reason, and keeps the photos, when the server refuses', async () => {
    setUp({
      'POST operations/turnovers/tsk_1/ready': {
        status: 422,
        body: {
          message: 'Tick the checklist before marking the unit ready.',
          reason: 'checklist',
          blockers: ['Strip the beds', 'Restock coffee'],
        },
      },
    })
    renderWithProviders(<TodayTurnovers />, { route: '/turnovers' })

    await userEvent.click(await screen.findByRole('button', { name: 'Mark unit ready' }))
    const sheet = await screen.findByRole('dialog', { name: 'Mark unit ready' })
    await userEvent.upload(within(sheet).getByLabelText('Take photos'), photo())
    await userEvent.click(within(sheet).getByRole('button', { name: /Confirm: unit ready/ }))

    const alert = await within(sheet).findByRole('alert')
    expect(alert).toHaveTextContent('Tick the checklist before marking the unit ready.')
    expect(alert).toHaveTextContent('Restock coffee')
    expect(within(sheet).getByRole('button', { name: 'Remove photo 1' })).toBeInTheDocument()
  })

  it('asks for every open checklist item, and a photo where one is needed', async () => {
    const card = turnover()
    const task = card.task!
    setUp({}, [
      turnover({
        task: {
          ...task,
          checklist: { total: 2, done: 0 },
          checklist_items: [
            { id: 'itm_1', label: 'Strip the beds', section: null, status: 'pending', requires_photo: false },
            { id: 'itm_2', label: 'Photo of the kitchen', section: null, status: 'pending', requires_photo: true },
          ],
        },
      }),
    ])
    renderWithProviders(<TodayTurnovers />, { route: '/turnovers' })

    await userEvent.click(await screen.findByRole('button', { name: 'Mark unit ready' }))
    const sheet = await screen.findByRole('dialog', { name: 'Mark unit ready' })
    const confirm = within(sheet).getByRole('button', { name: /Confirm: unit ready/ })

    await userEvent.upload(within(sheet).getByLabelText('Take photos'), photo())
    expect(confirm).toBeDisabled()
    expect(within(sheet).getByText('Tick every checklist item to confirm (2 left).')).toBeInTheDocument()

    await userEvent.click(within(sheet).getByRole('checkbox', { name: 'Strip the beds' }))
    expect(confirm).toBeDisabled()

    await userEvent.upload(within(sheet).getByLabelText('Photo for Photo of the kitchen'), photo('kitchen.jpg'))
    await waitFor(() => expect(confirm).toBeEnabled())
  })

  it('shows a ready unit as ready, with no button to press again', async () => {
    const card = turnover()
    setUp({}, [
      turnover({
        task: {
          ...card.task!,
          status: 'completed',
          status_label: 'Completed',
          status_colour: 'emerald',
          can_mark_ready: false,
          ready: { at: '2026-12-12T13:40:00+00:00', by_id: 'usr_1', by_name: 'Rita Moss', photos: 2, note: null },
        },
      }),
    ])
    renderWithProviders(<TodayTurnovers />, { route: '/turnovers' })

    expect(await screen.findByText(/Ready at 13:40 by Rita Moss · 2 photos/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Mark unit ready' })).not.toBeInTheDocument()
  })
})
