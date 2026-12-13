import { afterEach, describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InboxPage } from '@/pages/InboxPage'
import { conversation, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import { alternativesFixture, stayFixture } from '@/test/inboxToolsFixtures'
import { forgetUnfilledReasons } from '@/lib/snippets'

/**
 * Snippets in the composer: a quick reply is filled in for this booking by
 * the server and put into the reply, never sent. What could not be filled
 * in is listed under the reply with why, and the reply is not sent while a
 * `{{ … }}` is still in it.
 */
const WITHHELD = 'Arrival details are withheld for this booking: Arrival is 2027-06-10; details are shared the day before.'

function renderInbox() {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations/summary': { body: { data: {} } },
    'GET conversations': { body: page([conversation()]) },
    'GET conversations/con_1': { body: { data: conversation() } },
    'GET conversations/con_1/scheduled': { body: { data: [] } },
    'GET conversations/con_1/reply-suggestions': { body: { data: null } },
    'GET conversations/con_1/stay': { body: { data: stayFixture() } },
    'GET conversations/con_1/alternatives': { body: { data: alternativesFixture() } },
    'GET saved-replies': {
      body: page([
        {
          id: 'sr_1',
          name: 'Arrival',
          shortcut: 'arrive',
          body: 'Welcome to {{ unit_name }}. The door code is {{ door_code }}.',
          category: null,
          times_used: 3,
        },
      ]),
    },
    'GET message-templates': { body: page([]) },
    'POST conversations/con_1/render-template': {
      body: {
        data: {
          text: 'Welcome to Lake House. The door code is {{ door_code }}.',
          unfilled: [{ name: 'door_code', reason: WITHHELD }],
          language: 'en',
        },
      },
    },
  })
  renderWithProviders(<InboxPage />)

  return server
}

const composer = () => screen.getByPlaceholderText('Reply to the guest…')

describe('snippets in the composer', () => {
  afterEach(() => forgetUnfilledReasons())

  it('fills a quick reply in for the booking and shows what was not filled in, with why', async () => {
    const user = userEvent.setup()
    const server = renderInbox()
    await screen.findByRole('button', { name: /^Reservation.*Confirmed/ })

    await user.click(screen.getByRole('button', { name: 'Snippets' }))
    const panel = await screen.findByRole('group', { name: 'Snippets' })
    await user.click(await within(panel).findByRole('button', { name: /^Arrival/ }))

    expect(composer()).toHaveValue('Welcome to Lake House. The door code is {{ door_code }}.')
    expect(server.callsTo('POST', 'conversations/con_1/render-template')[0]?.body).toEqual({ saved_reply_id: 'sr_1' })

    const unfilled = (await screen.findByText('One variable is not filled in')).closest('[role="status"]') as HTMLElement
    expect(within(unfilled).getByRole('button', { name: '{{ door_code }}' })).toBeInTheDocument()
    expect(within(unfilled).getByText(WITHHELD)).toBeInTheDocument()

    // Not sent as it is, and nothing went out.
    expect(screen.getByRole('button', { name: 'Send' })).toBeDisabled()
    expect(server.calls.filter((call) => call.method === 'POST' && call.path.endsWith('/messages'))).toHaveLength(0)
  })

  it('lets the reply go once the gap is typed over', async () => {
    const user = userEvent.setup()
    renderInbox()
    await screen.findByRole('button', { name: /^Reservation.*Confirmed/ })

    await user.click(screen.getByRole('button', { name: 'Snippets' }))
    const panel = await screen.findByRole('group', { name: 'Snippets' })
    await user.click(await within(panel).findByRole('button', { name: /^Arrival/ }))
    await screen.findByText('One variable is not filled in')

    await user.click(screen.getByRole('button', { name: '{{ door_code }}' }))
    // The placeholder is selected in the reply, ready to be typed over.
    const field = composer() as HTMLTextAreaElement
    expect(field.value.slice(field.selectionStart, field.selectionEnd)).toBe('{{ door_code }}')

    await user.keyboard('given on arrival')

    await waitFor(() => expect(screen.queryByText('One variable is not filled in')).not.toBeInTheDocument())
    expect(composer()).toHaveValue('Welcome to Lake House. The door code is given on arrival.')
    expect(screen.getByRole('button', { name: 'Send' })).toBeEnabled()
  })

  it('offers the Unit variables first when writing a quick reply', async () => {
    const user = userEvent.setup()
    const server = renderInbox()
    server.on('GET message-templates/vocabulary', {
      body: {
        data: {
          Guest: { 'guest.first_name': 'First name' },
          Unit: { unit_name: 'The booked unit', parking: 'Parking instructions', door_code: 'Door code, unless withheld' },
        },
      },
    })
    server.on('POST saved-replies', { status: 201, body: { data: { id: 'sr_2' } } })
    await screen.findByRole('button', { name: /^Reservation.*Confirmed/ })

    await user.click(screen.getByRole('button', { name: 'Snippets' }))
    await user.click(await screen.findByRole('button', { name: 'New quick reply' }))
    const dialog = await screen.findByRole('dialog', { name: 'New quick reply' })

    expect(within(dialog).getByRole('combobox', { name: 'Variable group' })).toHaveValue('Unit')
    const variables = within(dialog).getByRole('group', { name: 'Variables' })
    await user.type(within(dialog).getByLabelText('Name'), 'Parking')
    const body = within(dialog).getByLabelText('Text')
    await user.clear(body)
    await user.type(body, 'Parking: ')
    await user.click(await within(variables).findByRole('button', { name: '{{ parking }}' }))

    expect(body).toHaveValue('Parking: {{ parking }}')

    await user.click(within(dialog).getByRole('button', { name: 'Save quick reply' }))
    await waitFor(() => expect(server.callsTo('POST', 'saved-replies')).toHaveLength(1))
    expect(server.callsTo('POST', 'saved-replies')[0]?.body).toEqual({ name: 'Parking', shortcut: null, body: 'Parking: {{ parking }}' })
  })
})
