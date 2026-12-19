import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { ReviewsPage } from '@/pages/ReviewsPage'
import { Toaster } from '@/components/Toaster'
import type { ChannelReview, ReplyMode, ReviewSettings, ReviewSettingsProperty } from '@/api/reviews'
import { REPLY_MODES } from '@/api/reviews'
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
 *
 * "Which properties" is one line that opens onto a row per property: whether
 * it is included, where a reply goes, and the bot's mode, changed one row at
 * a time or for every included property at once. Nothing turns the bot on
 * without a person choosing it, and Automatic on several asks first.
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

function serve(reviews: () => ChannelReview[], current: ReviewSettings | (() => ReviewSettings) = settings()) {
  return stubApi({
    'GET auth/me': { body: session({ permissions: PERMISSIONS }) },
    'GET properties': { body: page([]) },
    'GET review-settings': () => ({ body: { data: typeof current === 'function' ? current() : current } }),
    'GET reviews/summary': { body: SUMMARY },
    'GET reviews': () => ({ body: page(reviews()) }),
  })
}

const HOSTEX = [{ channel: 'hostex', name: 'Hostex', reads_reviews: true, posts_replies: false }]
const CHANNEX = [{ channel: 'channex', name: 'Channex', reads_reviews: true, posts_replies: true }]

function property(id: string, name: string, overrides: Partial<ReviewSettingsProperty> = {}): ReviewSettingsProperty {
  return { id, name, selected: true, reply_mode: 'off', reply_mode_since: null, channels: CHANNEX, ...overrides }
}

/**
 * The settings as the server keeps them. Each property's mode endpoint changes
 * that one property and answers with the whole of the settings, as the real
 * one does; the properties named in `failing` answer with an error instead.
 */
function serveModes(initial: ReviewSettings, failing: string[] = []) {
  let current = initial
  const server = serve(() => [review()], () => current)

  for (const { id } of initial.properties) {
    server.on(`PUT review-settings/properties/${id}`, (call) => {
      if (failing.includes(id)) return { status: 500, body: { message: 'Server error' } }

      const { mode } = call.body as { mode: ReplyMode }
      current = {
        ...current,
        properties: current.properties.map((item) => (item.id === id ? { ...item, reply_mode: mode } : item)),
      }

      return { body: { data: current } }
    })
  }

  return server
}

/** Two of three properties included, and the bot off on all three. */
function twoOfThree(): ReviewSettings {
  return settings({
    property_ids: ['prp_1', 'prp_2'],
    properties: [
      property('prp_2', 'Garden Studio', { channels: HOSTEX }),
      property('prp_1', 'Harbour Loft'),
      property('prp_3', 'Lighthouse Cabin', { selected: false }),
    ],
  })
}

function modeIn(region: HTMLElement, name: string): HTMLElement {
  return within(region).getByRole('group', { name: `Bot replies for ${name}` })
}

function pressedIn(group: HTMLElement): string | null {
  return within(group).getByRole('button', { pressed: true }).textContent
}

/** The settings region, opened if it is folded away. */
async function openChoice(user: ReturnType<typeof userEvent.setup>): Promise<HTMLElement> {
  const choice = await screen.findByRole('region', { name: 'Which properties' })
  const toggle = within(choice).getByRole('button', { name: /^Which properties/ })
  if (toggle.getAttribute('aria-expanded') === 'false') await user.click(toggle)

  return choice
}

/** The mode to set on every included property: a toggle button each, none lit until picked. */
function applyModes(choice: HTMLElement): HTMLElement {
  return within(choice).getByRole('group', { name: 'Apply to all' })
}

async function applyToAll(user: ReturnType<typeof userEvent.setup>, choice: HTMLElement, mode: ReplyMode) {
  const label = REPLY_MODES.find((option) => option.value === mode)?.short ?? mode
  await user.click(within(applyModes(choice)).getByRole('button', { name: label }))
  expect(within(applyModes(choice)).getByRole('button', { name: label })).toBePressed()
  await user.click(within(choice).getByRole('button', { name: 'Apply' }))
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

    // One property at a time needs no second question.
    await user.click(within(modeIn(choice, 'Harbour Loft')).getByRole('button', { name: 'Auto' }))
    await waitFor(() => expect(server.callsTo('PUT', 'review-settings/properties/prp_1')).toHaveLength(1))
    await waitFor(() => expect(pressedIn(modeIn(choice, 'Harbour Loft'))).toBe('Auto'))
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument()
    // What each mode does is said where it is chosen, not on a line per row.
    expect(within(modeIn(choice, 'Harbour Loft')).getByRole('button', { name: 'Auto' })).toHaveAttribute(
      'title',
      'Posts on its own only when nothing about the stay looks wrong. Anything else waits for a person.',
    )
  })

  it('lists one compact row per property: included, where a reply goes, and its bot replies', async () => {
    const user = userEvent.setup()
    serve(
      () => [],
      settings({
        properties: [
          property('prp_2', 'Garden Studio', { channels: HOSTEX }),
          property('prp_1', 'Harbour Loft', { reply_mode: 'draft' }),
          property('prp_3', 'Lighthouse Cabin', { reply_mode: 'automatic', channels: [] }),
        ],
      }),
    )

    renderWithProviders(<ReviewsPage />, { route: '/reviews' })
    const choice = await openChoice(user)

    const rows = within(choice).getAllByRole('row').slice(1)
    expect(rows).toHaveLength(3)
    // One checkbox and one switch a row, nothing stacked beneath it.
    for (const row of rows) {
      expect(within(row).getAllByRole('checkbox')).toHaveLength(1)
      expect(within(row).getAllByRole('group')).toHaveLength(1)
    }

    const [garden, harbour, lighthouse] = rows as [HTMLElement, HTMLElement, HTMLElement]
    expect(within(garden).getByRole('checkbox', { name: 'Garden Studio' })).toBeChecked()
    expect(within(garden).getByText('Hostex: saved here only')).toBeInTheDocument()
    expect(pressedIn(modeIn(garden, 'Garden Studio'))).toBe('Off')

    expect(within(harbour).getByText('Channex: posted there')).toBeInTheDocument()
    expect(pressedIn(modeIn(harbour, 'Harbour Loft'))).toBe('Draft')

    expect(within(lighthouse).getByText('No channel connected')).toBeInTheDocument()
    expect(pressedIn(modeIn(lighthouse, 'Lighthouse Cabin'))).toBe('Auto')

    // One legend under the table instead of a line under every row.
    expect(within(choice).getByText(/it writes a reply for a person to approve/)).toBeInTheDocument()
    expect(within(choice).queryByText('The bot does not answer reviews here.')).not.toBeInTheDocument()
  })

  it('saves only the property whose mode was changed', async () => {
    const user = userEvent.setup()
    const server = serveModes(settings())

    renderWithProviders(<ReviewsPage />, { route: '/reviews' })
    const choice = await openChoice(user)

    await user.click(within(modeIn(choice, 'Garden Studio')).getByRole('button', { name: 'Draft' }))

    await waitFor(() => expect(pressedIn(modeIn(choice, 'Garden Studio'))).toBe('Draft'))
    expect(server.callsTo('PUT', 'review-settings/properties/prp_2').map((call) => call.body)).toEqual([
      { mode: 'draft' },
    ])
    expect(server.callsTo('PUT', 'review-settings/properties/prp_1')).toHaveLength(0)
    expect(server.callsTo('PUT', 'review-settings/properties')).toHaveLength(0)
    expect(pressedIn(modeIn(choice, 'Harbour Loft'))).toBe('Off')

    // Choosing the mode already in force sends nothing.
    await user.click(within(modeIn(choice, 'Garden Studio')).getByRole('button', { name: 'Draft' }))
    expect(server.callsTo('PUT', 'review-settings/properties/prp_2')).toHaveLength(1)
  })

  it('applies Draft to every included property, leaves the rest, and says so once', async () => {
    const user = userEvent.setup()
    const server = serveModes(twoOfThree())

    renderWithProviders(
      <>
        <Toaster />
        <ReviewsPage />
      </>,
      { route: '/reviews' },
    )
    const choice = await openChoice(user)

    // Nothing is picked until somebody picks it: every mode a button, none lit.
    expect(within(choice).queryByRole('combobox')).not.toBeInTheDocument()
    expect(within(applyModes(choice)).getAllByRole('button').map((button) => button.textContent)).toEqual([
      'Off',
      'Draft',
      'Auto',
    ])
    expect(within(applyModes(choice)).queryByRole('button', { pressed: true })).not.toBeInTheDocument()
    expect(within(choice).getByRole('button', { name: 'Apply' })).toBeDisabled()

    await applyToAll(user, choice, 'draft')

    expect(await screen.findByText('Bot replies: Draft for approval on 2 properties')).toBeInTheDocument()
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument()
    expect(server.callsTo('PUT', 'review-settings/properties/prp_2').map((call) => call.body)).toEqual([
      { mode: 'draft' },
    ])
    expect(server.callsTo('PUT', 'review-settings/properties/prp_1').map((call) => call.body)).toEqual([
      { mode: 'draft' },
    ])
    // Left out of the selection, so left alone.
    expect(server.callsTo('PUT', 'review-settings/properties/prp_3')).toHaveLength(0)

    expect(pressedIn(modeIn(choice, 'Garden Studio'))).toBe('Draft')
    expect(pressedIn(modeIn(choice, 'Harbour Loft'))).toBe('Draft')
    expect(pressedIn(modeIn(choice, 'Lighthouse Cabin'))).toBe('Off')
    // Done, so nothing is lit for the next one.
    expect(within(applyModes(choice)).queryByRole('button', { pressed: true })).not.toBeInTheDocument()
    expect(within(choice).getByRole('button', { name: 'Apply' })).toBeDisabled()
  })

  it('asks before turning Automatic on for several properties, and changes nothing if cancelled', async () => {
    const user = userEvent.setup()
    const server = serveModes(settings())

    renderWithProviders(<ReviewsPage />, { route: '/reviews' })
    const choice = await openChoice(user)

    await applyToAll(user, choice, 'automatic')

    const confirm = await within(choice).findByRole('alertdialog', { name: 'Turn on automatic replies' })
    expect(confirm).toHaveTextContent('Turn on Automatic bot replies for 2 properties?')
    expect(within(confirm).getByRole('button', { name: 'Cancel' })).toHaveFocus()

    await user.click(within(confirm).getByRole('button', { name: 'Cancel' }))

    expect(within(choice).queryByRole('alertdialog')).not.toBeInTheDocument()
    expect(server.callsTo('PUT', 'review-settings/properties/prp_1')).toHaveLength(0)
    expect(server.callsTo('PUT', 'review-settings/properties/prp_2')).toHaveLength(0)
    expect(pressedIn(modeIn(choice, 'Garden Studio'))).toBe('Off')
    expect(pressedIn(modeIn(choice, 'Harbour Loft'))).toBe('Off')

    // Asked again and agreed to, it goes ahead.
    await user.click(within(choice).getByRole('button', { name: 'Apply' }))
    await user.click(
      within(await within(choice).findByRole('alertdialog')).getByRole('button', { name: 'Turn on for 2 properties' }),
    )
    // The question went with its buttons: the keyboard is back on the choice.
    expect(within(applyModes(choice)).getByRole('button', { name: 'Auto' })).toHaveFocus()

    await waitFor(() => expect(pressedIn(modeIn(choice, 'Harbour Loft'))).toBe('Auto'))
    expect(pressedIn(modeIn(choice, 'Garden Studio'))).toBe('Auto')
    expect(server.callsTo('PUT', 'review-settings/properties/prp_1').map((call) => call.body)).toEqual([
      { mode: 'automatic' },
    ])
  })

  it('names a property that could not be changed, and keeps the ones that were', async () => {
    const user = userEvent.setup()
    const server = serveModes(settings(), ['prp_1'])

    renderWithProviders(
      <>
        <Toaster />
        <ReviewsPage />
      </>,
      { route: '/reviews' },
    )
    const choice = await openChoice(user)

    await applyToAll(user, choice, 'draft')

    expect(await screen.findByText('Bot replies: Draft for approval on 1 of 2 properties')).toBeInTheDocument()
    expect(within(choice).getByRole('alert')).toHaveTextContent('Not changed: Harbour Loft (Server error).')
    await waitFor(() => expect(pressedIn(modeIn(choice, 'Garden Studio'))).toBe('Draft'))
    expect(pressedIn(modeIn(choice, 'Harbour Loft'))).toBe('Off')
    // What saved is read back from the server rather than assumed.
    await waitFor(() => expect(server.callsTo('GET', 'review-settings').length).toBeGreaterThan(1))
  })

  it('folds the choice into one line once it is made, saying what is chosen', async () => {
    const user = userEvent.setup()
    serve(
      () => [review()],
      settings({
        property_ids: ['prp_1', 'prp_2', 'prp_3'],
        properties: [
          property('prp_2', 'Garden Studio', { reply_mode: 'draft' }),
          property('prp_1', 'Harbour Loft'),
          property('prp_3', 'Lighthouse Cabin'),
          // Left out, so its mode answers nothing and is not counted.
          property('prp_4', 'Mill House', { selected: false, reply_mode: 'automatic' }),
          property('prp_5', 'Orchard Barn', { selected: false }),
        ],
      }),
    )

    renderWithProviders(<ReviewsPage />, { route: '/reviews' })

    const choice = await screen.findByRole('region', { name: 'Which properties' })
    const toggle = within(choice).getByRole('button', { name: /^Which properties/ })
    expect(toggle).toHaveAttribute('aria-expanded', 'false')
    expect(toggle).toHaveTextContent('Which properties · 3 of 5 · bot replies: 1 draft')
    // The reviews come first.
    expect(within(choice).queryByRole('table')).not.toBeInTheDocument()
    expect(await screen.findByText('Bright flat with a lovely view of the harbour.')).toBeInTheDocument()

    await user.click(toggle)

    expect(toggle).toHaveAttribute('aria-expanded', 'true')
    expect(within(choice).getAllByRole('row')).toHaveLength(6)
    expect(within(choice).getByRole('checkbox', { name: 'Mill House' })).not.toBeChecked()

    await user.click(toggle)
    expect(within(choice).queryByRole('table')).not.toBeInTheDocument()
  })

  it('includes every property again from the box at the head of the table', async () => {
    const user = userEvent.setup()
    const server = serve(
      () => [],
      settings({
        property_ids: ['prp_1'],
        properties: [property('prp_2', 'Garden Studio', { selected: false }), property('prp_1', 'Harbour Loft')],
      }),
    )
    server.on('PUT review-settings/properties', () => ({ body: { data: settings() } }))

    renderWithProviders(<ReviewsPage />, { route: '/reviews' })
    const choice = await openChoice(user)

    const all = within(choice).getByRole('checkbox', { name: 'All properties' })
    expect(all).toBePartiallyChecked()

    await user.click(all)

    await waitFor(() => expect(all).toBeChecked())
    expect(server.callsTo('PUT', 'review-settings/properties')[0]?.body).toEqual({ property_ids: [] })
    expect(within(choice).getByRole('button', { name: /^Which properties/ })).toHaveTextContent('Every property')
    // None chosen would read as every one, so it cannot be unticked to none.
    expect(all).toBeDisabled()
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
