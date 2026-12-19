import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes, useLocation } from 'react-router-dom'
import type { Conversation, WhatsAppConnection } from '@/api/types'
import { WINDOW_CLOSED_TEXT } from '@/components/whatsapp/WhatsAppWindowNotice'
import { InboxPage } from '@/pages/InboxPage'
import { WhatsAppInboxPage } from '@/pages/WhatsAppInboxPage'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import {
  closedWindow,
  connectedWhatsApp,
  openWindow,
  whatsappConnection,
  whatsappConversation,
  whatsappTemplate,
} from '@/test/whatsappFixtures'

/**
 * The WhatsApp Inbox (round 11).
 *
 * The Inbox's own chat, asked for WhatsApp's threads alone. What must hold:
 * nothing is listed before a number is connected; once it is, only WhatsApp
 * conversations are asked for and the screen stays the WhatsApp Inbox; and
 * WhatsApp's 24-hour window is respected, with free text switched off once it
 * has closed while notes and approved templates still go.
 */

const SUMMARY = { all: 1, unread: 0, awaiting_reply: 0, needs_help: 0 }

type Routes = NonNullable<Parameters<typeof stubApi>[0]>

function renderWhatsApp({
  connection = connectedWhatsApp(),
  thread = whatsappConversation(),
  threads,
  permissions = ['messages.view', 'messages.send'],
  route = '/whatsapp',
  routes = {},
}: {
  connection?: WhatsAppConnection
  thread?: Conversation
  threads?: Conversation[]
  permissions?: string[]
  route?: string
  /** More routes, or other answers for the ones above. */
  routes?: Routes
} = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET whatsapp/connection': { body: { data: connection } },
    'GET conversations/summary': { body: { data: SUMMARY } },
    'GET conversations': { body: page(threads ?? [thread]) },
    [`GET conversations/${thread.id}`]: { body: { data: { ...thread, messages: [message({ transport: 'whatsapp' })] } } },
    ...routes,
  })

  const view = renderWithProviders(
    <Routes>
      <Route
        path="/whatsapp"
        element={
          <>
            <WhatsAppInboxPage />
            <Where />
          </>
        }
      />
      <Route path="*" element={<Where />} />
    </Routes>,
    { route },
  )

  return { server, view }
}

/** Where the router is, to show that choosing a thread does not leave the WhatsApp Inbox. */
function Where() {
  const location = useLocation()

  return <output data-testid="where">{location.pathname}</output>
}

describe('the WhatsApp Inbox before a number is connected', () => {
  it('explains what it is and offers to connect it to whoever manages channels', async () => {
    const { server } = renderWhatsApp({ connection: whatsappConnection({ can_manage: true }) })

    expect(await screen.findByRole('heading', { name: 'Connect WhatsApp to answer guests here' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'WhatsApp Inbox', level: 1 })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Connect WhatsApp' })).toHaveAttribute('href', '/whatsapp/connection')
    expect(screen.queryByText('Ask an admin to connect WhatsApp.')).not.toBeInTheDocument()

    // No empty inbox behind it: there is nothing to list yet, so nothing is asked for.
    expect(screen.queryByRole('searchbox')).not.toBeInTheDocument()
    expect(server.callsTo('GET', 'conversations')).toHaveLength(0)
  })

  it('asks anybody else to get an admin to connect it', async () => {
    renderWhatsApp({ connection: whatsappConnection({ can_manage: false }) })

    expect(await screen.findByText('Ask an admin to connect WhatsApp.')).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Connect WhatsApp' })).not.toBeInTheDocument()
  })

  it('says so when the connection cannot be read', async () => {
    const { server } = renderWhatsApp({
      routes: { 'GET whatsapp/connection': { status: 500, body: { message: 'The server could not answer.' } } },
    })

    expect(await screen.findByRole('alert')).toHaveTextContent('The server could not answer.')
    expect(server.callsTo('GET', 'conversations')).toHaveLength(0)
  })
})

describe('the WhatsApp Inbox once connected', () => {
  it('asks for WhatsApp conversations only, apart from the Inbox', async () => {
    const { server, view } = renderWhatsApp()

    await screen.findByText('Your keys are in the lockbox by the door.')

    const lists = server.callsTo('GET', 'conversations')
    const summaries = server.callsTo('GET', 'conversations/summary')
    expect(lists.length).toBeGreaterThan(0)
    expect(summaries.length).toBeGreaterThan(0)
    for (const call of [...lists, ...summaries]) expect(call.query.get('channel')).toBe('whatsapp')

    // Its own cache entries, so the Inbox's lists and counts are never these.
    expect(view.client?.getQueryData(['conversations', 'summary', 'whatsapp'])).toBeDefined()
    expect(view.client?.getQueryData(['conversations', 'summary'])).toBeUndefined()
  })

  it('shows the connection above the conversations', async () => {
    renderWhatsApp()

    const strip = await screen.findByRole('region', { name: 'WhatsApp connection' })

    expect(screen.getByRole('heading', { name: 'WhatsApp Inbox', level: 1 })).toBeInTheDocument()
    expect(within(strip).getByText('+90 555 123 45 67')).toBeInTheDocument()
    expect(within(strip).getByText('Casa Azul Stays')).toBeInTheDocument()
    expect(within(strip).getByText('Connected')).toBeInTheDocument()
    expect(within(strip).getByRole('link', { name: 'Connection' })).toHaveAttribute('href', '/whatsapp/connection')
  })

  it('says what is wrong with a connection that failed its check, and still lists the conversations', async () => {
    renderWhatsApp({
      connection: connectedWhatsApp({
        connected: false,
        status: 'error',
        last_error: 'Meta no longer accepts the access token.',
        can_manage: false,
      }),
    })

    const strip = await screen.findByRole('region', { name: 'WhatsApp connection' })

    expect(within(strip).getByText('Needs attention')).toBeInTheDocument()
    expect(within(strip).getByText('Meta no longer accepts the access token.')).toBeInTheDocument()
    expect(within(strip).queryByRole('link', { name: 'Connection' })).not.toBeInTheDocument()
    expect(await screen.findByText('Your keys are in the lockbox by the door.')).toBeInTheDocument()
  })

  it('keeps the chat and leaves out what is only for booking channels', async () => {
    renderWhatsApp()

    await screen.findByText('Your keys are in the lockbox by the door.')

    expect(screen.getByRole('button', { name: 'Send' })).toBeInTheDocument()
    expect(screen.getByLabelText(/Internal note/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Log a message the guest sent/ })).not.toBeInTheDocument()
    expect(screen.queryByLabelText(/I will send this myself/)).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Scheduled templates' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'New conversation' })).not.toBeInTheDocument()
  })

  it('stays in the WhatsApp Inbox when another conversation is opened', async () => {
    const user = userEvent.setup()
    const second = whatsappConversation({ id: 'con_2', title: 'Kemal Arslan', whatsapp: openWindow(60) })
    renderWhatsApp({
      threads: [whatsappConversation(), second],
      routes: {
        'GET conversations/con_2': { body: { data: { ...second, messages: [message({ id: 'msg_2', body: 'Merhaba!' })] } } },
      },
    })

    await screen.findByText('Your keys are in the lockbox by the door.')
    await user.click(screen.getByText('Kemal Arslan'))

    expect(await screen.findByText('Merhaba!')).toBeInTheDocument()
    expect(screen.getByTestId('where')).toHaveTextContent(/^\/whatsapp$/)
  })

  it('opens the conversation a link names', async () => {
    const second = whatsappConversation({ id: 'con_2', title: 'Kemal Arslan', whatsapp: openWindow(60) })
    const { server } = renderWhatsApp({
      threads: [whatsappConversation(), second],
      route: '/whatsapp?conversation=con_2',
      routes: {
        'GET conversations/con_2': { body: { data: { ...second, messages: [message({ id: 'msg_2', body: 'Merhaba!' })] } } },
      },
    })

    expect(await screen.findByText('Merhaba!')).toBeInTheDocument()
    expect(server.callsTo('GET', 'conversations/con_1')).toHaveLength(0)
  })
})

describe("WhatsApp's 24-hour window", () => {
  it('says until when free text can go while it is open', async () => {
    renderWhatsApp({ thread: whatsappConversation({ whatsapp: openWindow(3 * 60 + 12.5) }) })

    const notice = await screen.findByTestId('wa-window')

    expect(notice).toHaveTextContent(/^WhatsApp window open: you can reply freely until .+ \(3 h 12 min left\)\./)
    expect(screen.getByPlaceholderText(/^Reply to the guest/)).toBeEnabled()
    // Allowed while it is open too, but not the way to answer.
    expect(within(notice).getByRole('button', { name: 'Send a template' })).toBeInTheDocument()
  })

  it('switches free text off once it has closed, and still takes an internal note', async () => {
    const user = userEvent.setup()
    const { server } = renderWhatsApp({
      thread: whatsappConversation({ whatsapp: closedWindow() }),
      routes: { 'POST conversations/con_1/notes': { status: 201, body: { data: message({ is_internal_note: true }) } } },
    })

    expect(await screen.findByText(WINDOW_CLOSED_TEXT)).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: 'Reply to the guest' })).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Send' })).toBeDisabled()

    await user.click(screen.getByLabelText(/Internal note/))
    await user.type(screen.getByPlaceholderText(/^A note for colleagues/), 'The gate code changed.')
    await user.click(screen.getByRole('button', { name: 'Add note' }))

    await waitFor(() => expect(server.callsTo('POST', 'conversations/con_1/notes')).toHaveLength(1))
    expect(server.callsTo('POST', 'conversations/con_1/notes')[0]?.body).toMatchObject({ body: 'The gate code changed.' })
    expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(0)
  })

  it('reads as closed before the guest has ever written', async () => {
    renderWhatsApp({
      thread: whatsappConversation({ whatsapp: closedWindow({ window_closes_at: null }) }),
    })

    expect(await screen.findByText(WINDOW_CLOSED_TEXT)).toBeInTheDocument()
  })

  it('closes on screen when its time runs out with the thread open', async () => {
    renderWhatsApp({ thread: whatsappConversation({ whatsapp: openWindow(0.02) }) })

    expect(await screen.findByText(/WhatsApp window open/)).toBeInTheDocument()
    expect(await screen.findByText(WINDOW_CLOSED_TEXT, undefined, { timeout: 4000 })).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: 'Reply to the guest' })).toBeDisabled()
  })

  it('shows the closed notice when the server refuses free text for the window', async () => {
    const user = userEvent.setup()
    const thread = whatsappConversation()
    let reads = 0
    renderWhatsApp({
      thread,
      routes: {
        'GET conversations/con_1': () => {
          reads += 1
          // The thread read again after the refusal does not come back here:
          // the refusal alone has to close the window on screen.
          return reads === 1 ? { body: { data: { ...thread, messages: [message()] } } } : new Promise(() => {})
        },
        'POST conversations/con_1/messages': {
          status: 422,
          body: {
            message: 'The 24-hour WhatsApp window is closed. Send an approved template instead.',
            errors: { body: ['The 24-hour WhatsApp window is closed. Send an approved template instead.'] },
            code: 'whatsapp_window_closed',
          },
        },
      },
    })

    await user.type(await screen.findByPlaceholderText(/^Reply to the guest/), 'See you at three.')
    await user.click(screen.getByRole('button', { name: 'Send' }))

    expect(await screen.findByText(WINDOW_CLOSED_TEXT)).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: 'Reply to the guest' })).toBeDisabled()
    // What was written is kept for when the guest writes again.
    expect(screen.getByRole('textbox', { name: 'Reply to the guest' })).toHaveValue('See you at three.')
  })
})

describe('approved templates', () => {
  it('fills in each value, shows the message and sends the template', async () => {
    const user = userEvent.setup()
    const { server } = renderWhatsApp({
      thread: whatsappConversation({ whatsapp: closedWindow() }),
      routes: {
        'GET whatsapp/templates': {
          body: {
            data: [
              whatsappTemplate(),
              whatsappTemplate({ name: 'checkout_thanks', header: null, footer: null, body: 'Thank you for staying.', parameters: 0 }),
            ],
          },
        },
        'POST conversations/con_1/whatsapp-template': {
          status: 201,
          body: { data: message({ id: 'msg_9', body: 'Hi Marta, your stay at Casa Azul starts tomorrow.', transport: 'whatsapp' }) },
        },
      },
    })

    await screen.findByText(WINDOW_CLOSED_TEXT)
    await user.click(screen.getByRole('button', { name: 'Send a template' }))

    const dialog = await screen.findByRole('dialog', { name: 'Send a WhatsApp template' })
    await user.selectOptions(await within(dialog).findByLabelText('Template'), 'stay_reminder (en_US)')

    const sendButton = within(dialog).getByRole('button', { name: 'Send template' })
    const preview = within(dialog).getByTestId('wa-template-preview')
    expect(sendButton).toBeDisabled()
    expect(preview).toHaveTextContent('Hi {{1}}, your stay at {{2}} starts tomorrow.')

    await user.type(within(dialog).getByLabelText('Value for {{1}}'), 'Marta')
    expect(preview).toHaveTextContent('Hi Marta, your stay at {{2}} starts tomorrow.')
    expect(sendButton).toBeDisabled()

    await user.type(within(dialog).getByLabelText('Value for {{2}}'), 'Casa Azul')
    expect(preview).toHaveTextContent('Your stay')
    expect(preview).toHaveTextContent('Hi Marta, your stay at Casa Azul starts tomorrow.')
    expect(preview).toHaveTextContent('Reply here with any question.')

    const readsBefore = server.callsTo('GET', 'conversations/con_1').length
    await user.click(sendButton)

    await waitFor(() => expect(server.callsTo('POST', 'conversations/con_1/whatsapp-template')).toHaveLength(1))
    expect(server.callsTo('POST', 'conversations/con_1/whatsapp-template')[0]?.body).toEqual({
      name: 'stay_reminder',
      language: 'en_US',
      parameters: ['Marta', 'Casa Azul'],
    })
    // Never as free text.
    expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(0)

    // The dialog goes and the thread is read again, with the template in it.
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Send a WhatsApp template' })).not.toBeInTheDocument())
    await waitFor(() => expect(server.callsTo('GET', 'conversations/con_1').length).toBeGreaterThan(readsBefore))
  })

  it("says what Meta refused about a template's values", async () => {
    const user = userEvent.setup()
    renderWhatsApp({
      thread: whatsappConversation({ whatsapp: closedWindow() }),
      routes: {
        'GET whatsapp/templates': { body: { data: [whatsappTemplate({ parameters: 1, body: 'Hi {{1}}.' })] } },
        'POST conversations/con_1/whatsapp-template': {
          status: 422,
          body: { message: 'The value is too long.', errors: { 'parameters.0': ['The value is too long.'] } },
        },
      },
    })

    await screen.findByText(WINDOW_CLOSED_TEXT)
    await user.click(screen.getByRole('button', { name: 'Send a template' }))

    const dialog = await screen.findByRole('dialog', { name: 'Send a WhatsApp template' })
    await user.selectOptions(await within(dialog).findByLabelText('Template'), 'stay_reminder (en_US)')
    await user.type(within(dialog).getByLabelText('Value for {{1}}'), 'Marta')
    await user.click(within(dialog).getByRole('button', { name: 'Send template' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('The value is too long.')
    expect(within(dialog).getByLabelText('Value for {{1}}')).toHaveAttribute('aria-invalid', 'true')
  })
})

describe('a WhatsApp thread opened from a link to the Inbox', () => {
  function renderFromInbox(connection: WhatsAppConnection) {
    const thread = whatsappConversation({ id: 'con_7' })
    const server = stubApi({
      'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
      'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
      'GET whatsapp/connection': { body: { data: connection } },
      'GET conversations/summary': { body: { data: SUMMARY } },
      // The Inbox lists none of WhatsApp's threads; the WhatsApp Inbox lists only those.
      'GET conversations': (call) => ({
        body: page(call.query.get('channel') === 'whatsapp' ? [thread] : [conversation()]),
      }),
      'GET conversations/con_7': { body: { data: { ...thread, messages: [message({ id: 'msg_7', body: 'Merhaba!' })] } } },
    })

    renderWithProviders(
      <Routes>
        <Route
          path="/inbox"
          element={
            <>
              <InboxPage />
              <Where />
            </>
          }
        />
        <Route
          path="/whatsapp"
          element={
            <>
              <WhatsAppInboxPage />
              <Where />
            </>
          }
        />
      </Routes>,
      { route: '/inbox?conversation=con_7' },
    )

    return server
  }

  it('moves to the WhatsApp Inbox, the thread still open', async () => {
    renderFromInbox(connectedWhatsApp())

    await waitFor(() => expect(screen.getByTestId('where')).toHaveTextContent(/^\/whatsapp$/))
    expect(await screen.findByRole('heading', { name: 'WhatsApp Inbox', level: 1 })).toBeInTheDocument()
    expect(await screen.findByText('Merhaba!')).toBeInTheDocument()
    expect(await screen.findByTestId('wa-window')).toBeInTheDocument()
  })

  it('stays in the Inbox while no number is connected', async () => {
    const server = renderFromInbox(whatsappConnection())

    expect(await screen.findByText('Merhaba!')).toBeInTheDocument()
    await waitFor(() => expect(server.callsTo('GET', 'whatsapp/connection').length).toBeGreaterThan(0))
    expect(screen.getByTestId('where')).toHaveTextContent(/^\/inbox$/)
  })
})
