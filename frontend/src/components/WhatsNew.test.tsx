import { afterEach, describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { ChangelogRelease, ChangelogState } from '@/api/changelog'
import { AppLayout } from '@/components/AppLayout'
import { resetWhatsNewSeen } from '@/lib/whatsNew'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * "What's New": opens by itself after a deploy that brought this person
 * something, once, and stays one click away in the sidebar.
 */

const round9: ChangelogRelease = {
  id: '2026-12-13-round-9',
  date: '2026-12-13',
  title: 'Turnovers, cleaners and a calmer inbox',
  items: [
    { category: 'new', title: 'Currently hosting in the Inbox', description: 'Only the guests staying now.' },
    { category: 'improved', title: 'Compact reservation bar', description: 'One line, and the sidebar.' },
    { category: 'fixed', title: 'Save to knowledge base', description: 'It saves every time now.' },
  ],
}

const round8: ChangelogRelease = {
  id: '2026-12-12-round-8',
  date: '2026-12-12',
  title: 'Change requests',
  items: [{ category: 'new', title: 'Change requests in the chat', description: 'Answer them in place.' }],
}

function state(overrides: Partial<ChangelogState> = {}): ChangelogState {
  return {
    releases: [round9, round8],
    latest_id: round9.id,
    last_seen_id: round8.id,
    has_unseen: true,
    unseen_releases: [round9],
    ...overrides,
  }
}

let server: ReturnType<typeof stubApi> | null = null

/** The save answers `{ ok: true }` and nothing else. */
function stubApiPartialSeen() {
  server?.on('POST changelog/seen', { body: { ok: true } })
}

function renderLayout(changelog: ChangelogState, seen: { status?: number } = {}) {
  server = stubApi({
    'GET auth/me': { body: session({ permissions: ['reservations.view'] }) },
    'GET changelog': { body: changelog },
    'POST changelog/seen': () => ({
      status: seen.status ?? 200,
      body:
        (seen.status ?? 200) === 200
          ? { ok: true, last_seen_changelog_id: changelog.latest_id, ...changelog, has_unseen: false, unseen_releases: [] }
          : { message: 'Server error' },
    }),
  })

  const view = renderWithProviders(
    <AppLayout>
      <p>content</p>
    </AppLayout>,
  )

  return { server, ...view }
}

afterEach(() => resetWhatsNewSeen())

describe("What's New", () => {
  it('opens by itself with the unseen release, its date and its categories', async () => {
    renderLayout(state())

    const dialog = await screen.findByRole('dialog', { name: "What's new in Habitat" })

    expect(within(dialog).getByRole('heading', { name: round9.title })).toBeInTheDocument()
    expect(within(dialog).queryByRole('heading', { name: round8.title })).not.toBeInTheDocument()
    expect(within(dialog).getByText('New')).toBeInTheDocument()
    expect(within(dialog).getByText('Improved')).toBeInTheDocument()
    expect(within(dialog).getByText('Fixed')).toBeInTheDocument()
    expect(within(dialog).getByText('✨')).toBeInTheDocument()
    expect(within(dialog).getByText('🔧')).toBeInTheDocument()
    expect(within(dialog).getByText('🐛')).toBeInTheDocument()
    expect(dialog.querySelector('time')?.getAttribute('dateTime')).toBe('2026-12-13')
    expect(within(dialog).getByRole('button', { name: 'Got it' })).toHaveFocus()
  })

  it('"Got it" puts it away on the account and takes the dot off', async () => {
    const { server } = renderLayout(state())

    expect(await screen.findByTestId('whats-new-dot')).toBeInTheDocument()
    await userEvent.click(await screen.findByRole('button', { name: 'Got it' }))

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    await waitFor(() => expect(server.callsTo('POST', 'changelog/seen')).toHaveLength(1))
    expect(server.callsTo('POST', 'changelog/seen')[0]?.body).toEqual({ release_id: round9.id })
    expect(screen.queryByTestId('whats-new-dot')).not.toBeInTheDocument()
  })

  it.each([
    ['Escape', async () => userEvent.keyboard('{Escape}')],
    ['the close button', async () => userEvent.click(screen.getByRole('button', { name: 'Close' }))],
    [
      'a click outside',
      async () => {
        const backdrop = document.querySelector('.whats-new-backdrop')
        if (backdrop === null) throw new Error('No backdrop')
        await userEvent.pointer({ keys: '[MouseLeft]', target: backdrop })
      },
    ],
  ])('%s puts it away too', async (_how, dismiss) => {
    const { server } = renderLayout(state())

    await screen.findByRole('dialog')
    await dismiss()

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    await waitFor(() => expect(server.callsTo('POST', 'changelog/seen')).toHaveLength(1))
  })

  it('never opens again in this browser, even when the account did not hear', async () => {
    const first = renderLayout(state(), { status: 500 })
    await userEvent.click(await screen.findByRole('button', { name: 'Got it' }))
    first.unmount()

    // A reload: the server still says unseen, because the save failed.
    const second = renderLayout(state())
    await screen.findByRole('button', { name: "What's new" })

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    // And the account is told now, quietly.
    await waitFor(() => expect(second.server.callsTo('POST', 'changelog/seen')).toHaveLength(1))
  })

  it('does not open when nothing is unseen, and the sidebar reopens every release', async () => {
    const { server } = renderLayout(state({ has_unseen: false, unseen_releases: [], last_seen_id: round9.id }))

    const trigger = await screen.findByRole('button', { name: "What's new" })
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(screen.queryByTestId('whats-new-dot')).not.toBeInTheDocument()

    await userEvent.click(trigger)
    const dialog = screen.getByRole('dialog', { name: "What's new in Habitat" })
    expect(within(dialog).getByRole('heading', { name: round9.title })).toBeInTheDocument()
    expect(within(dialog).getByRole('heading', { name: round8.title })).toBeInTheDocument()

    await userEvent.click(within(dialog).getByRole('button', { name: 'Got it' }))
    expect(server.callsTo('POST', 'changelog/seen')).toHaveLength(0)
  })

  it('keeps working when the save answers with less than the whole state', async () => {
    renderLayout(state())
    stubApiPartialSeen()

    await userEvent.click(await screen.findByRole('button', { name: 'Got it' }))

    // The layout is still there, with the history one click away.
    expect(await screen.findByRole('button', { name: "What's new" })).toBeInTheDocument()
    expect(screen.getByText('content')).toBeInTheDocument()
    expect(screen.queryByTestId('whats-new-dot')).not.toBeInTheDocument()
  })

  it('draws nothing when there is nothing for this person', async () => {
    renderLayout(state({ releases: [], latest_id: null, last_seen_id: null, has_unseen: false, unseen_releases: [] }))

    await screen.findByText('Demo Hospitality Group', { selector: 'strong' })
    expect(screen.queryByRole('button', { name: /What's new/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })
})
