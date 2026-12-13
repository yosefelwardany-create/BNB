import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InboxPage } from '@/pages/InboxPage'
import { conversation, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'
import { alternativesFixture, stayFixture, threadTranslation } from '@/test/inboxToolsFixtures'

/**
 * The inbox's stay tools in place: the booking in the thread's header (the
 * conversation is still the one part that scrolls), the listing's booking
 * link and another free listing put into the reply — never sent — and
 * "Translate this chat".
 */
function renderInbox({ stay = stayFixture(), permissions = ['messages.view', 'messages.send'] } = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations/summary': { body: { data: {} } },
    'GET conversations': { body: page([conversation()]) },
    'GET conversations/con_1': { body: { data: conversation({ translation: threadTranslation() }) } },
    'GET conversations/con_1/scheduled': { body: { data: [] } },
    'GET conversations/con_1/reply-suggestions': { body: { data: null } },
    'GET conversations/con_1/stay': { body: { data: stay } },
    'GET conversations/con_1/alternatives': { body: { data: alternativesFixture() } },
    'PATCH conversations/con_1/translation': {
      body: { message: 'This chat is translated.', data: { enabled: true, chat_mode: 'on' }, was_sent: false },
    },
  })
  renderWithProviders(<InboxPage />)

  return server
}

const composer = () => screen.getByPlaceholderText('Reply to the guest…')

describe('the inbox stay tools', () => {
  it('shows the booking in one line of the thread’s header, leaving one scrolling conversation', async () => {
    renderInbox()

    const panel = await screen.findByRole('region', { name: 'Reservation' })
    expect(await within(panel).findByRole('button', { name: /^Reservation.*Confirmed/ })).toBeInTheDocument()
    // One line: the details are the guest sidebar's, never unfolded here.
    expect(within(panel).queryByText('Check-in')).not.toBeInTheDocument()
    expect(within(panel).queryByText('HMTEST1234')).not.toBeInTheDocument()
    expect(panel.parentElement).toHaveClass('inbox__thread-header')

    const thread = panel.closest('.inbox__thread') as HTMLElement
    expect(Array.from(thread.children).map((child) => child.className.split(' ')[0])).toEqual([
      'inbox__thread-header',
      'inbox__messages',
      'inbox__composer',
    ])
  })

  it('puts the listing’s booking link into the reply, after what is written, and sends nothing', async () => {
    const user = userEvent.setup()
    const server = renderInbox()
    await screen.findByRole('button', { name: /^Reservation.*Confirmed/ })

    await user.type(composer(), 'Here is the listing:')
    await user.click(screen.getByRole('button', { name: 'Booking link' }))
    await user.click(screen.getByRole('button', { name: 'Insert into reply' }))

    expect(composer()).toHaveValue(
      'Here is the listing:\n\nhttps://www.airbnb.com/rooms/12345678?check_in=2027-06-10&check_out=2027-06-14&adults=2',
    )
    expect(server.calls.filter((call) => call.method === 'POST')).toHaveLength(0)
  })

  it('says when the listing asked about is taken, and fills the reply with another one', async () => {
    const user = userEvent.setup()
    const server = renderInbox({
      stay: stayFixture({ requested: { checked: true, available: false, reasons: ['Another booking holds these nights.'], listing_id: 'lst_1' } }),
    })

    await user.click(await screen.findByRole('button', { name: 'Suggest another listing' }))
    const dialog = await screen.findByRole('dialog', { name: 'Suggest another listing' })
    await user.click(await within(dialog).findByRole('button', { name: 'Insert suggestion' }))

    expect(composer()).toHaveValue('Garden Loft is available. The total for 4 nights comes to about EUR 640.')
    expect(screen.queryByRole('dialog', { name: 'Suggest another listing' })).not.toBeInTheDocument()
    expect(server.calls.filter((call) => call.method === 'POST')).toHaveLength(0)
  })

  it('reaches other listings from the composer any time', async () => {
    const user = userEvent.setup()
    renderInbox()
    await screen.findByRole('button', { name: /^Reservation.*Confirmed/ })

    expect(screen.queryByRole('button', { name: 'Suggest another listing' })).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Suggest listing' }))

    expect(await screen.findByRole('dialog', { name: 'Suggest another listing' })).toBeInTheDocument()
  })

  it('turns translation on for this chat and reads the thread again', async () => {
    const user = userEvent.setup()
    const server = renderInbox()
    await screen.findByRole('button', { name: /^Reservation.*Confirmed/ })
    const before = server.callsTo('GET', 'conversations/con_1').length

    await user.click(screen.getByRole('switch', { name: 'Translate this chat' }))

    await waitFor(() => expect(server.callsTo('PATCH', 'conversations/con_1/translation')).toHaveLength(1))
    await waitFor(() => expect(server.callsTo('GET', 'conversations/con_1').length).toBeGreaterThan(before))
  })
})
