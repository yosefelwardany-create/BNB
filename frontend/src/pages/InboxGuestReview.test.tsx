import { afterEach, describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InboxPage } from '@/pages/InboxPage'
import type { Property } from '@/api/types'
import { forgetGuestReviewDismissals, type GuestReviewState } from '@/api/guestReviews'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'

/**
 * "Review this guest — N days left" in the chat of an Airbnb guest who has
 * left: the dialog, the agent's draft, posting behind a confirmation, and the
 * honest way round where Habitat cannot post it. Names are invented.
 */
const PROPERTY = { id: 'prp_1', name: 'Casa Example', timezone: 'UTC' } as unknown as Property

const PENDING: GuestReviewState = {
  reservation_id: 'res_1',
  conversation_id: 'con_1',
  pending: true,
  guest_name: 'Maya',
  property_name: 'Casa Example',
  check_in: '2026-12-07',
  check_out: '2026-12-10',
  nights: 3,
  guests: 2,
  checked_out_at: '2026-12-10T11:00:00+00:00',
  deadline: '2026-12-24T11:00:00+00:00',
  days_left: 12,
  status: null,
  posted_via: null,
  posted_at: null,
  error: null,
  can_post: true,
  reason: null,
  may_post: true,
  confirmation_code: 'HMTESTCODE1',
  airbnb_url: 'https://www.airbnb.com/hosting/reservations/details/HMTESTCODE1',
  draft: null,
}

const DRAFTED = {
  scores: { cleanliness: 5, communication: 4, respect_house_rules: 5 },
  public_review: 'Maya was a thoughtful guest.',
  private_note: 'Thank you!',
  recommend: true,
  drafted_by_agent: true,
}

function renderInbox(state: GuestReviewState | null, permissions = ['messages.view', 'messages.send', 'reviews.respond']) {
  let current = state

  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations/summary': { body: { data: {} } },
    'GET conversations': { body: page([conversation()]) },
    'GET conversations/con_1': () => ({
      body: {
        data: conversation({ property: PROPERTY, messages: [message()], reservation: null, pending_guest_review: current }),
      },
    }),
    'GET conversations/con_1/scheduled': { body: { data: [] } },
    'GET conversations/con_1/reply-suggestions': { body: { data: null } },
    'POST conversations/con_1/guest-review/draft': () => {
      current = { ...PENDING, status: 'draft', draft: DRAFTED }

      return { body: { data: current } }
    },
    'POST conversations/con_1/guest-review/post': () => {
      const posted: GuestReviewState = {
        ...PENDING,
        pending: false,
        status: 'posted',
        posted_via: 'channex',
        posted_at: '2026-12-12T15:00:00+00:00',
        can_post: false,
        draft: DRAFTED,
      }
      current = null

      return { body: { data: posted } }
    },
  })

  renderWithProviders(<InboxPage />)

  return server
}

afterEach(() => {
  forgetGuestReviewDismissals()
  try {
    window.sessionStorage.clear()
  } catch {
    // Nothing kept.
  }
})

describe('reviewing a guest who has left', () => {
  it('shows the card with the days left', async () => {
    renderInbox(PENDING)

    const card = await screen.findByRole('region', { name: 'Review this guest' })
    expect(card).toHaveTextContent('Review this guest — 12 days left')
    expect(card).toHaveTextContent('Maya left Casa Example')
  })

  it('has no card when nothing is pending', async () => {
    renderInbox(null)

    await screen.findByRole('button', { name: 'Back to conversations' })
    expect(screen.queryByRole('region', { name: 'Review this guest' })).toBeNull()
  })

  it('lets the agent draft it, then posts it only after a confirmation and says so', async () => {
    const user = userEvent.setup()
    const server = renderInbox(PENDING)

    await user.click(await screen.findByRole('button', { name: 'Review guest' }))
    const dialog = await screen.findByRole('dialog', { name: 'Review Maya' })
    expect(within(dialog).getByRole('link', { name: 'Read the conversation' })).toHaveAttribute('href', '/inbox?conversation=con_1')

    // Incomplete: nothing to post yet.
    const post = within(dialog).getByRole('button', { name: 'Post review to Airbnb' })
    expect(post).toBeDisabled()

    await user.click(within(dialog).getByRole('button', { name: 'Let the agent draft it' }))
    await waitFor(() => expect(within(dialog).getByLabelText('Public review')).toHaveValue('Maya was a thoughtful guest.'))
    expect(within(dialog).getByRole('radio', { name: 'Communication: 4 out of 5' })).toBeChecked()
    expect(within(dialog).getByRole('radio', { name: 'Yes' })).toBeChecked()
    expect(server.callsTo('POST', 'conversations/con_1/guest-review/post')).toHaveLength(0)

    // A change of mind at the confirmation sends nothing.
    await user.click(within(dialog).getByRole('button', { name: 'Post review to Airbnb' }))
    const confirm = await screen.findByRole('alertdialog', { name: 'Post this review to Airbnb?' })
    await user.click(within(confirm).getByRole('button', { name: 'Cancel' }))
    expect(server.callsTo('POST', 'conversations/con_1/guest-review/post')).toHaveLength(0)

    await user.click(within(dialog).getByRole('button', { name: 'Post review to Airbnb' }))
    await user.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Post review' }))

    await waitFor(() => expect(within(dialog).getByRole('status')).toHaveTextContent('Posted to Airbnb.'))
    const sent = server.callsTo('POST', 'conversations/con_1/guest-review/post')
    expect(sent).toHaveLength(1)
    expect(sent[0]?.body).toEqual({
      scores: { cleanliness: 5, communication: 4, respect_house_rules: 5 },
      public_review: 'Maya was a thoughtful guest.',
      private_note: 'Thank you!',
      recommend: true,
    })

    // The card has gone with the thread's refresh; the dialog said so first.
    await waitFor(() => expect(screen.queryByRole('region', { name: 'Review this guest' })).toBeNull())
    expect(within(dialog).queryByRole('button', { name: 'Post review to Airbnb' })).toBeNull()
  })

  it('says why it cannot be posted from here and offers the way round', async () => {
    const user = userEvent.setup()
    renderInbox({
      ...PENDING,
      can_post: false,
      reason: 'Hostex does not let Habitat post your review of the guest to Airbnb. Copy it and post it on Airbnb.',
    })

    await user.click(await screen.findByRole('button', { name: 'Review guest' }))
    const dialog = await screen.findByRole('dialog', { name: 'Review Maya' })

    expect(within(dialog).getByRole('note')).toHaveTextContent('Hostex does not let Habitat post your review')
    expect(within(dialog).queryByRole('button', { name: 'Post review to Airbnb' })).toBeNull()
    expect(within(dialog).getByRole('link', { name: 'Open on Airbnb' })).toHaveAttribute(
      'href',
      'https://www.airbnb.com/hosting/reservations/details/HMTESTCODE1',
    )
    expect(within(dialog).getByRole('button', { name: 'Copy review' })).toBeDisabled()
    expect(within(dialog).getByRole('button', { name: 'Posted on Airbnb by hand' })).toBeEnabled()
  })

  it('shows a failed post with its reason', async () => {
    const user = userEvent.setup()
    renderInbox({ ...PENDING, status: 'failed', error: 'Channex answered 422: Public review is too short', draft: DRAFTED })

    expect(await screen.findByRole('region', { name: 'Review this guest' })).toHaveTextContent('Last try failed')
    await user.click(screen.getByRole('button', { name: 'Open review' }))
    const dialog = await screen.findByRole('dialog', { name: 'Review Maya' })
    expect(within(dialog).getByRole('alert')).toHaveTextContent('Not posted. Channex answered 422: Public review is too short')
  })

  it('hides the card for this session on "not now"', async () => {
    const user = userEvent.setup()
    renderInbox(PENDING)

    const card = await screen.findByRole('region', { name: 'Review this guest' })
    await user.click(within(card).getByRole('button', { name: 'Not now: hide until your next session' }))
    expect(screen.queryByRole('region', { name: 'Review this guest' })).toBeNull()
  })

  it('reads only, without the review permission', async () => {
    const user = userEvent.setup()
    renderInbox({ ...PENDING, may_post: false }, ['messages.view', 'messages.send'])

    await user.click(await screen.findByRole('button', { name: 'Review guest' }))
    const dialog = await screen.findByRole('dialog', { name: 'Review Maya' })
    expect(within(dialog).getByRole('note')).toHaveTextContent('needs permission to answer reviews')
    expect(within(dialog).queryByRole('button', { name: 'Let the agent draft it' })).toBeNull()
    expect(within(dialog).queryByRole('button', { name: 'Post review to Airbnb' })).toBeNull()
    expect(within(dialog).getByLabelText('Public review')).toBeDisabled()
  })
})
