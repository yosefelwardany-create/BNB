import { afterEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { WhatsAppConnection } from '@/api/types'
import { WhatsAppConnectionPage } from '@/pages/WhatsAppConnectionPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import { connectedWhatsApp, whatsappConnection } from '@/test/whatsappFixtures'

/**
 * The WhatsApp connection (round 11).
 *
 * Credentials go up and never come back: the server only says which are
 * saved. What must hold: no secret is ever on screen or kept by the browser,
 * a secret left blank is left out (so the saved one is kept), Meta's refusal
 * shows beside the field it is about, and the callback URL is there to copy
 * into Meta.
 */

type Routes = NonNullable<Parameters<typeof stubApi>[0]>

function renderConnection(connection: WhatsAppConnection, routes: Routes = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
    'GET whatsapp/connection': { body: { data: connection } },
    'GET properties': { body: page([{ id: 'prp_1', name: 'Casa Azul' }]) },
    ...routes,
  })

  renderWithProviders(<WhatsAppConnectionPage />, { route: '/whatsapp/connection' })

  return server
}

const SECRETS = ['Access token', 'App secret', 'Verify token']

describe('the WhatsApp connection', () => {
  const original = Object.getOwnPropertyDescriptor(navigator, 'clipboard')

  afterEach(() => {
    if (original !== undefined) Object.defineProperty(navigator, 'clipboard', original)
    else Reflect.deleteProperty(navigator, 'clipboard')
  })

  it('never shows a saved secret, only that it is saved', async () => {
    renderConnection(connectedWhatsApp())

    expect(await screen.findByLabelText('Phone number ID')).toHaveValue('106540352242922')
    expect(screen.getByLabelText('WhatsApp Business Account ID')).toHaveValue('102290129340398')

    for (const name of SECRETS) {
      const input = screen.getByLabelText(name)
      expect(input).toHaveAttribute('type', 'password')
      expect(input).toHaveAttribute('autocomplete', 'new-password')
      expect(input).toHaveValue('')
      expect(input).toHaveAccessibleDescription(expect.stringContaining('Saved. Leave blank to keep it.'))
    }
    expect(screen.getAllByText(/Saved\. Leave blank to keep it\./)).toHaveLength(3)
    expect(screen.getByText('Any phrase you choose. Type the same phrase in Meta when you add the webhook. Saved. Leave blank to keep it.')).toBeInTheDocument()
  })

  it('says nothing is saved yet on a first connect', async () => {
    renderConnection(whatsappConnection())

    await screen.findByLabelText('Access token')

    expect(screen.queryByText(/Saved\. Leave blank to keep it\./)).not.toBeInTheDocument()
    expect(screen.getByText('Not connected')).toBeInTheDocument()
    expect(screen.getByText('The callback URL shows here once the connection is saved.')).toBeInTheDocument()
    // Nothing to check or disconnect yet.
    expect(screen.queryByRole('button', { name: /Check again/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Disconnect/ })).not.toBeInTheDocument()
  })

  it('leaves blank secrets out of what it saves, and clears what was typed', async () => {
    const user = userEvent.setup()
    const server = renderConnection(connectedWhatsApp(), {
      'PUT whatsapp/connection': { body: { data: connectedWhatsApp({ default_property_id: 'prp_1' }) } },
    })

    await user.type(await screen.findByLabelText('Access token'), 'EAAG-new-token')
    await user.selectOptions(screen.getByLabelText('Default property'), 'Casa Azul')
    await user.click(screen.getByRole('button', { name: 'Save and check' }))

    await waitFor(() => expect(server.callsTo('PUT', 'whatsapp/connection')).toHaveLength(1))
    expect(server.callsTo('PUT', 'whatsapp/connection')[0]?.body).toEqual({
      phone_number_id: '106540352242922',
      business_account_id: '102290129340398',
      access_token: 'EAAG-new-token',
      default_property_id: 'prp_1',
    })

    // Not left on screen once it has gone.
    await waitFor(() => expect(screen.getByLabelText('Access token')).toHaveValue(''))
    expect(screen.queryByDisplayValue('EAAG-new-token')).not.toBeInTheDocument()
  })

  it('sends every secret on a first connect', async () => {
    const user = userEvent.setup()
    const server = renderConnection(whatsappConnection(), {
      'PUT whatsapp/connection': { body: { data: connectedWhatsApp() } },
    })

    await user.type(await screen.findByLabelText('Phone number ID'), ' 106540352242922 ')
    await user.type(screen.getByLabelText('WhatsApp Business Account ID'), '102290129340398')
    await user.type(screen.getByLabelText('Access token'), 'EAAG-token')
    await user.type(screen.getByLabelText('App secret'), 'app-secret')
    await user.type(screen.getByLabelText('Verify token'), 'blue door')
    await user.click(screen.getByRole('button', { name: 'Save and check' }))

    await waitFor(() => expect(server.callsTo('PUT', 'whatsapp/connection')).toHaveLength(1))
    expect(server.callsTo('PUT', 'whatsapp/connection')[0]?.body).toEqual({
      phone_number_id: '106540352242922',
      business_account_id: '102290129340398',
      access_token: 'EAAG-token',
      app_secret: 'app-secret',
      verify_token: 'blue door',
      default_property_id: null,
    })
  })

  it("shows Meta's refusal beside the field it is about", async () => {
    const user = userEvent.setup()
    renderConnection(whatsappConnection(), {
      'PUT whatsapp/connection': {
        status: 422,
        body: {
          message: 'Meta did not accept this access token.',
          errors: { access_token: ['Meta did not accept this access token.'] },
        },
      },
    })

    await user.type(await screen.findByLabelText('Phone number ID'), '106540352242922')
    await user.type(screen.getByLabelText('WhatsApp Business Account ID'), '102290129340398')
    await user.type(screen.getByLabelText('Access token'), 'EAAG-expired')
    await user.click(screen.getByRole('button', { name: 'Save and check' }))

    const token = screen.getByLabelText('Access token')
    await waitFor(() => expect(token).toHaveAttribute('aria-invalid', 'true'))
    expect(token).toHaveAccessibleDescription(expect.stringContaining('Meta did not accept this access token.'))
    expect(screen.getAllByText('Meta did not accept this access token.')).toHaveLength(1)
    expect(screen.getByLabelText('App secret')).not.toHaveAttribute('aria-invalid')
  })

  it('shows the callback URL to paste into Meta, and copies it', async () => {
    const user = userEvent.setup()
    const writeText = vi.fn(() => Promise.resolve())
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } })
    renderConnection(connectedWhatsApp())

    expect(await screen.findByText('https://habitat.test/api/v1/webhooks/whatsapp/cha_wa1')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Copy' }))

    expect(writeText).toHaveBeenCalledWith('https://habitat.test/api/v1/webhooks/whatsapp/cha_wa1')
    expect(await screen.findByRole('button', { name: 'Copied' })).toBeInTheDocument()
  })

  it("shows the status, the last problem and the steps on Meta's side", async () => {
    renderConnection(
      connectedWhatsApp({ connected: false, status: 'error', last_error: 'Meta no longer accepts the access token.' }),
    )

    const status = (await screen.findByRole('heading', { name: 'Status' })).closest('section') as HTMLElement

    expect(within(status).getByText('Needs attention')).toBeInTheDocument()
    expect(within(status).getByRole('alert')).toHaveTextContent('Meta no longer accepts the access token.')
    expect(within(status).getByText('+90 555 123 45 67')).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Setting it up in Meta' })).toBeInTheDocument()
    expect(screen.getByText(/whatsapp_business_messaging/)).toBeInTheDocument()
  })

  it('checks again with Meta', async () => {
    const user = userEvent.setup()
    const server = renderConnection(connectedWhatsApp(), {
      'POST whatsapp/connection/check': {
        body: { data: connectedWhatsApp({ connected: false, status: 'error', last_error: 'The number was removed.' }) },
      },
    })

    await user.click(await screen.findByRole('button', { name: /Check again/ }))

    await waitFor(() => expect(server.callsTo('POST', 'whatsapp/connection/check')).toHaveLength(1))
    expect(await screen.findByText('The number was removed.')).toBeInTheDocument()
  })

  it('disconnects only once that is confirmed', async () => {
    const user = userEvent.setup()
    const server = renderConnection(connectedWhatsApp(), {
      'DELETE whatsapp/connection': { body: { data: whatsappConnection() } },
    })

    await user.click(await screen.findByRole('button', { name: /Disconnect/ }))

    const confirm = screen.getByRole('alertdialog', { name: 'Disconnect WhatsApp?' })
    expect(server.callsTo('DELETE', 'whatsapp/connection')).toHaveLength(0)

    await user.click(within(confirm).getByRole('button', { name: 'Disconnect' }))

    await waitFor(() => expect(server.callsTo('DELETE', 'whatsapp/connection')).toHaveLength(1))
    expect(await screen.findByText('Not connected')).toBeInTheDocument()
  })

  it('only shows the connection to somebody who may not change it', async () => {
    renderConnection(connectedWhatsApp({ can_manage: false }))

    expect(await screen.findByText('Only people who manage channels can change this connection.')).toBeInTheDocument()
    expect(screen.getByText('Connected')).toBeInTheDocument()
    expect(screen.queryByLabelText('Access token')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Check again/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Disconnect/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('heading', { name: 'Setting it up in Meta' })).not.toBeInTheDocument()
  })
})
