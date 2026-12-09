import { afterEach, describe, expect, it } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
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
afterEach(() => setDisplayPreferences(DEFAULT_DISPLAY))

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
})
