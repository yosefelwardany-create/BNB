import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useLocation } from 'react-router-dom'
import type { ScheduleResponse, ScheduleRow, TurnoverDetail } from '@/api/turnoverSchedule'
import { TurnoversPage } from '@/pages/TurnoversPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi, type StubbedResponse } from '@/test/server'

/**
 * The host's turnover schedule: month, week and agenda, the filters, and the
 * drawer with what a host does about a turnover.
 *
 * Invented places and people throughout. Lisbon is on UTC in December, so
 * the times read as written.
 */

const HOST = [
  'tasks.view',
  'tasks.create',
  'tasks.assign',
  'tasks.update',
  'reservations.view',
  'reservations.update',
  'properties.view',
  'users.view',
  'checklists.manage',
]

function row(overrides: Partial<ScheduleRow> = {}): ScheduleRow {
  return {
    id: 'tsk_1',
    reference: 'TSK-0101',
    title: 'Turnover clean',
    day: '2026-12-12',
    timezone: 'Europe/Lisbon',
    property: { id: 'prop_1', name: 'Alfama Loft', timezone: 'Europe/Lisbon', photo_url: null },
    unit: null,
    reservation_id: 'res_1',
    checkout: { date: '2026-12-12', at: '2026-12-12T11:00:00+00:00', late: false },
    next_check_in: { reservation_id: 'res_2', date: '2026-12-12', at: '2026-12-12T15:00:00+00:00', early: false, guest_first_name: 'Theo' },
    window_minutes: 240,
    same_day: true,
    tight: false,
    assignee: { id: 'usr_rita', name: 'Rita Moss', initials: 'RM' },
    team: null,
    vendor: null,
    status: 'assigned',
    state: 'scheduled',
    state_label: 'Scheduled',
    state_colour: 'sky',
    checklist: { done: 11, total: 14 },
    media_count: 3,
    issue_summary: null,
    issue_flagged_at: null,
    timer: {
      scheduled_start: '2026-12-12T11:00:00+00:00',
      scheduled_end: null,
      due_at: '2026-12-12T15:00:00+00:00',
      estimated_minutes: 120,
      started_at: null,
      completed_at: null,
      actual_minutes: null,
    },
    is_reclean: false,
    reclean_of: null,
    reclean: null,
    ...overrides,
  }
}

const UNASSIGNED = row({
  id: 'tsk_2',
  reference: 'TSK-0102',
  day: '2026-12-10',
  property: { id: 'prop_2', name: 'Baixa Flat', timezone: 'Europe/Lisbon', photo_url: null },
  checkout: { date: '2026-12-10', at: '2026-12-10T12:30:00+00:00', late: true },
  next_check_in: { reservation_id: 'res_4', date: '2026-12-10', at: '2026-12-10T14:00:00+00:00', early: true, guest_first_name: null },
  window_minutes: 90,
  tight: true,
  assignee: null,
  status: 'pending',
  state: 'unassigned',
  state_label: 'Unassigned',
  state_colour: 'orange',
  checklist: { done: 0, total: 14 },
  media_count: 0,
})

function schedule(rows: ScheduleRow[] = [row(), UNASSIGNED]): ScheduleResponse {
  return {
    data: rows,
    meta: {
      from: '2026-12-07',
      to: '2026-12-13',
      tight_minutes: 240,
      max_days: 62,
      timezones: ['Europe/Lisbon'],
      counts: {
        total: 2,
        states: {
          unassigned: 1,
          scheduled: 1,
          accepted: 0,
          in_progress: 0,
          ready: 0,
          issue_flagged: 0,
          needs_reclean: 0,
          cancelled: 0,
        },
        quick: { unassigned: 1, same_day: 2, issues: 0 },
      },
      truncated: false,
      polled_at: '2026-12-12T12:00:00+00:00',
    },
  }
}

function detail(overrides: Partial<TurnoverDetail> = {}): { data: TurnoverDetail } {
  return {
    data: {
      ...row(),
      description: null,
      sections: [
        {
          name: 'Kitchen',
          done: 2,
          total: 3,
          items: [
            { id: 'it_1', label: 'Wipe counters', status: 'passed', proof: 'none', notes: null, completed_at: null, media_count: 0 },
            { id: 'it_2', label: 'Empty the dishwasher', status: 'passed', proof: 'photo', notes: null, completed_at: null, media_count: 1 },
            { id: 'it_3', label: 'Restock coffee', status: 'pending', proof: 'video', notes: null, completed_at: null, media_count: 0 },
          ],
        },
      ],
      media: [
        {
          id: 'ph_1',
          media_type: 'image',
          mime_type: 'image/jpeg',
          stage: 'damage',
          caption: 'Cracked mirror',
          checklist_item_id: null,
          checklist_item_label: null,
          uploaded_by: 'Rita Moss',
          created_at: '2026-12-12T11:40:00+00:00',
          duration_seconds: null,
          size_bytes: 1200,
          href: 'task-photos/ph_1',
          url: 'https://files.habitat.test/ph_1.jpg',
          maintenance_ticket: null,
          damage_claim: null,
        },
        {
          id: 'ph_2',
          media_type: 'video',
          mime_type: 'video/mp4',
          stage: 'after',
          caption: 'Walkthrough',
          checklist_item_id: null,
          checklist_item_label: null,
          uploaded_by: 'Rita Moss',
          created_at: '2026-12-12T12:10:00+00:00',
          duration_seconds: 42,
          size_bytes: 900000,
          href: 'task-photos/ph_2',
          url: 'https://files.habitat.test/ph_2.mp4',
          maintenance_ticket: null,
          damage_claim: null,
        },
      ],
      reports: [{ id: 'cm_1', body: 'The hall lamp flickers.', author: 'Rita Moss', created_at: '2026-12-12T11:50:00+00:00' }],
      cleaner_reports: [],
      photo_checks: [],
      supply_flags: [],
      supplies_open: 0,
      resolved_issues: [],
      ready: null,
      blocked_reason: null,
      reservation: { id: 'res_1', confirmation_code: 'HMQ4TEST', is_airbnb: false },
      can: { reassign: true, reclean: false, clear_issue: false, create_ticket: true, create_claim: true, resolve_supplies: true },
      ...overrides,
    },
  }
}

const CLEANERS = {
  data: [
    { id: 'usr_rita', name: 'Rita Moss', initials: 'RM', rank: 'primary', active: true },
    { id: 'usr_omar', name: 'Omar Diaz', initials: 'OD', rank: 'backup', active: true },
    { id: 'usr_gone', name: 'Former Cleaner', initials: 'FC', rank: null, active: false },
  ],
}

const PROPERTIES = page([
  { id: 'prop_1', name: 'Alfama Loft' },
  { id: 'prop_2', name: 'Baixa Flat' },
  { id: 'prop_3', name: 'Chiado Studio' },
])

function Where() {
  const location = useLocation()
  return <output data-testid="where">{`${location.pathname}${location.search}`}</output>
}

function setUp(routes: Parameters<typeof stubApi>[0] = {}, route = '/turnovers') {
  const api = stubApi({
    'GET auth/me': { body: session({ permissions: HOST }) },
    'GET operations/turnovers/schedule': { body: schedule() },
    'GET operations/turnovers/schedule/tsk_1': { body: detail() },
    'GET operations/cleaners/options': { body: CLEANERS },
    'GET properties': { body: PROPERTIES },
    ...routes,
  })
  const view = renderWithProviders(
    <>
      <TurnoversPage />
      <Where />
    </>,
    { route },
  )

  return { api, view }
}

const lastSchedule = (api: ReturnType<typeof stubApi>) => {
  const calls = api.callsTo('GET', 'operations/turnovers/schedule')
  return calls[calls.length - 1]?.query
}

async function openDrawer(name: RegExp = /Alfama Loft, Scheduled, Rita Moss/) {
  await userEvent.click(await screen.findByRole('button', { name }))
  return screen.findByRole('dialog', { name: 'Alfama Loft' })
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2026-12-12T12:00:00Z'))
})

afterEach(() => {
  vi.useRealTimers()
})

describe('The host turnover schedule', () => {
  it("shows this week by default, each turnover on its own day, and says it refreshes on its own", async () => {
    const { api } = setUp()

    // The first test in the file pays for loading the screen; under a busy
    // runner that can take longer than the default second.
    const card = await screen.findByRole('button', { name: /Alfama Loft, Scheduled, Rita Moss, same-day/ }, { timeout: 5_000 })
    expect(within(card).getByText('11:00')).toBeInTheDocument()
    expect(within(card).getByText('15:00')).toBeInTheDocument()
    expect(within(card).getByText('11/14')).toBeInTheDocument()
    expect(within(card).getByText('Same-day')).toBeInTheDocument()

    expect(screen.getByRole('button', { name: /Baixa Flat, Unassigned, nobody assigned, same-day, tight/ })).toBeInTheDocument()
    expect(screen.getByRole('radio', { name: 'Week' })).toHaveAttribute('aria-checked', 'true')
    expect(screen.getByText(/near-real-time, refreshes every 20 s/)).toBeInTheDocument()
    expect(screen.getByText(/Times in Lisbon time/)).toBeInTheDocument()

    const query = lastSchedule(api)
    expect(query?.get('from')).toBe('2026-12-07')
    expect(query?.get('to')).toBe('2026-12-13')
  })

  it('filters by quick look, state and property, and every chip shows its count', async () => {
    const { api } = setUp()
    await screen.findByRole('button', { name: /Alfama Loft, Scheduled/ })

    const quick = screen.getByRole('group', { name: 'Quick filters' })
    expect(within(quick).getByRole('button', { name: /Same-day\s*2/ })).toBeInTheDocument()
    await userEvent.click(within(quick).getByRole('button', { name: /Unassigned/ }))
    await waitFor(() => expect(lastSchedule(api)?.get('only')).toBe('unassigned'))
    expect(within(quick).getByRole('button', { name: /Unassigned/ })).toHaveAttribute('aria-pressed', 'true')

    const states = screen.getByRole('group', { name: 'States' })
    await userEvent.click(within(states).getByRole('button', { name: /Ready\s*0/ }))
    await userEvent.click(within(states).getByRole('button', { name: /Scheduled\s*1/ }))
    await waitFor(() => expect(lastSchedule(api)?.get('states')).toBe('ready,scheduled'))

    await userEvent.click(screen.getByText('All properties'))
    await userEvent.click(screen.getByRole('checkbox', { name: 'Baixa Flat' }))
    await userEvent.click(screen.getByRole('checkbox', { name: 'Chiado Studio' }))
    await waitFor(() => expect(lastSchedule(api)?.get('property_ids')).toBe('prop_2,prop_3'))

    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Cleaner' }), 'usr_omar')
    await waitFor(() => expect(lastSchedule(api)?.get('cleaner_ids')).toBe('usr_omar'))
    // A cleaner who has left is not offered.
    expect(within(screen.getByRole('combobox', { name: 'Cleaner' })).queryByText('Former Cleaner')).toBeNull()

    await userEvent.click(screen.getByRole('button', { name: 'Clear filters' }))
    await waitFor(() => {
      const query = lastSchedule(api)
      expect(query?.get('only')).toBeNull()
      expect(query?.get('states')).toBeNull()
      expect(query?.get('property_ids')).toBeNull()
    })
  })

  it('remembers the chosen view for this person, and draws the month as a grid of chips', async () => {
    const { api, view } = setUp()
    await screen.findByRole('button', { name: /Alfama Loft, Scheduled/ })

    await userEvent.click(screen.getByRole('radio', { name: 'Month' }))
    expect(localStorage.getItem('habitat.turnovers.view.usr_1')).toBe('month')
    await waitFor(() => expect(lastSchedule(api)?.get('from')).toBe('2026-11-30'))
    expect(lastSchedule(api)?.get('to')).toBe('2027-01-03')

    const day = await screen.findByRole('listitem', { name: /12 Dec 2026: 1 turnover/ })
    const chip = within(day).getByRole('button', { name: /Alfama Loft/ })
    expect(within(chip).getByText('RM')).toBeInTheDocument()
    expect(within(chip).getByText('SD')).toBeInTheDocument()

    view.unmount()
    setUp()
    expect(await screen.findByRole('radio', { name: 'Month' })).toHaveAttribute('aria-checked', 'true')
  })

  it('lists each day in the agenda with the window, the flags and the progress', async () => {
    setUp()
    await screen.findByRole('button', { name: /Alfama Loft, Scheduled/ })
    await userEvent.click(screen.getByRole('radio', { name: 'Agenda' }))

    const baixa = await screen.findByRole('button', { name: /Baixa Flat, Unassigned/ })
    expect(within(baixa).getByText('1 h 30 min')).toBeInTheDocument()
    expect(within(baixa).getByText('Tight')).toBeInTheDocument()
    expect(within(baixa).getByText('Late checkout')).toBeInTheDocument()
    expect(within(baixa).getByText('Early check-in')).toBeInTheDocument()
    expect(within(baixa).getByText('Unassigned')).toBeInTheDocument()

    const alfama = screen.getByRole('button', { name: /Alfama Loft, Scheduled/ })
    expect(within(alfama).getByText('4 h')).toBeInTheDocument()
    expect(within(alfama).getByText('11/14')).toBeInTheDocument()
    expect(within(alfama).getByText('3')).toBeInTheDocument()

    // Days in order, each named.
    const days = screen.getAllByRole('heading', { level: 3 }).map((heading) => heading.textContent)
    expect(days[0]).toMatch(/10 Dec 2026/)
    expect(days[1]).toMatch(/12 Dec 2026/)
  })

  it('previews the portal as one of your cleaners or as the sample cleaner', async () => {
    setUp({ 'GET operations/turnovers': { body: { data: [], meta: { date: null, offset: 0, dates: [], timezones: [], sees_all: false, photos_notice: null } } } })
    const picker = await screen.findByRole('combobox', { name: /View as cleaner/ })
    await waitFor(() => expect(within(picker).getByRole('option', { name: 'Omar Diaz' })).toBeInTheDocument())
    expect(within(picker).getByRole('option', { name: /Sample cleaner/ })).toBeInTheDocument()

    await userEvent.selectOptions(picker, 'usr_omar')
    expect(screen.getByTestId('where')).toHaveTextContent('/turnovers?view_as=usr_omar')
  })

  it('opens a turnover in a drawer: rooms, photos, a playable video and the reports', async () => {
    setUp()
    const drawer = await openDrawer()

    expect(await within(drawer).findByText('Kitchen')).toBeInTheDocument()
    expect(within(drawer).getByText('Restock coffee')).toBeInTheDocument()
    expect(within(drawer).getByText('2/3')).toBeInTheDocument()
    expect(within(drawer).getByText('The hall lamp flickers.')).toBeInTheDocument()
    expect(within(drawer).getByText(/Times in Lisbon time/)).toBeInTheDocument()

    const video = drawer.querySelector('video')
    expect(video).not.toBeNull()
    expect(video).toHaveAttribute('controls')
    expect(video).toHaveAttribute('preload', 'metadata')

    await userEvent.click(within(drawer).getByRole('button', { name: 'Open Cracked mirror' }))
    expect(await screen.findByRole('dialog', { name: 'Cracked mirror' })).toBeInTheDocument()
  })

  it('shows what the cleaner reported and the supplies they flagged, and marks a supply restocked', async () => {
    const { api } = setUp({
      'GET operations/turnovers/schedule/tsk_1': {
        body: detail({
          cleaner_reports: [
            {
              id: 'rep_1',
              kind: 'damage',
              kind_label: 'Damage',
              severity: 'moderate',
              summary: 'Cracked bathroom tile',
              details: 'By the shower.',
              by: 'Rita Moss',
              media_ids: ['ph_1'],
              created_at: '2026-12-12T11:45:00+00:00',
            },
          ],
          supply_flags: [
            { id: 'sf_1', item: 'toilet_paper', label: 'Toilet paper', note: null, by: 'Rita Moss', created_at: '2026-12-12T11:30:00+00:00', resolved_at: null },
            { id: 'sf_2', item: 'coffee', label: 'Coffee', note: null, by: 'Rita Moss', created_at: '2026-12-12T11:31:00+00:00', resolved_at: '2026-12-12T11:55:00+00:00' },
          ],
          supplies_open: 1,
        }),
      },
      'POST operations/supply-flags/sf_1/resolve': { body: { data: { id: 'sf_1' } } },
    })

    const drawer = await openDrawer()
    const reports = within(drawer).getByRole('list', { name: 'Sent by the cleaner' })
    expect(reports).toHaveTextContent('Damage')
    expect(reports).toHaveTextContent('Cracked bathroom tile')
    expect(reports).toHaveTextContent('1 photo or video above')

    const supplies = within(drawer).getByRole('region', { name: /Low supplies/ })
    expect(supplies).toHaveTextContent('1 to restock')
    expect(within(supplies).getAllByRole('button', { name: 'Mark restocked' })).toHaveLength(1)
    expect(supplies).toHaveTextContent(/Restocked/)

    await userEvent.click(within(supplies).getByRole('button', { name: 'Mark restocked' }))
    await waitFor(() => expect(api.callsTo('POST', 'operations/supply-flags/sf_1/resolve')).toHaveLength(1))
  })

  it('reassigns in one click, shows it at once, and puts it back when the server refuses', async () => {
    const { api } = setUp()
    let answer: (response: StubbedResponse) => void = () => undefined
    api.on('POST tasks/tsk_1/assign', () => new Promise<StubbedResponse>((resolve) => (answer = resolve)))

    const drawer = await openDrawer()
    await userEvent.click(within(drawer).getByText('Reassign'))
    const omar = await within(drawer).findByRole('button', { name: /Omar Diaz/ })
    expect(within(omar).getByText('Backup')).toBeInTheDocument()
    expect(within(within(drawer).getByRole('button', { name: /Rita Moss/ })).getByText('Primary')).toBeInTheDocument()

    await userEvent.click(omar)
    await waitFor(() => expect(within(drawer).getByRole('button', { name: /Omar Diaz/ })).toHaveAttribute('aria-pressed', 'true'))
    expect(api.callsTo('POST', 'tasks/tsk_1/assign')[0]?.body).toEqual({ assigned_to_id: 'usr_omar' })

    answer({ status: 422, body: { message: 'Omar Diaz does not clean this property.' } })
    await waitFor(() => expect(within(drawer).getByRole('button', { name: /Rita Moss/ })).toHaveAttribute('aria-pressed', 'true'))
    expect(within(drawer).getByRole('button', { name: /Omar Diaz/ })).toHaveAttribute('aria-pressed', 'false')
  })

  it('asks before sending a Ready turnover back for a re-clean, and opens the re-clean', async () => {
    const ready = detail({ state: 'ready', state_label: 'Ready', state_colour: 'emerald', can: { ...detail().data.can, reclean: true } })
    const { api } = setUp({
      'GET operations/turnovers/schedule/tsk_1': { body: ready },
      'POST operations/turnovers/tsk_1/reclean': {
        status: 201,
        body: { data: { ...ready.data, state: 'needs_reclean' }, reclean: row({ id: 'tsk_9', reference: 'TSK-0109', is_reclean: true }), created: true },
      },
      'GET operations/turnovers/schedule/tsk_9': { body: detail({ id: 'tsk_9', reference: 'TSK-0109', is_reclean: true }) },
    })

    const drawer = await openDrawer()
    await userEvent.click(await within(drawer).findByRole('button', { name: /Mark needs re-clean/ }))

    let confirm = await screen.findByRole('alertdialog', { name: 'Send this turnover back for a re-clean?' })
    expect(within(confirm).getByText(/Rita Moss is told/)).toBeInTheDocument()
    await userEvent.click(within(confirm).getByRole('button', { name: 'Cancel' }))
    expect(api.callsTo('POST', 'operations/turnovers/tsk_1/reclean')).toHaveLength(0)

    await userEvent.click(within(drawer).getByRole('button', { name: /Mark needs re-clean/ }))
    confirm = await screen.findByRole('alertdialog', { name: 'Send this turnover back for a re-clean?' })
    await userEvent.type(within(confirm).getByRole('textbox'), 'Hair in the bathroom sink')
    await userEvent.click(within(confirm).getByRole('button', { name: 'Send back' }))

    await waitFor(() => expect(api.callsTo('POST', 'operations/turnovers/tsk_1/reclean')).toHaveLength(1))
    expect(api.callsTo('POST', 'operations/turnovers/tsk_1/reclean')[0]?.body).toEqual({ reason: 'Hair in the bathroom sink' })
    await waitFor(() => expect(screen.getByTestId('where')).toHaveTextContent('task=tsk_9'))
  })

  it('clears a flagged issue after confirming, with a note', async () => {
    const flagged = detail({
      state: 'issue_flagged',
      state_label: 'Issue flagged',
      state_colour: 'rose',
      issue_summary: 'No hot water',
      issue_flagged_at: '2026-12-12T11:30:00+00:00',
      can: { ...detail().data.can, clear_issue: true },
    })
    const { api } = setUp({
      'GET operations/turnovers/schedule/tsk_1': { body: flagged },
      'POST operations/turnovers/tsk_1/clear-issue': { body: { data: row() } },
    })

    const drawer = await openDrawer(/Alfama Loft/)
    expect(await within(drawer).findByText('No hot water')).toBeInTheDocument()
    await userEvent.click(within(drawer).getByRole('button', { name: 'Clear issue' }))

    const confirm = await screen.findByRole('alertdialog', { name: 'Clear this issue?' })
    await userEvent.type(within(confirm).getByRole('textbox'), 'Boiler reset')
    await userEvent.click(within(confirm).getByRole('button', { name: 'Clear issue' }))

    await waitFor(() => expect(api.callsTo('POST', 'operations/turnovers/tsk_1/clear-issue')).toHaveLength(1))
    expect(api.callsTo('POST', 'operations/turnovers/tsk_1/clear-issue')[0]?.body).toEqual({ note: 'Boiler reset' })
  })

  it('turns a photo into a maintenance ticket after confirming, then links to it', async () => {
    const { api } = setUp({
      'POST operations/task-media/ph_1/maintenance-ticket': {
        status: 201,
        body: { data: { ticket: { id: 'tsk_50', reference: 'TSK-0150', title: 'Cracked mirror', kind: 'maintenance' } }, created: true, media_attached: true },
      },
    })

    const drawer = await openDrawer()
    const photos = (await within(drawer).findAllByRole('listitem')).filter((item) => item.classList.contains('th-gallery__item'))
    await userEvent.click(within(photos[0] as HTMLElement).getByRole('button', { name: /Create maintenance ticket/ }))

    const confirm = await screen.findByRole('alertdialog', { name: 'Create a maintenance ticket?' })
    await userEvent.click(within(confirm).getByRole('button', { name: 'Create ticket' }))

    await waitFor(() => expect(api.callsTo('POST', 'operations/task-media/ph_1/maintenance-ticket')).toHaveLength(1))
    expect(await within(drawer).findByRole('link', { name: /Ticket TSK-0150/ })).toHaveAttribute('href', '/operations')
  })

  it('records a damage claim from a video, saying plainly that Airbnb claims are filed on Airbnb', async () => {
    const airbnb = detail({ reservation: { id: 'res_1', confirmation_code: 'HMQ4TEST', is_airbnb: true } })
    const { api } = setUp({
      'GET operations/turnovers/schedule/tsk_1': { body: airbnb },
      'POST operations/task-media/ph_2/damage-claim': {
        status: 201,
        body: {
          data: {
            claim: {
              id: 'clm_1',
              reservation_id: 'res_1',
              kind: 'damage',
              status: 'pending',
              amount: { amount: 0, currency: 'EUR', formatted: '€0.00' },
              is_airbnb: true,
              resolution_center_url: 'https://www.airbnb.com/resolutions',
              confirmation_code: 'HMQ4TEST',
            },
          },
          created: true,
        },
      },
    })

    const drawer = await openDrawer()
    const items = (await within(drawer).findAllByRole('listitem')).filter((item) => item.classList.contains('th-gallery__item'))
    await userEvent.click(within(items[1] as HTMLElement).getByRole('button', { name: /Create damage claim/ }))

    const confirm = await screen.findByRole('alertdialog', { name: 'Record a damage claim?' })
    expect(within(confirm).getByText(/Nothing is charged, and nothing is sent to the guest or the channel/)).toBeInTheDocument()
    expect(within(confirm).getByText(/Habitat cannot file a claim with Airbnb/)).toBeInTheDocument()
    await userEvent.click(within(confirm).getByRole('button', { name: 'Record claim' }))

    await waitFor(() => expect(api.callsTo('POST', 'operations/task-media/ph_2/damage-claim')).toHaveLength(1))
    expect(await within(drawer).findByRole('link', { name: /Damage claim on HMQ4TEST/ })).toHaveAttribute('href', '/reservations?search=HMQ4TEST')
    expect(within(drawer).getByRole('link', { name: /File it with Airbnb/ })).toHaveAttribute('href', 'https://www.airbnb.com/resolutions')
  })

  it('opens the turnover a notification links to, on the day it names', async () => {
    const { api } = setUp({}, '/turnovers?date=2026-12-14&task=tsk_1')

    expect(await screen.findByRole('dialog', { name: 'Alfama Loft' })).toBeInTheDocument()
    await waitFor(() => expect(lastSchedule(api)?.get('from')).toBe('2026-12-14'))
    expect(lastSchedule(api)?.get('to')).toBe('2026-12-20')

    await userEvent.keyboard('{Escape}')
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Alfama Loft' })).toBeNull())
    expect(screen.getByTestId('where')).not.toHaveTextContent('task=')
  })

  it('refuses a range longer than the server answers, without asking', async () => {
    const { api } = setUp()
    await screen.findByRole('button', { name: /Alfama Loft, Scheduled/ })
    await userEvent.click(screen.getByRole('radio', { name: 'Agenda' }))
    const asked = api.callsTo('GET', 'operations/turnovers/schedule').length

    const to = screen.getByLabelText('To')
    await userEvent.clear(to)
    await userEvent.type(to, '2027-03-01')

    expect(await screen.findByText('Choose up to 62 days at a time.')).toBeInTheDocument()
    expect(api.callsTo('GET', 'operations/turnovers/schedule').length).toBe(asked)
  })
})
