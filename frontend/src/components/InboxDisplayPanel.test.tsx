import { describe, expect, it } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InboxDisplayPanel } from '@/components/InboxDisplayPanel'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * Settings > Display, the inbox's card: hiding the agent's held replies in
 * every chat, and which extra details the chat header always shows. Each
 * change saves at once, sending only its own key, to the account.
 */
function renderPanel(display: Record<string, unknown> = {}) {
  const base = session()
  const me = { ...base, user: { ...base.user, display } }
  const api = stubApi({
    'GET auth/me': { body: me },
    'PATCH auth/profile': { body: { data: me.user } },
  })
  renderWithProviders(<InboxDisplayPanel />)

  return api
}

describe('the inbox display settings', () => {
  it('starts with held replies shown and the local time in the header', async () => {
    renderPanel()

    expect(await screen.findByRole('switch', { name: 'Hide held bot replies' })).not.toBeChecked()
    expect(screen.getByRole('checkbox', { name: /Local time/ })).toBeChecked()
    expect(screen.getByRole('checkbox', { name: /Booking channel/ })).not.toBeChecked()
    expect(screen.getByRole('checkbox', { name: /Confirmation code/ })).not.toBeChecked()
  })

  it('saves hiding held replies on its own', async () => {
    const user = userEvent.setup()
    const api = renderPanel()

    await user.click(await screen.findByRole('switch', { name: 'Hide held bot replies' }))

    await waitFor(() => expect(api.callsTo('PATCH', 'auth/profile')).toHaveLength(1))
    expect(api.callsTo('PATCH', 'auth/profile')[0]?.body).toEqual({ display: { inbox_hide_held_replies: true } })
  })

  it('saves the header’s details in the header’s own order, whatever order they are ticked in', async () => {
    const user = userEvent.setup()
    const api = renderPanel({ inbox_header_details: ['local_time'] })

    await user.click(await screen.findByRole('checkbox', { name: /Total and payout/ }))
    await user.click(screen.getByRole('checkbox', { name: /Booking channel/ }))
    await user.click(screen.getByRole('checkbox', { name: /Local time/ }))

    await waitFor(() => expect(api.callsTo('PATCH', 'auth/profile')).toHaveLength(3))
    expect(api.callsTo('PATCH', 'auth/profile').map((call) => call.body)).toEqual([
      { display: { inbox_header_details: ['money', 'local_time'] } },
      { display: { inbox_header_details: ['channel', 'money', 'local_time'] } },
      { display: { inbox_header_details: ['channel', 'money'] } },
    ])
  })

  it('shows what the account has chosen', async () => {
    renderPanel({ inbox_hide_held_replies: true, inbox_header_details: ['code'] })

    expect(await screen.findByRole('switch', { name: 'Hide held bot replies' })).toBeChecked()
    expect(screen.getByRole('checkbox', { name: /Confirmation code/ })).toBeChecked()
    expect(screen.getByRole('checkbox', { name: /Local time/ })).not.toBeChecked()
  })
})
