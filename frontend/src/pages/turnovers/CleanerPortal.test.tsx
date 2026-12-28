import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type {
  CleanerChecklistItem,
  CleanerMedia,
  CleanerTurnover,
  CleanerTurnoverDetail,
  PortalMeta,
} from '@/api/cleaner'
import { Link } from 'react-router-dom'
import { TurnoversPage } from '@/pages/TurnoversPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi, type StubbedCall } from '@/test/server'

/**
 * The cleaner portal, as a cleaner holds it: a phone, their own turnovers,
 * every tap saved, and a host who can look through their eyes without
 * changing a thing.
 *
 * Invented places and people throughout; no money, no contact details.
 */

const CLEANER = ['tasks.view_own', 'tasks.update', 'tasks.complete', 'calendar.view', 'properties.view', 'units.view']
const HOST = ['tasks.view', 'tasks.assign', 'tasks.update', 'tasks.complete', 'properties.view']

const LIMITS = { image_max_mb: 12, video_max_mb: 100, video_max_seconds: 600 }

function meta(overrides: Partial<PortalMeta> = {}): PortalMeta {
  return {
    today: '2026-12-12',
    timezone: 'Europe/Lisbon',
    cleaner: { id: 'usr_rita', name: 'Rita Moss', first_name: 'Rita' },
    preview: null,
    supplies: [
      { key: 'toilet_paper', label: 'Toilet paper' },
      { key: 'towels', label: 'Towels' },
      { key: 'other', label: 'Other' },
    ],
    limits: LIMITS,
    photos_notice: null,
    from: '2026-12-11',
    to: '2026-12-26',
    ...overrides,
  }
}

function card(overrides: Partial<CleanerTurnover> = {}): CleanerTurnover {
  return {
    id: 'tsk_1',
    reference: 'CLE-00001',
    kind: 'cleaning',
    date: '2026-12-12',
    timezone: 'Europe/Lisbon',
    is_today: true,
    property: {
      id: 'prop_1',
      name: 'Alfama Loft',
      address: '12 Rua Inventada, 1100-000 Lisbon, PT',
      map_url: 'https://www.google.com/maps/search/?api=1&query=12%20Rua%20Inventada',
    },
    unit: null,
    access: {
      notes: 'Lockbox left of the blue door.',
      codes: [{ label: 'Front door', code: '480913', valid_from: null, valid_until: '2026-12-12T15:00:00+00:00' }],
    },
    checkout: { at: '2026-12-12T11:00:00+00:00', late: false, guest_first_name: 'Noor', guests: 2 },
    next_check_in: {
      at: '2026-12-12T14:00:00+00:00',
      date: '2026-12-12',
      early: true,
      same_day: true,
      guest_first_name: 'Theo',
      guests: 3,
      nights: 4,
    },
    window: { from: '2026-12-12T11:00:00+00:00', until: '2026-12-12T14:00:00+00:00', minutes: 180, estimated_minutes: 240, tight: true },
    prep_notes: [{ kind: 'extra_bed', which: 'arrival', label: 'Extra bed', text: 'Extra bed requested' }],
    state: 'scheduled',
    state_label: 'Scheduled',
    state_colour: 'sky',
    timer: { started_at: null, completed_at: null, elapsed_minutes: null, estimated_minutes: 240 },
    checklist: { done: 11, total: 14 },
    counts: { media: 0, open_supply_flags: 0, reports: 0 },
    issue: null,
    ready: null,
    actions: { accept: true, start: true, mark_ready: false },
    ...overrides,
  }
}

function item(overrides: Partial<CleanerChecklistItem> = {}): CleanerChecklistItem {
  return {
    id: 'itm_beds',
    label: 'Strip the beds',
    section: 'Bedroom',
    status: 'pending',
    note: null,
    proof: null,
    proof_met: true,
    media: [],
    ...overrides,
  }
}

function media(overrides: Partial<CleanerMedia> = {}): CleanerMedia {
  return {
    id: 'med_1',
    type: 'image',
    stage: 'after',
    checklist_item_id: null,
    report_id: null,
    supply_flag_id: null,
    caption: null,
    mime_type: 'image/jpeg',
    size_bytes: 1200,
    duration_seconds: null,
    url: 'https://files.example.test/after.jpg?signature=x',
    poster_url: null,
    created_at: '2026-12-12T12:00:00+00:00',
    mine: true,
    can_delete: true,
    ...overrides,
  }
}

function detail(overrides: Partial<CleanerTurnoverDetail> = {}, items: CleanerChecklistItem[] = [item()]): CleanerTurnoverDetail {
  const base = card()
  const sections = [...new Set(items.map((each) => each.section ?? 'Checklist'))].map((name) => ({
    name,
    items: items.filter((each) => (each.section ?? 'Checklist') === name),
  }))

  return {
    ...base,
    checklist: {
      done: items.filter((each) => each.status !== 'pending').length,
      total: items.length,
      sections,
    },
    media: [],
    supply_flags: [],
    reports: [],
    blockers: [],
    photo_check: null,
    limits: LIMITS,
    ...overrides,
  }
}

type Moving = Partial<Pick<CleanerTurnover, 'state' | 'state_label' | 'state_colour' | 'timer' | 'actions'>>

const IN_PROGRESS: Moving = {
  state: 'in_progress',
  state_label: 'In progress',
  state_colour: 'amber',
  timer: { started_at: '2026-12-12T11:05:00+00:00', completed_at: null, elapsed_minutes: 30, estimated_minutes: 240 },
  actions: { accept: false, start: false, mark_ready: true },
}

function setUp(
  routes: Parameters<typeof stubApi>[0] = {},
  {
    cards = [card()],
    open = detail(),
    permissions = CLEANER,
    portalMeta = meta(),
  }: { cards?: CleanerTurnover[]; open?: CleanerTurnoverDetail; permissions?: string[]; portalMeta?: PortalMeta } = {},
) {
  return stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET cleaner/turnovers': { body: { data: cards, meta: portalMeta } },
    [`GET cleaner/turnovers/${open.id}`]: { body: { data: open, meta: portalMeta } },
    ...routes,
  })
}

function file(name: string, type: string, megabytes = 0.1) {
  const made = new File(['not really media'], name, { type })
  Object.defineProperty(made, 'size', { value: Math.round(megabytes * 1024 * 1024) })
  return made
}

/** The form a multipart request carried, from the stubbed fetch. */
function formOf(method: string, path: string): FormData | null {
  const calls = vi.mocked(globalThis.fetch).mock.calls
  for (let index = calls.length - 1; index >= 0; index--) {
    const [input, init] = calls[index]!
    const url = new URL(input instanceof Request ? input.url : input.toString())
    if ((init?.method ?? 'GET').toUpperCase() === method && url.pathname.endsWith(`/api/v1/${path}`)) {
      return init?.body instanceof FormData ? init.body : null
    }
  }
  return null
}

async function openTurnover(name = /Alfama Loft/) {
  const [first] = await screen.findAllByTestId('cleaner-card')
  await userEvent.click(within(first!).getByRole('button', { name }))
  return screen.findByRole('dialog', { name: /Alfama Loft/ })
}

const phone = { width: window.innerWidth, height: window.innerHeight }

beforeEach(() => {
  // A phone held upright.
  Object.defineProperty(window, 'innerWidth', { configurable: true, value: 390 })
  Object.defineProperty(window, 'innerHeight', { configurable: true, value: 844 })
})

afterEach(() => {
  Object.defineProperty(window, 'innerWidth', { configurable: true, value: phone.width })
  Object.defineProperty(window, 'innerHeight', { configurable: true, value: phone.height })
  vi.useRealTimers()
})

describe('The cleaner portal', () => {
  it('greets a cleaner at /turnovers with today’s cards: badges, state and progress', async () => {
    const api = setUp({}, { cards: [card(), card({ id: 'tsk_2', date: '2026-12-13', property: { ...card().property, name: 'Graça Studio' } })] })
    renderWithProviders(<TurnoversPage />, { route: '/turnovers' })

    expect(await screen.findByRole('heading', { level: 1, name: /Good (morning|afternoon|evening), Rita/ })).toBeInTheDocument()
    expect(screen.getByText(/times in Lisbon time/)).toBeInTheDocument()
    expect(screen.getByRole('status')).toHaveTextContent('Saved')

    const cards = await screen.findAllByTestId('cleaner-card')
    // Today shows today; tomorrow waits in the schedule.
    expect(cards).toHaveLength(1)
    const first = within(cards[0]!)
    expect(first.getByText('Alfama Loft')).toBeInTheDocument()
    expect(first.getByText('Same-day')).toBeInTheDocument()
    expect(first.getByText('Tight: 180 min')).toBeInTheDocument()
    expect(first.getByText('Early check-in')).toBeInTheDocument()
    expect(first.getByText('Scheduled')).toBeInTheDocument()
    expect(first.getByText('11/14')).toBeInTheDocument()
    expect(first.getByLabelText('Checklist 11 of 14 done')).toBeInTheDocument()

    // The portal reads only the cleaner's own endpoints.
    expect(api.callsTo('GET', 'cleaner/turnovers')).toHaveLength(1)
    expect(api.callsTo('GET', 'cleaner/turnovers')[0]?.query.get('view_as')).toBeNull()
    expect(api.calls.some((call) => call.path.startsWith('operations/'))).toBe(false)
  })

  it('lists the next fourteen days by day, and a month by tapping a day', async () => {
    const api = setUp(
      {},
      {
        cards: [
          card(),
          card({ id: 'tsk_2', date: '2026-12-13', property: { ...card().property, name: 'Graça Studio' } }),
          card({ id: 'tsk_3', date: '2026-12-20', property: { ...card().property, name: 'Belém House' } }),
        ],
      },
    )
    renderWithProviders(<TurnoversPage />, { route: '/turnovers' })
    await screen.findAllByTestId('cleaner-card')

    await userEvent.click(screen.getByRole('radio', { name: 'Schedule' }))
    expect(screen.getByRole('heading', { name: /^Today · / })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: /^Tomorrow · / })).toBeInTheDocument()
    expect(screen.getAllByTestId('cleaner-card')).toHaveLength(3)

    api.on('GET cleaner/turnovers', (call) => ({
      body: {
        data: call.query.get('from') === '2026-12-01' ? [card({ id: 'tsk_3', date: '2026-12-20', property: { ...card().property, name: 'Belém House' } })] : [card()],
        meta: meta(),
      },
    }))

    await userEvent.click(screen.getByRole('radio', { name: 'Calendar' }))
    const twentieth = await screen.findByRole('button', { name: /: 1 turnover$/ })
    await waitFor(() => {
      const month = api.callsTo('GET', 'cleaner/turnovers').at(-1)
      expect(month?.query.get('from')).toBe('2026-12-01')
      expect(month?.query.get('to')).toBe('2026-12-31')
    })

    expect(screen.getByText('Nothing on this day.')).toBeInTheDocument()
    await userEvent.click(twentieth)
    expect(within(screen.getByTestId('cleaner-card')).getByText('Belém House')).toBeInTheDocument()
  })

  it('opens the turnover a notice links to, even when the portal is already on screen', async () => {
    setUp({ 'GET cleaner/turnovers/tsk_1': { body: { data: detail(), meta: meta() } } })
    renderWithProviders(
      <>
        <TurnoversPage />
        <Link to="/turnovers?task=tsk_1">From a notice</Link>
      </>,
      { route: '/turnovers' },
    )

    await screen.findByRole('heading', { level: 1 })
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()

    // A tapped notification changes the address, not the page.
    await userEvent.click(screen.getByRole('link', { name: 'From a notice' }))

    expect(await screen.findByRole('dialog')).toBeInTheDocument()

    // Closed, the same notice opens it again.
    await userEvent.click(within(screen.getByRole('dialog')).getAllByRole('button', { name: /close|back/i })[0]!)
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    await userEvent.click(screen.getByRole('link', { name: 'From a notice' }))
    expect(await screen.findByRole('dialog')).toBeInTheDocument()
  })

  it('opens a turnover with the way in, the times, and Accept then Start', async () => {
    let state: Moving = {}
    const api = setUp({
      'GET cleaner/turnovers/tsk_1': () => ({ body: { data: detail(state), meta: meta() } }),
      'POST cleaner/turnovers/tsk_1/accept': () => {
        state = { state: 'accepted', state_label: 'Accepted', actions: { accept: false, start: true, mark_ready: false } }
        return { body: { data: card(state), already: false } }
      },
      'POST cleaner/turnovers/tsk_1/start': () => {
        state = IN_PROGRESS
        return { body: { data: card(state), already: false } }
      },
    })
    renderWithProviders(<TurnoversPage />, { route: '/turnovers' })

    const sheet = await openTurnover()
    const view = within(sheet)
    expect(await view.findByText('12 Rua Inventada, 1100-000 Lisbon, PT')).toBeInTheDocument()
    expect(view.getByRole('link', { name: /Open in Maps/ })).toHaveAttribute('href', card().property.map_url)
    expect(view.getByText('Lockbox left of the blue door.')).toBeInTheDocument()
    expect(view.getByText('Extra bed requested')).toBeInTheDocument()
    expect(view.getByText(/Theo, 3 guests · 4 nights/)).toBeInTheDocument()

    // The code stays hidden until it is asked for.
    expect(view.queryByText('480913')).not.toBeInTheDocument()
    await userEvent.click(view.getByRole('button', { name: 'Tap to reveal the code' }))
    expect(view.getByText('480913')).toBeInTheDocument()

    // Nothing to tick before the timer runs.
    expect(view.getByRole('checkbox', { name: 'Strip the beds' })).toBeDisabled()
    expect(view.getByText('Tap Start before ticking the checklist: it starts the timer.')).toBeInTheDocument()

    await userEvent.click(view.getByRole('button', { name: /Accept/ }))
    await waitFor(() => expect(api.callsTo('POST', 'cleaner/turnovers/tsk_1/accept')).toHaveLength(1))
    expect(await view.findByText('Accepted')).toBeInTheDocument()

    await userEvent.click(view.getByRole('button', { name: /Start/ }))
    await waitFor(() => expect(api.callsTo('POST', 'cleaner/turnovers/tsk_1/start')).toHaveLength(1))
    expect(await view.findByLabelText('Time on this clean')).toHaveTextContent(/Started/)
    expect(view.getByRole('checkbox', { name: 'Strip the beds' })).toBeEnabled()
  })
})

describe('The checklist', () => {
  it('saves each tap at once and says so', async () => {
    let release: (() => void) | null = null
    const api = setUp(
      {
        'PATCH cleaner/turnovers/tsk_1/checklist/itm_beds': (call: StubbedCall) =>
          new Promise((resolve) => {
            release = () =>
              resolve({
                body: { data: item({ status: (call.body as { status: 'passed' }).status }), checklist: { done: 1, total: 1 } },
              })
          }),
      },
      { open: detail(IN_PROGRESS) },
    )
    renderWithProviders(<TurnoversPage />, { route: '/turnovers' })

    const sheet = await openTurnover()
    const box = await within(sheet).findByRole('checkbox', { name: 'Strip the beds' })
    await userEvent.click(box)

    // Shown ticked at once, while it saves.
    expect(box).toHaveAttribute('aria-checked', 'true')
    await waitFor(() => expect(screen.getAllByRole('status').some((node) => node.textContent?.includes('Saving…'))).toBe(true))
    expect(api.callsTo('PATCH', 'cleaner/turnovers/tsk_1/checklist/itm_beds')[0]?.body).toEqual({ status: 'passed', note: null })

    await act(async () => {
      release?.()
      await Promise.resolve()
    })
    await waitFor(() => expect(screen.getAllByRole('status').some((node) => node.textContent?.includes('Saved'))).toBe(true))
    expect(box).toHaveAttribute('aria-checked', 'true')
    expect(within(sheet).getByText('1/1 done')).toBeInTheDocument()
  })

  it('keeps a tap made offline and sends it when the phone is back', async () => {
    let online = false
    const api = setUp(
      {
        'PATCH cleaner/turnovers/tsk_1/checklist/itm_beds': () =>
          online
            ? { body: { data: item({ status: 'passed' }), checklist: { done: 1, total: 1 } } }
            : Promise.reject(new TypeError('Failed to fetch')),
      },
      { open: detail(IN_PROGRESS) },
    )
    renderWithProviders(<TurnoversPage />, { route: '/turnovers' })

    const sheet = await openTurnover()
    const box = await within(sheet).findByRole('checkbox', { name: 'Strip the beds' })
    await userEvent.click(box)

    await waitFor(() => expect(screen.getByText('Offline — will retry')).toBeInTheDocument())
    expect(box).toHaveAttribute('aria-checked', 'true')

    online = true
    await act(async () => {
      window.dispatchEvent(new Event('online'))
      await Promise.resolve()
    })

    await waitFor(() => expect(screen.queryByText('Offline — will retry')).not.toBeInTheDocument())
    expect(api.callsTo('PATCH', 'cleaner/turnovers/tsk_1/checklist/itm_beds')).toHaveLength(2)
    expect(box).toHaveAttribute('aria-checked', 'true')
  })

  it('will not tick an item that needs proof until the proof is there', async () => {
    const kitchen = item({ id: 'itm_kitchen', label: 'Photo of the kitchen', section: 'Kitchen', proof: 'photo', proof_met: false })
    const api = setUp(
      {
        'POST cleaner/turnovers/tsk_1/media': { status: 201, body: { data: media({ checklist_item_id: 'itm_kitchen' }), checklist: { done: 0, total: 1 } } },
      },
      { open: detail(IN_PROGRESS, [kitchen]) },
    )
    renderWithProviders(<TurnoversPage />, { route: '/turnovers' })

    const sheet = await openTurnover()
    const view = within(sheet)
    expect(await view.findByText('Needs a photo before it can be ticked')).toBeInTheDocument()

    await userEvent.click(view.getByRole('checkbox', { name: 'Photo of the kitchen' }))
    expect(view.getByRole('alert')).toHaveTextContent('Add a photo to "Photo of the kitchen" before ticking it.')
    expect(view.getByRole('checkbox', { name: 'Photo of the kitchen' })).toHaveAttribute('aria-checked', 'false')
    expect(api.callsTo('PATCH', 'cleaner/turnovers/tsk_1/checklist/itm_kitchen')).toHaveLength(0)

    // The camera for this item takes photos only.
    const camera = view.getByLabelText('Take a photo for Photo of the kitchen')
    expect(camera).toHaveAttribute('accept', 'image/*')
    expect(camera).toHaveAttribute('capture', 'environment')

    api.on('GET cleaner/turnovers/tsk_1', {
      body: { data: detail(IN_PROGRESS, [{ ...kitchen, proof_met: true, media: [media({ checklist_item_id: 'itm_kitchen' })] }]), meta: meta() },
    })
    await userEvent.upload(camera, file('kitchen.jpg', 'image/jpeg'))

    await waitFor(() => expect(api.callsTo('POST', 'cleaner/turnovers/tsk_1/media')).toHaveLength(1))
    const form = formOf('POST', 'cleaner/turnovers/tsk_1/media')
    expect(form?.get('stage')).toBe('after')
    expect(form?.get('checklist_item_id')).toBe('itm_kitchen')
    expect(typeof form?.get('client_key')).toBe('string')
    expect(await view.findByText('Proof added: a photo')).toBeInTheDocument()
  })

  it('puts an item back, with the server’s reason, when it says no', async () => {
    setUp(
      {
        'PATCH cleaner/turnovers/tsk_1/checklist/itm_beds': {
          status: 409,
          body: { message: 'This clean is finished: its checklist can no longer change.' },
        },
      },
      { open: detail(IN_PROGRESS) },
    )
    renderWithProviders(<TurnoversPage />, { route: '/turnovers' })

    const sheet = await openTurnover()
    const box = await within(sheet).findByRole('checkbox', { name: 'Strip the beds' })
    await userEvent.click(box)

    expect(await within(sheet).findByRole('alert')).toHaveTextContent('This clean is finished: its checklist can no longer change.')
    expect(box).toHaveAttribute('aria-checked', 'false')
  })
})

describe('Photos and videos', () => {
  it('names what it cannot take before anything is sent', async () => {
    const walkthrough = item({ id: 'itm_walk', label: 'Walkthrough video', section: 'Final check', proof: 'video', proof_met: false })
    const any = item({ id: 'itm_bath', label: 'Bathroom', section: 'Bathroom', proof: 'any', proof_met: false })
    const api = setUp({}, { open: detail(IN_PROGRESS, [walkthrough, any]) })
    renderWithProviders(<TurnoversPage />, { route: '/turnovers' })
    const user = userEvent.setup({ applyAccept: false })

    const sheet = await openTurnover()
    const view = within(sheet)
    const forBath = await view.findByLabelText('Choose a photo or video for Bathroom')

    await user.upload(forBath, file('notes.pdf', 'application/pdf'))
    expect(await view.findByText('Only photos (JPEG, PNG, WebP, HEIC) and videos (MP4, MOV, WebM) can be added.')).toBeInTheDocument()

    await user.upload(forBath, file('huge.jpg', 'image/jpeg', 13))
    expect(await view.findByText('A photo can be at most 12 MB.')).toBeInTheDocument()

    await user.upload(forBath, file('long.mov', 'video/quicktime', 140))
    expect(await view.findByText(/A video can be at most 100 MB/)).toBeInTheDocument()

    const forWalk = view.getByLabelText('Choose a video for Walkthrough video')
    expect(forWalk).toHaveAttribute('accept', 'video/mp4,video/quicktime,video/webm')
    await user.upload(forWalk, file('room.jpg', 'image/jpeg'))
    expect(await view.findByText('Choose a video here, not a photo.')).toBeInTheDocument()

    expect(api.callsTo('POST', 'cleaner/turnovers/tsk_1/media')).toHaveLength(0)
  })

  it('shows a video with its first frame only, and removes own media after asking', async () => {
    const video = media({ id: 'med_v', type: 'video', mime_type: 'video/mp4', duration_seconds: 95, poster_url: 'https://files.example.test/poster.jpg' })
    const api = setUp(
      { 'DELETE cleaner/turnovers/tsk_1/media/med_v': { body: { deleted: true } } },
      { open: detail({ ...IN_PROGRESS, media: [video] }) },
    )
    renderWithProviders(<TurnoversPage />, { route: '/turnovers' })

    const sheet = await openTurnover()
    const player = await within(sheet).findByLabelText('Video · After')
    expect(player.tagName).toBe('VIDEO')
    expect(player).toHaveAttribute('preload', 'metadata')
    expect(player).toHaveAttribute('poster', 'https://files.example.test/poster.jpg')
    expect(within(sheet).getByText('1:35')).toBeInTheDocument()

    await userEvent.click(within(sheet).getByRole('button', { name: 'Remove video · after' }))
    const confirm = within(sheet).getByRole('group', { name: 'Remove this video?' })
    await userEvent.click(within(confirm).getByRole('button', { name: 'Remove' }))
    await waitFor(() => expect(api.callsTo('DELETE', 'cleaner/turnovers/tsk_1/media/med_v')).toHaveLength(1))
  })

  it('marks the unit ready with a video as the proof', async () => {
    const api = setUp(
      {
        'POST cleaner/turnovers/tsk_1/media': { status: 201, body: { data: media({ type: 'video', stage: 'ready' }), checklist: { done: 1, total: 1 } } },
        'POST cleaner/turnovers/tsk_1/ready': {
          body: {
            data: card({ state: 'ready', state_label: 'Ready', ready: { at: '2026-12-12T13:40:00+00:00', by_name: 'Rita Moss', photos: 0, videos: 1, note: null } }),
            already_ready: false,
          },
        },
      },
      { open: detail(IN_PROGRESS, [item({ status: 'passed' })]) },
    )
    renderWithProviders(<TurnoversPage />, { route: '/turnovers' })

    const sheet = await openTurnover()
    await userEvent.click(await within(sheet).findByRole('button', { name: /Mark unit ready/ }))
    const ready = await screen.findByRole('dialog', { name: 'Mark unit ready' })
    const confirm = within(ready).getByRole('button', { name: /Confirm: unit ready/ })
    expect(within(ready).getByText('Add at least one photo or video of the finished unit to confirm.')).toBeInTheDocument()
    expect(confirm).toBeDisabled()

    const camera = within(ready).getByLabelText('Take a photo or video')
    expect(camera.getAttribute('accept')).toContain('video/mp4')
    await userEvent.upload(camera, file('walkthrough.mp4', 'video/mp4', 20))
    expect(await within(ready).findByRole('button', { name: 'Remove video 1' })).toBeInTheDocument()
    expect(confirm).toBeEnabled()

    await userEvent.click(confirm)
    await waitFor(() => expect(api.callsTo('POST', 'cleaner/turnovers/tsk_1/ready')).toHaveLength(1))
    const upload = api.callsTo('POST', 'cleaner/turnovers/tsk_1/media')
    expect(upload).toHaveLength(1)
    expect(formOf('POST', 'cleaner/turnovers/tsk_1/media')?.get('stage')).toBe('ready')
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Mark unit ready' })).not.toBeInTheDocument())
  })

  it('counts photos already taken as proof for "ready"', async () => {
    setUp({}, { open: detail({ ...IN_PROGRESS, media: [media()] }, [item({ status: 'passed' })]) })
    renderWithProviders(<TurnoversPage />, { route: '/turnovers' })

    const sheet = await openTurnover()
    await userEvent.click(await within(sheet).findByRole('button', { name: /Mark unit ready/ }))
    const ready = await screen.findByRole('dialog', { name: 'Mark unit ready' })
    expect(within(ready).getByText(/1 already taken during the clean counts/)).toBeInTheDocument()
    expect(within(ready).getByRole('button', { name: /Confirm: unit ready/ })).toBeEnabled()
  })
})

describe('Supplies and reports', () => {
  it('flags a low supply with one tap and takes a mistaken one back', async () => {
    const flag = { id: 'flg_1', item: 'toilet_paper', label: 'Toilet paper', note: null, flagged_at: '2026-12-12T12:00:00+00:00', resolved_at: null, mine: true, media: [] }
    const api = setUp(
      {
        'POST cleaner/turnovers/tsk_1/supplies': { status: 201, body: { data: flag, already: false } },
        'DELETE cleaner/turnovers/tsk_1/supplies/flg_1': { body: { data: { ...flag, resolved_at: '2026-12-12T12:01:00+00:00' } } },
      },
      { open: detail(IN_PROGRESS) },
    )
    renderWithProviders(<TurnoversPage />, { route: '/turnovers' })

    const sheet = await openTurnover()
    const chip = await within(sheet).findByRole('button', { name: 'Toilet paper' })
    expect(chip).toHaveAttribute('aria-pressed', 'false')

    api.on('GET cleaner/turnovers/tsk_1', { body: { data: detail({ ...IN_PROGRESS, supply_flags: [flag] }), meta: meta() } })
    await userEvent.click(chip)
    await waitFor(() => expect(api.callsTo('POST', 'cleaner/turnovers/tsk_1/supplies')).toHaveLength(1))
    expect(formOf('POST', 'cleaner/turnovers/tsk_1/supplies')?.get('item')).toBe('toilet_paper')
    await waitFor(() => expect(within(sheet).getByRole('button', { name: 'Toilet paper' })).toHaveAttribute('aria-pressed', 'true'))

    await userEvent.click(within(sheet).getByRole('button', { name: 'Toilet paper' }))
    await waitFor(() => expect(api.callsTo('DELETE', 'cleaner/turnovers/tsk_1/supplies/flg_1')).toHaveLength(1))

    // "Other" asks what it is.
    await userEvent.click(within(sheet).getByRole('button', { name: 'Other' }))
    await userEvent.type(within(sheet).getByLabelText('What is running low?'), 'Light bulbs')
    await userEvent.click(within(sheet).getByRole('button', { name: 'Flag it' }))
    await waitFor(() => expect(formOf('POST', 'cleaner/turnovers/tsk_1/supplies')?.get('note')).toBe('Light bulbs'))
  })

  it('reports damage with a photo, once however often it is retried', async () => {
    let attempts = 0
    const api = setUp(
      {
        'POST cleaner/turnovers/tsk_1/reports': () => {
          attempts += 1
          return attempts === 1
            ? Promise.reject(new TypeError('Failed to fetch'))
            : {
                status: 201,
                body: {
                  data: { id: 'rep_1', kind: 'damage', kind_label: 'Damage', severity: 'major', summary: 'Cracked mirror', details: null, created_at: null, mine: true, media: [] },
                  already: false,
                },
              }
        },
      },
      { open: detail(IN_PROGRESS) },
    )
    renderWithProviders(<TurnoversPage />, { route: '/turnovers' })

    const sheet = await openTurnover()
    await userEvent.click(await within(sheet).findByRole('button', { name: 'Report damage' }))
    const report = await screen.findByRole('dialog', { name: 'Report' })
    const view = within(report)
    expect(view.getByRole('radio', { name: 'Damage' })).toHaveAttribute('aria-checked', 'true')

    const send = view.getByRole('button', { name: /Send report/ })
    expect(send).toBeDisabled()
    await userEvent.type(view.getByLabelText('In a line'), 'Cracked mirror')
    await userEvent.selectOptions(view.getByLabelText('How bad'), 'major')
    await userEvent.upload(view.getByLabelText('Choose a photo or video from the gallery'), file('mirror.jpg', 'image/jpeg'))
    expect(await view.findByText(/Photo: mirror.jpg/)).toBeInTheDocument()

    await userEvent.click(send)
    expect(await view.findByRole('alert')).toHaveTextContent('check the signal')
    const firstKey = formOf('POST', 'cleaner/turnovers/tsk_1/reports')?.get('client_key')

    await userEvent.click(view.getByRole('button', { name: /Send again/ }))
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Report' })).not.toBeInTheDocument())

    const form = formOf('POST', 'cleaner/turnovers/tsk_1/reports')
    expect(form?.get('kind')).toBe('damage')
    expect(form?.get('severity')).toBe('major')
    expect(form?.get('summary')).toBe('Cracked mirror')
    expect(form?.getAll('media[]')).toHaveLength(1)
    // The retry is the same report.
    expect(form?.get('client_key')).toBe(firstKey)
    expect(api.callsTo('POST', 'cleaner/turnovers/tsk_1/reports')).toHaveLength(2)
  })
})

describe('Viewing as a cleaner', () => {
  it('shows a host exactly the cleaner’s view, with every change switched off', async () => {
    const api = setUp(
      {},
      {
        permissions: HOST,
        open: detail(IN_PROGRESS),
        cards: [card(IN_PROGRESS)],
        portalMeta: meta({ preview: { kind: 'cleaner', name: 'Rita Moss' } }),
      },
    )
    renderWithProviders(<TurnoversPage />, { route: '/turnovers?view_as=usr_rita' })

    const banner = await screen.findByRole('region', { name: 'Cleaner view preview' })
    await waitFor(() => expect(within(banner).getByText('Viewing as Rita Moss')).toBeInTheDocument())
    expect(within(banner).getByRole('link', { name: 'Exit cleaner view' })).toHaveAttribute('href', '/turnovers')
    expect(screen.getByRole('heading', { level: 1, name: /, Rita$/ })).toBeInTheDocument()
    // (The application waits for the session before drawing a page; this
    // test renders the page directly, so look at the reads made since.)
    expect(api.callsTo('GET', 'cleaner/turnovers').at(-1)?.query.get('view_as')).toBe('usr_rita')

    const sheet = await openTurnover()
    const view = within(sheet)
    expect(api.callsTo('GET', 'cleaner/turnovers/tsk_1')[0]?.query.get('view_as')).toBe('usr_rita')
    expect(await view.findByRole('checkbox', { name: 'Strip the beds' })).toBeDisabled()
    expect(view.getByRole('button', { name: /Mark unit ready/ })).toBeDisabled()
    expect(view.getByRole('button', { name: 'Toilet paper' })).toBeDisabled()
    expect(view.getByRole('button', { name: 'Report damage' })).toBeDisabled()
    expect(view.queryByLabelText('Choose a photo or video from the gallery')).not.toBeInTheDocument()
    expect(view.getAllByText('Preview only: nothing is changed while viewing as a cleaner.').length).toBeGreaterThan(0)

    await userEvent.click(view.getByRole('checkbox', { name: 'Strip the beds' }))
    expect(api.calls.filter((call) => call.method !== 'GET')).toHaveLength(0)
  })

  it('lets a host tick the sample day’s checklist on screen, saving nothing', async () => {
    const sampleItems = [
      item({ id: 'sample-1-item-1', label: 'Empty the dishwasher', section: 'Kitchen' }),
      item({ id: 'sample-1-item-2', label: 'Photo of the finished kitchen', section: 'Kitchen', proof: 'photo', proof_met: false }),
    ]
    const sampleCard = card({ ...IN_PROGRESS, id: 'sample-1', property: { ...card().property, name: 'Alfama Loft (sample)' } })
    const api = setUp(
      {},
      {
        permissions: HOST,
        cards: [sampleCard],
        open: { ...detail(IN_PROGRESS, sampleItems), id: 'sample-1', property: sampleCard.property },
        portalMeta: meta({ preview: { kind: 'sample', name: 'a sample cleaner' }, cleaner: { id: null, name: 'Sample cleaner', first_name: 'Sam' } }),
      },
    )
    renderWithProviders(<TurnoversPage />, { route: '/turnovers?view_as=sample' })

    expect(await screen.findByText('Viewing as a sample cleaner')).toBeInTheDocument()
    const sheet = await openTurnover(/Alfama Loft \(sample\)/)
    const box = await within(sheet).findByRole('checkbox', { name: 'Empty the dishwasher' })
    expect(within(sheet).getByText('Sample day: ticks stay on this screen and are not saved.')).toBeInTheDocument()

    await userEvent.click(box)
    expect(box).toHaveAttribute('aria-checked', 'true')
    expect(within(sheet).getByText('1/2 done')).toBeInTheDocument()

    // Proof is asked for in the sample too.
    await userEvent.click(within(sheet).getByRole('checkbox', { name: 'Photo of the finished kitchen' }))
    expect(within(sheet).getByRole('alert')).toHaveTextContent('Add a photo to "Photo of the finished kitchen" before ticking it.')

    expect(within(sheet).getByRole('button', { name: /Mark unit ready/ })).toBeDisabled()
    expect(api.calls.filter((call) => call.method !== 'GET')).toHaveLength(0)
    expect(api.callsTo('GET', 'cleaner/turnovers/sample-1')[0]?.query.get('view_as')).toBe('sample')
  })

  it('a cleaner who adds view_as to the address still sees only their own portal', async () => {
    const api = setUp()
    renderWithProviders(<TurnoversPage />, { route: '/turnovers?view_as=usr_omar' })

    await screen.findAllByTestId('cleaner-card')
    expect(screen.queryByRole('region', { name: 'Cleaner view preview' })).not.toBeInTheDocument()
    expect(api.callsTo('GET', 'cleaner/turnovers')[0]?.query.get('view_as')).toBeNull()
  })
})
