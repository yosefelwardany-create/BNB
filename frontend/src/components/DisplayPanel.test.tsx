import { afterEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { SettingsPage } from '@/pages/SettingsPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'
import { DEFAULT_DISPLAY, setDisplayPreferences } from '@/lib/datetime'

/**
 * Settings > Display: each person chooses how dates and times are written,
 * sees the result before saving, and the choice is kept on their account.
 */
afterEach(() => {
  setDisplayPreferences(DEFAULT_DISPLAY)
  vi.unstubAllGlobals()
})

function renderDisplay(display: Record<string, unknown> = { date_style: 'medium', clock: '24h' }) {
  const base = session()
  const me = { ...base, user: { ...base.user, display } }

  const api = stubApi({
    'GET auth/me': { body: me },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'PATCH auth/profile': { body: { data: me.user } },
  })
  renderWithProviders(<SettingsPage initialTab="display" />)

  return api
}

describe('the Display setting', () => {
  it('previews the choice and saves it to the account', async () => {
    const api = stubApi({
      'GET auth/me': { body: session() },
      'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
      'PATCH auth/profile': { body: { data: session().user } },
    })

    renderWithProviders(<SettingsPage initialTab="display" />)

    expect(await screen.findByTestId('display-preview')).toHaveTextContent('19 Nov 2026, 16:20')

    await userEvent.click(screen.getByRole('radio', { name: /Written out/ }))
    await userEvent.click(screen.getByRole('radio', { name: /12-hour/ }))

    expect(screen.getByTestId('display-preview').textContent?.replace(/\s/g, ' ')).toBe(
      'Thursday, November 19, 2026, 4:20 PM',
    )

    await userEvent.click(screen.getByRole('button', { name: 'Save' }))

    await waitFor(() => expect(api.callsTo('PATCH', 'auth/profile')).toHaveLength(1))
    expect(api.callsTo('PATCH', 'auth/profile')[0]?.body).toEqual({ display: { date_style: 'long', clock: '12h' } })
  })

  it('saves the temperature unit on its own, leaving the date and clock alone', async () => {
    const api = renderDisplay()

    const unit = await screen.findByRole('radiogroup', { name: 'Temperature' })
    expect(within(unit).getByRole('radio', { name: 'Automatic' })).toHaveAttribute('aria-checked', 'true')

    await userEvent.click(within(unit).getByRole('radio', { name: 'Fahrenheit' }))

    await waitFor(() => expect(api.callsTo('PATCH', 'auth/profile')).toHaveLength(1))
    expect(api.callsTo('PATCH', 'auth/profile')[0]?.body).toEqual({ display: { temperature_unit: 'f' } })
    expect(within(unit).getByRole('radio', { name: 'Fahrenheit' })).toHaveAttribute('aria-checked', 'true')
  })

  it('turns the background animation off, and back on', async () => {
    const api = renderDisplay({ date_style: 'medium', clock: '24h', background_animation: true })

    const toggle = await screen.findByRole('switch', { name: 'Background animation' })
    expect(toggle).toBeChecked()

    await userEvent.click(toggle)

    await waitFor(() => expect(api.callsTo('PATCH', 'auth/profile')).toHaveLength(1))
    expect(api.callsTo('PATCH', 'auth/profile')[0]?.body).toEqual({ display: { background_animation: false } })
    expect(toggle).not.toBeChecked()

    await userEvent.click(toggle)

    await waitFor(() => expect(api.callsTo('PATCH', 'auth/profile')).toHaveLength(2))
    expect(api.callsTo('PATCH', 'auth/profile')[1]?.body).toEqual({ display: { background_animation: true } })
  })

  it('shows the switch on for somebody who never chose, and says when the system holds it still', async () => {
    vi.stubGlobal(
      'matchMedia',
      vi.fn((query: string) => ({
        media: query,
        matches: query.includes('prefers-reduced-motion'),
        addEventListener: () => {},
        removeEventListener: () => {},
      })),
    )
    renderDisplay()

    expect(await screen.findByRole('switch', { name: 'Background animation' })).toBeChecked()
    expect(screen.getByTestId('reduced-motion-note')).toHaveTextContent('holds still')
  })

  it('puts the switch back when the save fails', async () => {
    const api = renderDisplay()
    api.on('PATCH auth/profile', { status: 422, body: { message: 'That could not be saved.' } })

    const toggle = await screen.findByRole('switch', { name: 'Background animation' })
    await userEvent.click(toggle)

    expect(await screen.findByRole('alert')).toHaveTextContent('That could not be saved.')
    expect(toggle).toBeChecked()
  })
})
