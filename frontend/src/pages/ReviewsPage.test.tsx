import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { ReviewsPage } from '@/pages/ReviewsPage'
import type { ChannelReview, ReviewSettings } from '@/api/reviews'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'

/**
 * The Reviews screen.
 *
 * What it promises is where a reply went. "Posted" only once the channel took
 * it, the channel's reason when it did not, and — for a channel that takes no
 * replies — "saved here only", in that channel's name. A bot draft that waited
 * shows why, and approving it sends the words in the box.
 */
const PERMISSIONS = ['reviews.view', 'reviews.respond', 'reviews.auto_reply', 'properties.view']

function review(overrides: Partial<ChannelReview> = {}): ChannelReview {
  return {
    id: 'rev_1',
    direction: 'guest_to_host',
    source: 'channex',
    rating: 10,
    rating_scale: 10,
    rating_percent: 96,
    is_negative: false,
    title: null,
    public_comment: 'Bright flat with a lovely view of the harbour.',
    private_comment: null,
    response: null,
    has_response: false,
    responded_at: null,
    response_hours: null,
    status: 'published',
    is_hidden_internally: false,
    property_id: 'prp_1',
    property: null,
    guest: null,
    submitted_at: '2026-12-01T10:00:00Z',
    rating_value: 9.6,
    score_label: '9.6',
    category_ratings: null,
    ota: 'airbnb',
    channel_label: 'Airbnb',
    reviewer_name: 'Alex Example',
    hidden_on_channel: false,
    reply_status: null,
    reply_error: null,
    reply_posted_at: null,
    posts_to_channel: true,
    reply_note: null,
    auto_reply: null,
    reservation_id: null,
    stay_date: null,
    ...overrides,
  }
}

function settings(overrides: Partial<ReviewSettings> = {}): ReviewSettings {
  return {
    property_ids: null,
    can_choose_reply_mode: true,
    ai_live: true,
    ai_name: 'Live AI',
    properties: [
      {
        id: 'prp_2',
        name: 'Garden Studio',
        selected: true,
        reply_mode: 'off',
        reply_mode_since: null,
        channels: [{ channel: 'hostex', name: 'Hostex', reads_reviews: true, posts_replies: false }],
      },
      {
        id: 'prp_1',
        name: 'Harbour Loft',
        selected: true,
        reply_mode: 'off',
        reply_mode_since: null,
        channels: [{ channel: 'channex', name: 'Channex', reads_reviews: true, posts_replies: true }],
      },
    ],
    ...overrides,
  }
}

const SUMMARY = {
  data: {
    reviews: 2,
    average_percent: 90,
    average_out_of_five: 4.5,
    negative: 0,
    responded: 1,
    response_rate: 50,
    awaiting_response: 1,
    trend: {
      months: [],
      recent_out_of_five: 4.6,
      previous_out_of_five: 4.4,
      change_out_of_five: 0.2,
    },
  },
  meta: { note: 'Averaged on a normalised scale.' },
}

function serve(reviews: () => ChannelReview[], current: ReviewSettings = settings()) {
  return stubApi({
    'GET auth/me': { body: session({ permissions: PERMISSIONS }) },
    'GET properties': { body: page([]) },
    'GET review-settings': { body: { data: current } },
    'GET reviews/summary': { body: SUMMARY },
    'GET reviews': () => ({ body: page(reviews()) }),
  })
}

describe('ReviewsPage', () => {
  it('keeps the chosen properties on the server and shows the average, count and trend over them', async () => {
    const user = userEvent.setup()
    const server = serve(() => [review()])
    server.on('PUT review-settings/properties', (call) => {
      expect(call.body).toEqual({ property_ids: ['prp_1'] })

      return {
        body: {
          data: settings({
            property_ids: ['prp_1'],
            properties: settings().properties.map((property) => ({
              ...property,
              selected: property.id === 'prp_1',
            })),
          }),
        },
      }
    })
    server.on('PUT review-settings/properties/prp_1', (call) => {
      expect(call.body).toEqual({ mode: 'automatic' })

      return {
        body: {
          data: settings({
            properties: settings().properties.map((property) =>
              property.id === 'prp_1' ? { ...property, reply_mode: 'automatic' as const } : property,
            ),
          }),
        },
      }
    })

    renderWithProviders(<ReviewsPage />, { route: '/reviews' })

    const choice = await screen.findByRole('region', { name: 'Which properties' })
    expect(await screen.findByText('From 2 review(s) in the chosen properties. Averaged on a normalised scale.')).toBeInTheDocument()
    expect(screen.getByText('4.60 / 5 over the last 90 days, against 4.40 in the 90 before.')).toBeInTheDocument()
    expect(within(choice).getByText('Every property')).toBeInTheDocument()
    // Where a reply to each property's reviews goes, before anybody writes one.
    expect(within(choice).getByText('Hostex: saved here only')).toBeInTheDocument()
    expect(within(choice).getByText('Channex: posted there')).toBeInTheDocument()

    const listsBefore = server.callsTo('GET', 'reviews').length

    await user.click(within(choice).getByRole('checkbox', { name: 'Garden Studio' }))

    await waitFor(() => expect(within(choice).getByRole('checkbox', { name: 'Garden Studio' })).not.toBeChecked())
    expect(server.callsTo('PUT', 'review-settings/properties')).toHaveLength(1)
    expect(within(choice).getByText('1 of 2')).toBeInTheDocument()
    // The last one chosen cannot be unchosen: none would read as every one.
    expect(within(choice).getByRole('checkbox', { name: 'Harbour Loft' })).toBeDisabled()
    // What is shown follows the choice.
    await waitFor(() => expect(server.callsTo('GET', 'reviews').length).toBeGreaterThan(listsBefore))

    await user.selectOptions(within(choice).getByLabelText('Bot replies for Harbour Loft'), 'automatic')
    await waitFor(() => expect(server.callsTo('PUT', 'review-settings/properties/prp_1')).toHaveLength(1))
    expect(
      await within(choice).findByText(
        'Posts on its own only when nothing about the stay looks wrong. Anything else waits for a person.',
      ),
    ).toBeInTheDocument()
  })

  it('shows Posting… while the channel is asked, then Posted once it accepted', async () => {
    const user = userEvent.setup()
    let current = review()
    let release: () => void = () => {}
    const server = serve(() => [current])
    server.on(
      'POST reviews/rev_1/response',
      (call) =>
        new Promise((resolve) => {
          release = () => {
            current = review({
              response: (call.body as { response: string }).response,
              has_response: true,
              reply_status: 'posted',
              reply_posted_at: '2026-12-02T09:30:00Z',
            })
            resolve({ body: { data: current } })
          }
        }),
    )

    renderWithProviders(<ReviewsPage />, { route: '/reviews' })

    await user.click(await screen.findByRole('button', { name: 'Reply' }))
    await user.type(screen.getByLabelText('Reply to Alex Example'), 'Thank you, Alex!')
    expect(screen.getByText(/Posted on Airbnb under your property’s name/)).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Post reply' }))

    expect(await screen.findByText('Posting…', { selector: '.chip' })).toBeInTheDocument()

    release()

    expect(await screen.findByText('Posted')).toBeInTheDocument()
    expect(screen.getByText('Thank you, Alex!')).toBeInTheDocument()
    expect(screen.queryByText('Posting…', { selector: '.chip' })).not.toBeInTheDocument()
    expect(server.callsTo('POST', 'reviews/rev_1/response')[0]?.body).toEqual({ response: 'Thank you, Alex!' })
  })

  it('shows the channel’s reason when a reply failed, and offers to try again', async () => {
    serve(() => [review({ reply_status: 'failed', reply_error: 'Reply is too long' })])
    renderWithProviders(<ReviewsPage />, { route: '/reviews' })

    expect(await screen.findByText('Failed (Reply is too long)')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Try again' })).toBeInTheDocument()
    expect(screen.queryByText('Posted')).not.toBeInTheDocument()
  })

  it('says a reply to a channel that takes none is saved here only, naming the channel', async () => {
    serve(() => [
      review({
        id: 'rev_2',
        source: 'hostex',
        posts_to_channel: false,
        reply_note: 'Saved here only, not on Airbnb',
        response: 'Thanks for staying.',
        has_response: true,
        reply_status: 'local',
      }),
    ])

    renderWithProviders(<ReviewsPage />, { route: '/reviews' })

    expect(await screen.findByText('Saved here only, not on Airbnb')).toBeInTheDocument()
    expect(screen.queryByText('Posted')).not.toBeInTheDocument()
  })

  it('shows a review Airbnb is hiding, and offers no reply to it', async () => {
    serve(() => [review({ hidden_on_channel: true })])

    renderWithProviders(<ReviewsPage />, { route: '/reviews' })

    expect(await screen.findByText('Hidden on Airbnb until you review the guest')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Reply' })).not.toBeInTheDocument()
  })

  it('shows a queued bot reply with why it waited, and approving posts the words in the box', async () => {
    const user = userEvent.setup()
    const server = serve(() => [
      review({
        rating_value: 8,
        score_label: '8',
        auto_reply: {
          id: 'act_1',
          status: 'proposed',
          is_open: true,
          was_autonomous: false,
          reply: 'Thank you, Alex, it was a pleasure to host you.',
          reasons: [
            { code: 'low_rating', label: 'Scored 8 out of 10, below 9.' },
            { code: 'money_claim', label: 'The stay’s conversation is filed as a money claim.' },
          ],
          outcome: null,
          expires_at: '2026-12-20T10:00:00Z',
          created_at: '2026-12-06T10:00:00Z',
        },
      }),
    ])
    server.on('POST reviews/rev_1/draft/approve', () => ({
      body: { data: review({ response: 'Edited.', has_response: true, reply_status: 'posted' }) },
    }))

    renderWithProviders(<ReviewsPage />, { route: '/reviews' })

    const draft = await screen.findByRole('region', { name: 'Bot draft waiting for approval' })
    expect(within(draft).getByText('Scored 8 out of 10, below 9.')).toBeInTheDocument()
    expect(within(draft).getByText('The stay’s conversation is filed as a money claim.')).toBeInTheDocument()
    // No separate reply box while a draft waits: one reply, decided once.
    expect(screen.queryByRole('button', { name: 'Reply' })).not.toBeInTheDocument()

    const box = within(draft).getByLabelText('Bot draft')
    expect(box).toHaveValue('Thank you, Alex, it was a pleasure to host you.')
    await user.clear(box)
    await user.type(box, 'Thank you, Alex. We have fixed the shower since.')
    await user.click(within(draft).getByRole('button', { name: 'Approve and post' }))

    await waitFor(() => expect(server.callsTo('POST', 'reviews/rev_1/draft/approve')).toHaveLength(1))
    expect(server.callsTo('POST', 'reviews/rev_1/draft/approve')[0]?.body).toEqual({
      reply: 'Thank you, Alex. We have fixed the shower since.',
    })
  })

  it('says when there is no live AI that every draft waits', async () => {
    serve(() => [], settings({ ai_live: false, ai_name: null }))

    renderWithProviders(<ReviewsPage />, { route: '/reviews' })

    expect(await screen.findByText(/No live AI is set up/)).toBeInTheDocument()
  })
})
