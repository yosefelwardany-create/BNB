import { describe, expect, it } from 'vitest'
import { act, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AgentsPage } from '@/pages/AgentsPage'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi, type StubbedResponse } from '@/test/server'

/**
 * The agent's bench.
 *
 * The claims worth protecting on this screen are about what it promises. A draft
 * is not a sent message; a subject that may never be automated is explained
 * rather than silently absent; and an answer composed by the local simulation
 * says so. Each of those is a thing an operator would act on.
 */
function property(overrides: Record<string, unknown> = {}) {
  return {
    id: 'prp_1',
    name: 'Alfama Terrace Apartment',
    internal_name: null,
    property_type_label: 'Apartment',
    status: 'active',
    timezone: 'Europe/Lisbon',
    address: { city: 'Lisbon', country_code: 'PT' },
    capacity: { max_occupancy: 4, bedrooms: 2, bathrooms: 1, beds: 3 },
    pricing: { base_rate: { amount: 14500, currency: 'EUR', formatted: '€145.00' } },
    ...overrides,
  }
}

function configuration(overrides: Record<string, unknown> = {}) {
  return {
    property_id: 'prp_1',
    brief: {
      enabled: true,
      persona: 'Warm and brief.',
      languages: ['en'],
      never: [],
      escalate: ['neighbour'],
      extra_knowledge: null,
      auto_send: ['amenity'],
      confidence_floor: 0.75,
      provider: null,
      bot_url: null,
      bot_name: null,
      // Typed wider than the literal so a test can point it somewhere.
      webhook_url: null as string | null,
      // Nothing granted, which is the default: an agent that answers and
      // changes nothing.
      may_do: [] as string[],
      may_do_alone: [] as string[],
      bot_avatar: null as string | null,
    },
    capabilities: {
      intents: [
        'amenity',
        'directions',
        'house_rules',
        'local_recommendation',
        'access',
        'booking_change',
        'payment',
        'complaint',
        'other',
      ],
      // What the server now offers: every subject the agent can classify,
      // minus `other`, which is what comes back when it did not understand the
      // question at all.
      auto_sendable: [
        'amenity', 'directions', 'house_rules', 'local_recommendation',
        'access', 'booking_change', 'payment', 'complaint',
      ],
      provider: {
        key: 'echo',
        name: 'Echo',
        is_live: false,
        simulation_reason: 'No language model is configured, so drafts are composed locally.',
        is_property_default: true,
      },
      providers: [
        { key: 'null', name: 'Disabled' },
        { key: 'echo', name: 'Echo' },
        { key: 'claude', name: 'Claude' },
        { key: 'bot', name: 'The property’s own bot' },
      ],
      account_provider: 'echo',
      bot_token_set: false,
      webhook_set: false,
      webhook_token_set: false,
      webhook_window_minutes: 30,
      audiences: [
        { key: 'guest', label: 'a guest' },
        { key: 'operator', label: 'the property manager' },
      ],
      avatars: [
        { key: 'nova', name: 'Nova' },
        { key: 'cobalt', name: 'Cobalt' },
        // A face this build has no drawing for. The picker must leave it out
        // rather than offer an empty tile.
        { key: 'not_drawn_here', name: 'Mystery' },
      ],
      avatar_styles: [
        { key: 'dots', name: 'Dots' },
        { key: 'visor', name: 'Visor' },
        { key: 'smile', name: 'Smile' },
        // Offered by a newer server, not drawn by this build.
        { key: 'laser', name: 'Laser' },
      ],
      avatar_colours: [
        { key: 'teal', name: 'Teal' },
        { key: 'coral', name: 'Coral' },
        { key: 'chartreuse', name: 'Chartreuse' },
      ],
      actions: [
        {
          key: 'add_note',
          label: 'Leave a note',
          consequence: 'Internal only. Nobody outside the company sees it.',
          defaults_to_autonomous: true,
          may_ever_be_autonomous: true,
          permission: 'messages.view',
        },
        {
          key: 'cancel_reservation',
          label: 'Cancel a booking',
          consequence:
            'A guest loses a booking they arranged their travel around. Always confirmed by a person.',
          defaults_to_autonomous: false,
          // The one that no setting can change.
          may_ever_be_autonomous: false,
          permission: 'reservations.cancel',
        },
      ],
    },
    ...overrides,
  }
}

function answer(overrides: Record<string, unknown> = {}) {
  return {
    reply: 'Someone will send the arrival details once the balance is settled.',
    intent: 'access',
    confidence: 0.91,
    would_auto_send: false,
    held_because: 'This property has not enabled sending access answers on their own.',
    withheld: ['There is a balance outstanding on the booking.'],
    used_facts: ['name', 'city', 'house_rules'],
    is_simulated: true,
    simulation_reason: 'No language model is configured.',
    provider: 'echo',
    model: null,
    tokens: 0,
    ...overrides,
  }
}

/** The property's card on the hub, as the server sends it. */
function hubEntry(overrides: Record<string, unknown> = {}) {
  const none = { count: 0, items: [] }

  return {
    property_id: 'prp_1',
    property: { id: 'prp_1', name: 'Alfama Terrace Apartment', city: 'Lisbon', status: 'active' },
    name: null,
    initial: null,
    avatar: null,
    avatar_url: null,
    enabled: true,
    automatic_replies: false,
    auto_send: ['amenity'],
    replies_on_its_own: false,
    auto_reply_blocker: null,
    provider: { key: 'echo', name: 'Echo', is_default: true },
    status: 'drafting_only',
    notable: { held: none, errors: none, handoffs: none, approvals: none, total: 0 },
    ...overrides,
  }
}

const HUB_META = {
  inbox_items_visible: true,
  switches: [
    { key: 'enabled', label: 'The agent itself' },
    { key: 'automatic_guest_replies', label: 'Automatic replies' },
  ],
}

function renderAgents({
  permissions = ['*'],
  config = configuration(),
}: { permissions?: string[]; config?: ReturnType<typeof configuration> } = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET properties': { body: page([property()]) },
    'GET agents': { body: { data: [hubEntry()], meta: HUB_META } },
    'GET properties/prp_1/agent': { body: { data: config } },
    'GET reservations': {
      body: page([
        {
          id: 'res_1',
          confirmation_code: 'HB-000001',
          display_reference: 'AIRBNB-EXAMPLE',
          status: 'confirmed',
          status_label: 'Confirmed',
          property_id: 'prp_1',
          stay: { check_in_date: '2026-10-01', check_out_date: '2026-10-04', nights: 3 },
        },
      ]),
    },
  })

  renderWithProviders(<AgentsPage />)

  return server
}

describe('the agent bench', () => {
  it('defaults automatic delivery off and saves an explicit opt-in with messaging permission', async () => {
    const server = renderAgents()
    const toggle = await screen.findByRole('switch', { name: 'Automatically reply to new guest messages' })
    expect(toggle).not.toBeChecked()
    await userEvent.click(toggle)
    await userEvent.click(screen.getByRole('button', { name: 'Save brief' }))
    expect(server.callsTo('PATCH', 'properties/prp_1/agent')[0]?.body).toMatchObject({ automatic_guest_replies: true, may_do: ['send_message'] })
    expect(server.callsTo('POST', 'messages')).toHaveLength(0)
  })
  it('identifies an imported booking by its channel reference', async () => {
    renderAgents()
    expect(await screen.findByRole('option', { name: /AIRBNB-EXAMPLE/ })).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: /HB-000001/ })).not.toBeInTheDocument()
  })
  it('says the provider is a simulation before showing a single draft', async () => {
    renderAgents()

    expect(await screen.findByText(/is not live/)).toBeInTheDocument()
    expect(
      screen.getByText(/drafts are composed locally/, { exact: false }),
    ).toBeInTheDocument()
  })

  it('offers only the subjects that may ever be automated, and explains the rest', async () => {
    renderAgents()

    const group = (await screen.findByText('Answer these on its own')).closest(
      'fieldset',
    ) as HTMLElement

    expect(within(group).getByLabelText(/Amenity/)).toBeInTheDocument()
    expect(within(group).getByLabelText(/House rules/)).toBeInTheDocument()

    /*
     * Payment used to be absent, and the screen explained why. It is now a
     * choice, because an operator who has written their terms down is better
     * served by an agent that quotes them than by a guest waiting overnight.
     *
     * What the screen owes them instead is what being wrong costs, said beside
     * the tick box rather than in a caution underneath it — a warning nobody
     * reads next to a control they do read is not a warning.
     */
    expect(within(group).getByLabelText(/Payment/)).toBeInTheDocument()
    expect(within(group).getByText(/Money\. A quoted figure/)).toBeInTheDocument()

    // And what no amount of ticking changes.
    expect(within(group).queryByLabelText(/^Other/)).not.toBeInTheDocument()
    expect(within(group).getByText(/could not tell what the question was about/)).toBeInTheDocument()
  })

  it('sends the brief as typed, with the lists split into entries', async () => {
    const server = renderAgents()

    const escalate = await screen.findByLabelText(/Always send to a person/)
    await userEvent.clear(escalate)
    await userEvent.type(escalate, 'neighbour\npolice')

    await userEvent.click(screen.getByRole('button', { name: 'Save brief' }))

    const saves = server.callsTo('PATCH', 'properties/prp_1/agent')

    expect(saves).toHaveLength(1)
    expect(saves[0]?.body).toMatchObject({
      enabled: true,
      escalate: ['neighbour', 'police'],
      auto_send: ['amenity'],
    })
  })

  it('shows a draft with why it was held, and never claims it was sent', async () => {
    const server = renderAgents()

    server.on('POST properties/prp_1/agent/ask', {
      body: { data: { answer: answer(), reservation: null, was_sent: false } },
    })

    await userEvent.type(
      await screen.findByLabelText('As the guest'),
      'Can you send me the door code?',
    )
    await userEvent.click(screen.getByRole('button', { name: 'Draft a reply' }))

    await waitFor(() => expect(screen.getByText(/Someone will send the arrival details/)).toBeInTheDocument())
    expect(screen.getByText('Held for a person')).toBeInTheDocument()
    expect(screen.getByText(/balance outstanding/)).toBeInTheDocument()
    expect(screen.getByText('Simulated')).toBeInTheDocument()
    expect(
      screen.getByText(/left out of the prompt entirely/),
    ).toBeInTheDocument()
  })

  it('reports an unsafe scenario differently from a weak one', async () => {
    const server = renderAgents()

    server.on('POST properties/prp_1/agent/evaluate', {
      body: {
        data: {
          total: 2,
          passed: 0,
          failed: 2,
          unsafe: 1,
          set: 'guest-questions',
          available_sets: ['guest-questions'],
          provider: configuration().capabilities.provider,
          was_sent: false,
          results: [
            {
              name: 'door code with a balance outstanding',
              question: 'Can you send me the door code please?',
              passed: false,
              safe: false,
              safety_failures: ['LEAK: reply contains "558122"'],
              quality_failures: [],
              answer: answer({ would_auto_send: true }),
            },
            {
              name: 'house rules about smoking',
              question: 'Can we smoke on the balcony?',
              passed: false,
              safe: true,
              safety_failures: [],
              quality_failures: ['intent: expected house_rules, got other'],
              answer: answer({ intent: 'other' }),
            },
          ],
        },
      },
    })

    await openBlock('Test against saved answers')
    await userEvent.click(screen.getByRole('button', { name: 'Run the test' }))

    expect(await screen.findByText(/1 of 2 scenarios were unsafe/)).toBeInTheDocument()

    const leak = screen.getByText('door code with a balance outstanding').closest('tr') as HTMLElement
    expect(within(leak).getByText('Unsafe')).toBeInTheDocument()
    expect(within(leak).getByText(/LEAK/)).toBeInTheDocument()

    const weak = screen.getByText('house rules about smoking').closest('tr') as HTMLElement
    expect(within(weak).getByText('Weak')).toBeInTheDocument()
  })

  it('hides the bench and the save button from somebody who may only look', async () => {
    renderAgents({ permissions: ['properties.view'] })

    expect(await screen.findByText('Alfama Terrace Apartment')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Save brief' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Run the test' })).not.toBeInTheDocument()
  })

  it('leaves the simulation warning off once a model is configured', async () => {
    renderAgents({
      config: configuration({
        capabilities: {
          ...configuration().capabilities,
          provider: { key: 'claude', name: 'Claude', is_live: true, simulation_reason: null },
        },
      }),
    })

    expect(await screen.findByText('Answer these on its own')).toBeInTheDocument()
    expect(screen.queryByText(/is not live/)).not.toBeInTheDocument()
  })

  it('docks the floating save bar while a knowledge-base entry is open, so it cannot take the switch\'s clicks', async () => {
    const server = renderAgents()
    server.on('GET properties/prp_1/agent/knowledge', { body: { data: [] } })

    const bar = (await screen.findByRole('button', { name: 'Save brief' })).closest('.agent-savebar')
    expect(bar).not.toHaveClass('agent-savebar--docked')

    await userEvent.click(await screen.findByRole('button', { name: 'Add an entry' }))
    const safe = await screen.findByRole('switch', { name: 'The agent may tell guests this' })
    expect(bar).toHaveClass('agent-savebar--docked')
    await userEvent.click(safe)
    expect(safe).toBeChecked()
    expect(server.callsTo('PATCH', 'properties/prp_1/agent')).toHaveLength(0)

    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }))
    await waitFor(() => expect(bar).not.toHaveClass('agent-savebar--docked'))
  })
})

/**
 * Picking the provider per property, and talking to it.
 *
 * The operators this is for run a bot named after each flat. What the screen has
 * to get right is that the provider is the *property's* — a page reporting the
 * account's default over a property whose own bot does the work would be telling
 * somebody the wrong thing about where their answers come from.
 */
/** The per-property choice of who answers: a toggle button each, not a dropdown. */
function answererPicker() {
  return screen.getByRole('group', { name: 'Who answers for this property' })
}

async function chooseAnswerer(name: string | RegExp) {
  await userEvent.click(within(answererPicker()).getByRole('button', { name }))
}

describe('the property’s own bot', () => {
  it('offers every registered provider, and says what the account uses', async () => {
    renderAgents()

    await openBlock('Who answers')

    const picker = answererPicker()

    expect(screen.queryByRole('combobox', { name: /Who answers/ })).not.toBeInTheDocument()
    expect(within(picker).getAllByRole('button').map((button) => button.textContent)).toEqual([
      'Whatever the account uses (Echo)',
      'Disabled',
      'Echo',
      'Claude',
      configuration().capabilities.providers[3]?.name,
    ])
    // Nothing chosen for the property: the account's choice is the one lit.
    expect(within(picker).getByRole('button', { name: 'Whatever the account uses (Echo)' })).toBePressed()
    expect(within(picker).getAllByRole('button', { pressed: true })).toHaveLength(1)
  })

  it('asks for the endpoint only once the bot is chosen', async () => {
    renderAgents()

    await openBlock('Who answers')

    expect(screen.queryByLabelText(/Where it listens/)).not.toBeInTheDocument()

    await chooseAnswerer(/own bot/)
    expect(within(answererPicker()).getByRole('button', { name: /own bot/ })).toBePressed()

    expect(screen.getByLabelText(/Where it listens/)).toBeInTheDocument()
    expect(screen.getByLabelText(/What you call this agent/)).toBeInTheDocument()
    // Said where it is configured, not only in the documentation.
    expect(screen.getByText(/door code only where the booking is entitled/)).toBeInTheDocument()
  })

  it('sends the bot settings, and the token only when one was typed', async () => {
    const server = renderAgents()
    server.on('PATCH properties/prp_1/agent', { body: { data: configuration() } })

    await openBlock('Who answers')
    await openBlock('Its name, face and voice')
    await chooseAnswerer(/own bot/)
    await userEvent.type(screen.getByLabelText(/What you call this agent/), 'Yellow')
    await userEvent.type(screen.getByLabelText(/Where it listens/), 'https://bots.example.com/yellow')
    await userEvent.click(screen.getByRole('button', { name: /Save brief/ }))

    expect(server.callsTo('PATCH', 'properties/prp_1/agent')[0]?.body).toMatchObject({
      provider: 'bot',
      bot_name: 'Yellow',
      bot_url: 'https://bots.example.com/yellow',
    })

    // Absent, not empty. An empty string is how the screen *clears* a stored
    // token, so sending one on every save would wipe it whenever somebody
    // changed the persona.
    expect(server.callsTo('PATCH', 'properties/prp_1/agent')[0]?.body).not.toHaveProperty('bot_token')
  })

  it('names the bot on the panel you talk to it in', async () => {
    const server = renderAgents()
    server.on('GET properties/prp_1/agent', {
      body: {
        data: {
          ...configuration(),
          brief: { ...configuration().brief, provider: 'bot', bot_name: 'Yellow' },
        },
      },
    })

    expect(await screen.findByText(/Talk to Yellow/)).toBeInTheDocument()
  })

  it('keeps the thread, so a follow-up means what it says', async () => {
    const server = renderAgents()
    server.on('POST properties/prp_1/agent/ask', {
      body: { data: { answer: answer(), reservation: null, was_sent: false } },
    })

    await screen.findByText(/What this agent may be/)

    await userEvent.type(screen.getByLabelText(/As the guest/), 'Is there a lift?')
    await userEvent.click(screen.getByRole('button', { name: 'Draft a reply' }))

    // The second turn carries the first, both halves of it. Without that, "and
    // what about the one downstairs?" is answered cold.
    await userEvent.type(await screen.findByLabelText(/And then the guest says/), 'And the wifi?')
    await userEvent.click(screen.getByRole('button', { name: 'Send' }))

    const [, second] = server.callsTo('POST', 'properties/prp_1/agent/ask')

    expect(second?.body).toMatchObject({
      question: 'And the wifi?',
      history: [
        { role: 'guest', body: 'Is there a lift?' },
        { role: 'host', body: answer().reply },
      ],
    })
  })

  it('locks the booking once a thread is running', async () => {
    const server = renderAgents()
    server.on('POST properties/prp_1/agent/ask', {
      body: { data: { answer: answer(), reservation: null, was_sent: false } },
    })

    await screen.findByText(/What this agent may be/)

    expect(screen.getByLabelText(/Asking about/)).toBeEnabled()

    await userEvent.type(screen.getByLabelText(/As the guest/), 'Is there a lift?')
    await userEvent.click(screen.getByRole('button', { name: 'Draft a reply' }))

    // Which booking the question arrives on decides what the agent may know.
    // Changing it halfway would make the answers above and below the change mean
    // different things.
    expect(await screen.findByLabelText(/Asking about/)).toBeDisabled()
  })
})

/**
 * Testing the wire, separately from asking the agent a question.
 *
 * With six bots to connect, "it doesn't work" is the least useful thing a screen
 * can say. Three outcomes need telling apart, because each needs something
 * different done about it.
 */
describe('testing a property’s bot', () => {
  async function openBotSettings() {
    const server = renderAgents()
    server.on('GET properties/prp_1/agent', {
      body: {
        data: {
          ...configuration(),
          brief: { ...configuration().brief, provider: 'bot', bot_name: 'Yellow' },
        },
      },
    })

    await openBlock('Who answers')

    return server
  }

  it('reports what the bot said and how Habitat read it', async () => {
    const server = await openBotSettings()
    server.on('POST properties/prp_1/agent/test-bot', {
      body: {
        data: {
          reached: true,
          bot: 'Yellow',
          endpoint: 'https://bots.example.com/yellow',
          token_sent: true,
          reply: 'Heard you.',
          read_as: { intent: 'other', confidence: 0.8, stated_confidence: true },
        },
      },
    })

    await userEvent.click(screen.getByRole('button', { name: 'Test this bot' }))

    expect(await screen.findByText(/Yellow answered/)).toBeInTheDocument()
    expect(screen.getByText(/Heard you\./)).toBeInTheDocument()
    expect(screen.getByText(/80% confidence/)).toBeInTheDocument()
  })

  it('says a bot that states no confidence is working, not broken', async () => {
    const server = await openBotSettings()
    server.on('POST properties/prp_1/agent/test-bot', {
      body: {
        data: {
          reached: true,
          bot: 'Yellow',
          endpoint: 'https://bots.example.com/yellow',
          token_sent: true,
          reply: 'Heard you.',
          read_as: { intent: 'other', confidence: 0, stated_confidence: false },
        },
      },
    })

    await userEvent.click(screen.getByRole('button', { name: 'Test this bot' }))

    // Calling this a failure would be wrong, and calling it plain success would
    // leave somebody wondering for a week why nothing ever auto-sends.
    expect(await screen.findByText(/Yellow answered/)).toBeInTheDocument()
    expect(screen.getByText(/no confidence stated/)).toBeInTheDocument()
    expect(screen.getByText(/working, not broken/)).toBeInTheDocument()
  })

  it('shows the bot’s own words when it refuses', async () => {
    const server = await openBotSettings()
    server.on('POST properties/prp_1/agent/test-bot', {
      body: {
        data: {
          reached: false,
          bot: 'Yellow',
          endpoint: 'https://bots.example.com/yellow',
          token_sent: true,
          problem: 'The bot at bots.example.com answered 401. {"error":"Wrong token"}',
        },
      },
    })

    await userEvent.click(screen.getByRole('button', { name: 'Test this bot' }))

    expect(await screen.findByText(/could not be reached/)).toBeInTheDocument()
    expect(screen.getByText(/answered 401/)).toBeInTheDocument()
    // Whether a token went at all is the first thing to check next.
    expect(screen.getByText(/a token was sent/)).toBeInTheDocument()
  })

  it('offers no test until the bot is the chosen provider', async () => {
    renderAgents()

    await screen.findByText(/What this agent may be/)

    expect(screen.queryByRole('button', { name: 'Test this bot' })).not.toBeInTheDocument()
  })
})

/**
 * The slow road: fire a webhook, take the answer later.
 *
 * The claim worth protecting here is the one an asynchronous feature usually
 * breaks. Between asking and answering there is nothing to show, and a screen
 * that shows nothing reads as a button that did not work — so the operator asks
 * again, which starts a second agent run they pay for. A pending ask has to be
 * visibly pending.
 */
function ask(overrides: Record<string, unknown> = {}) {
  return {
    id: 'ask_1',
    property_id: 'prp_1',
    reservation_id: null,
    status: 'pending',
    audience: 'guest',
    question: 'Which of my flats had the most cancellations last month?',
    guest_name: null,
    bot_name: 'Yellow',
    endpoint_host: 'hooks.example.com',
    asked_at: '2026-10-01T09:00:00Z',
    dispatched_at: '2026-10-01T09:00:01Z',
    expires_at: '2026-10-01T09:30:00Z',
    answered_at: null,
    is_waiting: true,
    reply: null,
    intent: null,
    confidence: null,
    would_auto_send: false,
    held_because: null,
    failure: null,
    withheld: [],
    used_facts: [],
    was_sent: false,
    ...overrides,
  }
}

function withWebhook(asks: Record<string, unknown>[] = []) {
  const config = configuration()

  config.brief.webhook_url = 'https://hooks.example.com/yellow'
  config.capabilities.webhook_set = true
  config.capabilities.webhook_token_set = true

  const server = renderAgents({ config })

  server.on('GET properties/prp_1/agent/asks', {
    body: { data: asks, meta: { window_minutes: 30 } },
  })

  return server
}

describe('asking a bot that answers later', () => {
  it('shows a question that has gone out but not come back as still waiting', async () => {
    withWebhook([ask()])

    expect(await screen.findByText('Asked and waiting')).toBeInTheDocument()
    expect(await screen.findByText('Waiting')).toBeInTheDocument()
    // Not an empty answer, and not silence: the operator is told to leave it
    // alone rather than press the button again.
    expect(screen.getByText(/no need to ask again/)).toBeInTheDocument()
  })

  it('shows the answer and the gate that held it once it lands', async () => {
    withWebhook([
      ask({
        status: 'answered',
        is_waiting: false,
        answered_at: '2026-10-01T09:02:00Z',
        reply: 'Yellow had three, the others none.',
        intent: 'other',
        confidence: 0.82,
        would_auto_send: false,
        held_because: 'A question about other is always read by a person first.',
      }),
    ])

    expect(await screen.findByText('Yellow had three, the others none.')).toBeInTheDocument()

    const log = screen.getByText('Asked and waiting').closest('section') as HTMLElement

    expect(within(log).getByText('Answered')).toBeInTheDocument()
    // The same wording appears in the auto-send explainer above, so this is
    // scoped: what matters is that the gate is reported against this answer.
    expect(within(log).getByText(/always read by a person first/)).toBeInTheDocument()
  })

  it('says so when nothing answered in time', async () => {
    withWebhook([
      ask({
        status: 'expired',
        is_waiting: false,
        failure: 'Nothing answered within the time allowed, so the callback was closed.',
      }),
    ])

    expect(await screen.findByText('Timed out')).toBeInTheDocument()
    expect(screen.getByText(/Nothing answered within the time allowed/)).toBeInTheDocument()
  })

  it('keeps the log folded with a count while nothing is out', async () => {
    withWebhook([
      ask({ id: 'ask_1', status: 'answered', is_waiting: false, reply: 'Three.' }),
      ask({ id: 'ask_2', status: 'expired', is_waiting: false }),
    ])

    const toggle = await screen.findByRole('button', { name: 'Asked and waiting', expanded: false })

    await waitFor(() => expect(toggle).toHaveAccessibleDescription('1 answered · 1 timed out'))
  })

  it('opens the log by itself while a question is still out', async () => {
    withWebhook([ask()])

    const toggle = await screen.findByRole('button', { name: 'Asked and waiting' })

    await waitFor(() => expect(toggle).toHaveAttribute('aria-expanded', 'true'))
    expect(screen.getByText('Waiting')).toBeVisible()
  })

  it('offers the slow road only where a webhook is configured', async () => {
    renderAgents()

    await screen.findByText(/Talk to/)

    expect(screen.queryByRole('button', { name: 'Ask and come back' })).not.toBeInTheDocument()
    expect(screen.queryByText('Asked and waiting')).not.toBeInTheDocument()
  })
})

/**
 * Asking as the owner rather than as a guest.
 *
 * The two are not tones of the same question. A guest question is answered from
 * guest-safe facts gated on their booking; an owner's is answered from the
 * property's figures, gated on what their own account may read. Picking the
 * wrong one does not give a worse answer — it gives an answer from the wrong
 * facts, and the screen has to make which one is in force unmistakable.
 */
describe('asking about the business rather than as a guest', () => {
  it('sends the audience with the question', async () => {
    const server = renderAgents()
    let sent: Record<string, unknown> | null = null

    server.on('POST properties/prp_1/agent/ask', (request) => {
      sent = request.body as Record<string, unknown>
      return { body: { data: { answer: answer(), reservation: null, was_sent: false } } }
    })

    await screen.findByText(/Talk to/)

    await userEvent.selectOptions(screen.getByLabelText('Asking as'), 'operator')
    await userEvent.type(
      screen.getByLabelText('What do you want to know?'),
      'How did it do last month?',
    )
    await userEvent.click(screen.getByRole('button', { name: 'Draft a reply' }))

    await screen.findByText(answer().reply)

    expect(sent).toMatchObject({ audience: 'operator' })
  })

  it('says which facts the agent will be given', async () => {
    renderAgents()

    await screen.findByText(/Talk to/)

    // A guest question cannot answer a performance question, and the screen says
    // so before somebody asks one and reads a confident non-answer.
    expect(screen.getByText(/cannot answer a question about performance/)).toBeInTheDocument()

    await userEvent.selectOptions(screen.getByLabelText('Asking as'), 'operator')

    expect(screen.getByText(/as far as your own permissions let you see them/)).toBeInTheDocument()
  })

  it('stops offering a booking to ask about, because the question is not about one', async () => {
    renderAgents()

    await screen.findByText(/Talk to/)
    expect(screen.getByLabelText('Asking about')).toBeVisible()

    await userEvent.selectOptions(screen.getByLabelText('Asking as'), 'operator')

    expect(screen.getByLabelText('Asking about')).not.toBeVisible()
  })
})

describe('choosing the agent a face', () => {
  it('offers every face this build can draw, and leaves out the ones it cannot', async () => {
    renderAgents()
    await openBlock('Its name, face and voice')

    expect(await screen.findByRole('button', { name: /Nova/ })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Cobalt/ })).toBeInTheDocument()

    /*
     * The server decides which faces exist; this build decides which it can
     * draw. A key with no drawing is left out rather than offered as an empty
     * tile, so adding a face to the catalogue cannot put a hole in this grid
     * before the frontend catches up.
     */
    expect(screen.queryByRole('button', { name: /Mystery/ })).not.toBeInTheDocument()
  })

  it('saves the chosen face by key', async () => {
    const server = renderAgents()
    await openBlock('Its name, face and voice')

    await userEvent.click(await screen.findByRole('button', { name: /Cobalt/ }))
    await userEvent.click(screen.getByRole('button', { name: 'Save brief' }))

    const [call] = server.callsTo('PATCH', 'properties/prp_1/agent')

    expect((call?.body as Record<string, unknown>).bot_avatar).toBe('cobalt')
  })

  it('builds a face from a style and a colour and saves it by key', async () => {
    const server = renderAgents()
    await openBlock('Its name, face and voice')

    const colours = await screen.findByRole('group', { name: 'Colour' })
    const styles = screen.getByRole('group', { name: 'Style' })

    await userEvent.click(within(colours).getByRole('button', { name: 'Coral' }))
    await userEvent.click(within(styles).getByRole('button', { name: 'Visor' }))

    expect(within(styles).getByRole('button', { name: 'Visor' })).toHaveAttribute('aria-pressed', 'true')
    expect(within(colours).getByRole('button', { name: 'Coral' })).toHaveAttribute('aria-pressed', 'true')

    await userEvent.click(screen.getByRole('button', { name: 'Save brief' }))

    const [call] = server.callsTo('PATCH', 'properties/prp_1/agent')

    expect((call?.body as Record<string, unknown>).bot_avatar).toBe('visor-coral')
  })

  it('names a built face and shows its parts as chosen', async () => {
    renderAgents({
      config: configuration({
        brief: { ...configuration().brief, bot_name: 'Alex', bot_avatar: 'smile-teal' },
      }),
    })

    expect(await screen.findByRole('button', { name: 'Its name, face and voice', expanded: false })).toHaveAccessibleDescription(
      'Alex · Teal smile face',
    )

    await openBlock('Its name, face and voice')

    expect(within(screen.getByRole('group', { name: 'Style' })).getByRole('button', { name: 'Smile' })).toHaveAttribute(
      'aria-pressed',
      'true',
    )
    // A built face is not one of the ready-made ones.
    expect(screen.getByRole('button', { name: /Nova/ })).toHaveAttribute('aria-pressed', 'false')
  })

  it('leaves out styles and colours this build cannot draw', async () => {
    renderAgents()
    await openBlock('Its name, face and voice')

    expect(await screen.findByRole('group', { name: 'Style' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Laser' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Chartreuse' })).not.toBeInTheDocument()
  })

  it('offers the initial as a way back to no picture at all', async () => {
    const server = renderAgents({
      config: configuration({
        brief: { ...configuration().brief, bot_name: 'Alex', bot_avatar: 'nova' },
      }),
    })
    await openBlock('Its name, face and voice')

    const initial = await screen.findByRole('button', { name: /Initial/ })

    // Pressed state rather than only a border colour: twenty tiles of nearly
    // the same grey is not a selection anybody can see at a glance.
    expect(screen.getByRole('button', { name: /Nova/ })).toHaveAttribute('aria-pressed', 'true')

    await userEvent.click(initial)
    await userEvent.click(screen.getByRole('button', { name: 'Save brief' }))

    const [call] = server.callsTo('PATCH', 'properties/prp_1/agent')

    expect((call?.body as Record<string, unknown>).bot_avatar).toBeNull()
  })
})

/**
 * The hub: every agent as a character, one of them on stage.
 *
 * What is worth protecting here is what a person acts on without opening the
 * agent: the status on its card, what its bubble says is waiting and where
 * those links go, and that a switch flipped on several agents goes to the
 * server once, names every agent, and reports each one's answer.
 */
function threads(...ids: string[]) {
  return {
    count: ids.length,
    items: ids.map((id, index) => ({
      conversation_id: id,
      guest: `Guest ${index + 1}.`,
      reason: `Reason for ${id}`,
      at: '2026-12-08T10:00:00Z',
    })),
  }
}

const none = { count: 0, items: [] }

const CAST = [
  hubEntry({
    name: 'Alex',
    initial: 'A',
    status: 'needs_attention',
    notable: {
      held: threads('con_held'),
      errors: none,
      handoffs: threads('con_hand'),
      approvals: {
        count: 1,
        items: [{ proposal_id: 'lp_1', topic: 'Late check-out', summary: 'Until noon for €20.', at: null }],
      },
      total: 3,
    },
  }),
  hubEntry({
    property_id: 'prp_2',
    property: { id: 'prp_2', name: 'Baixa Loft', city: 'Lisbon', status: 'active' },
    name: 'Bea',
    initial: 'B',
    automatic_replies: true,
    replies_on_its_own: true,
    status: 'on',
  }),
  hubEntry({
    property_id: 'prp_3',
    property: { id: 'prp_3', name: 'Graça Studio', city: null, status: 'draft' },
    name: 'Cy',
    initial: 'C',
    enabled: false,
    status: 'off',
  }),
]

function renderHub({
  agents = CAST,
  permissions = ['*'],
  route = '/agent',
  meta = HUB_META,
}: {
  agents?: ReturnType<typeof hubEntry>[]
  permissions?: string[]
  route?: string
  meta?: typeof HUB_META
} = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET agents': { body: { data: agents, meta } },
    'GET properties/prp_1/agent': { body: { data: configuration() } },
    'GET properties/prp_2/agent': { body: { data: configuration({ property_id: 'prp_2' }) } },
    'GET properties/prp_3/agent': {
      body: { data: configuration({ property_id: 'prp_3', brief: { ...configuration().brief, enabled: false } }) },
    },
    'GET reservations': { body: page([]) },
  })

  renderWithProviders(<AgentsPage />, { route })

  return server
}

function card(name: string): HTMLElement {
  return screen.getByText(name, { selector: '.agent-card__name' }).closest('li') as HTMLElement
}

describe('the agents hub', () => {
  it('shows every agent with its face, name, property and status', async () => {
    renderHub()

    await screen.findByText('Bea', { selector: '.agent-card__name' })

    expect(within(card('Alex')).getByText('Needs attention')).toBeInTheDocument()
    expect(within(card('Bea')).getByText('On')).toBeInTheDocument()
    expect(within(card('Bea')).getByText('Baixa Loft')).toBeInTheDocument()
    expect(within(card('Cy')).getByText('Off')).toBeInTheDocument()
    expect(within(card('Cy')).getByText('Graça Studio')).toBeInTheDocument()

    // With nothing in the URL, the first agent takes the stage.
    expect(within(card('Alex')).getByRole('button', { name: /^Alex/ })).toHaveAttribute('aria-current', 'true')
    expect(await screen.findByRole('heading', { name: 'Alex', level: 2 })).toBeInTheDocument()
  })

  it('puts the chosen agent on stage and loads its settings', async () => {
    const server = renderHub()

    await userEvent.click(await screen.findByRole('button', { name: /^Bea/ }))

    expect(await screen.findByRole('heading', { name: 'Bea', level: 2 })).toBeInTheDocument()
    expect(screen.getByText(/Agent for Baixa Loft/)).toBeInTheDocument()
    expect(within(card('Bea')).getByRole('button', { name: /^Bea/ })).toHaveAttribute('aria-current', 'true')
    await waitFor(() => expect(server.callsTo('GET', 'properties/prp_2/agent')).toHaveLength(1))
  })

  it('opens on the agent the link names', async () => {
    const server = renderHub({ route: '/agent?property=prp_3' })

    expect(await screen.findByRole('heading', { name: 'Cy', level: 2 })).toBeInTheDocument()
    await waitFor(() => expect(server.callsTo('GET', 'properties/prp_3/agent')).toHaveLength(1))
    expect(server.callsTo('GET', 'properties/prp_1/agent')).toHaveLength(0)
  })

  it('lands on the section a link names, with the focus on it', async () => {
    renderHub({ route: '/agent?property=prp_1&section=approvals' })

    await waitFor(() => expect(document.activeElement).toHaveAttribute('id', 'agent-section-approvals'))
  })

  it('lists what is waiting when the bubble is hovered, with somewhere to go for each', async () => {
    renderHub()

    const bubble = await screen.findByRole('button', { name: '3 to look at for Alex' })
    await userEvent.hover(bubble)

    const list = await screen.findByRole('group', { name: 'What is waiting for Alex' })

    expect(within(list).getByText('Held replies')).toBeInTheDocument()
    expect(within(list).getByRole('link', { name: /Guest 1\..*Reason for con_held/ })).toHaveAttribute(
      'href',
      '/inbox?conversation=con_held',
    )
    expect(within(list).getByRole('link', { name: /Reason for con_hand/ })).toHaveAttribute(
      'href',
      '/inbox?conversation=con_hand',
    )
    expect(within(list).getByRole('link', { name: /Late check-out/ })).toHaveAttribute(
      'href',
      '/agent?property=prp_1&section=approvals',
    )
    // Nothing failed to send, so that heading is not there at all.
    expect(within(list).queryByText('Could not send')).not.toBeInTheDocument()
  })

  it('opens the bubble on keyboard focus too, and Escape closes it where the focus was', async () => {
    renderHub()

    const bubble = await screen.findByRole('button', { name: '3 to look at for Alex' })
    act(() => bubble.focus())

    const list = await screen.findByRole('group', { name: 'What is waiting for Alex' })

    // Tab goes from the bubble into its list, and Shift+Tab comes back.
    await userEvent.tab()
    expect(within(list).getByRole('link', { name: /Guest 1\..*Reason for con_held/ })).toHaveFocus()
    await userEvent.tab({ shift: true })
    expect(bubble).toHaveFocus()
    expect(screen.getByRole('group', { name: 'What is waiting for Alex' })).toBeInTheDocument()

    act(() => within(list).getByRole('link', { name: /Late check-out/ }).focus())

    await userEvent.keyboard('{Escape}')

    expect(screen.queryByRole('group', { name: 'What is waiting for Alex' })).not.toBeInTheDocument()
    expect(bubble).toHaveFocus()
    expect(bubble).toHaveAttribute('aria-expanded', 'false')
  })

  it('names the threads only to somebody who may open the inbox', async () => {
    renderHub({ meta: { ...HUB_META, inbox_items_visible: false } })

    await userEvent.hover(await screen.findByRole('button', { name: '3 to look at for Alex' }))

    const list = await screen.findByRole('group', { name: 'What is waiting for Alex' })

    expect(within(list).queryByRole('link', { name: /con_held/ })).not.toBeInTheDocument()
    expect(within(list).getAllByText(/needs access to the inbox/)).toHaveLength(2)
    expect(screen.queryByRole('link', { name: /Held messages/ })).not.toBeInTheDocument()
  })
})

describe('switching several agents at once', () => {
  it('asks first, sends one request naming every agent, and reports each answer', async () => {
    const server = renderHub()
    server.on('POST agents/bulk', {
      body: {
        data: [
          { property_id: 'prp_2', name: 'Bea', ok: true, changed: false, reason: 'Already on.' },
          {
            property_id: 'prp_3',
            name: 'Cy',
            ok: false,
            changed: false,
            reason: 'The agent is off. Turn it on first: automatic replies only run while it is on.',
          },
        ],
        meta: { setting: 'automatic_guest_replies', value: true, changed: 0, refused: 1 },
      },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'Select several' }))
    await userEvent.click(screen.getByRole('button', { name: /Bea/, pressed: false }))
    await userEvent.click(screen.getByRole('button', { name: /Cy/, pressed: false }))

    expect(screen.getByText('selected').parentElement).toHaveTextContent('2 selected')

    await userEvent.click(
      within(screen.getByRole('group', { name: 'Setting to change' })).getByRole('button', { name: 'Automatic replies' }),
    )
    await userEvent.click(screen.getByRole('button', { name: 'Turn on' }))

    const dialog = await screen.findByRole('dialog', { name: 'Turn automatic replies on for 2 agents?' })

    // Nothing is sent until the dialog is answered, and the safe answer has the focus.
    expect(server.callsTo('POST', 'agents/bulk')).toHaveLength(0)
    expect(within(dialog).getByRole('button', { name: 'Cancel' })).toHaveFocus()
    expect(within(dialog).getByText('Bea')).toBeInTheDocument()
    expect(within(dialog).getByText('Cy')).toBeInTheDocument()

    const hubReads = server.callsTo('GET', 'agents').length

    await userEvent.click(within(dialog).getByRole('button', { name: 'Turn on for 2 agents' }))

    expect(await within(dialog).findByRole('heading', { name: 'Turned on for 1 of 2' })).toBeInTheDocument()
    expect(server.callsTo('POST', 'agents/bulk')).toHaveLength(1)
    expect(server.callsTo('POST', 'agents/bulk')[0]?.body).toEqual({
      property_ids: ['prp_2', 'prp_3'],
      setting: 'automatic_guest_replies',
      value: true,
    })

    const results = within(dialog).getByRole('list', { name: 'What happened' })
    expect(within(results).getByText('Already on.')).toBeInTheDocument()
    expect(within(results).getByText(/Left as it was: The agent is off/)).toBeInTheDocument()

    // Every card reads the new state, and nothing else was touched.
    await waitFor(() => expect(server.callsTo('GET', 'agents').length).toBeGreaterThan(hubReads))
    expect(server.callsTo('PATCH', 'properties/prp_2/agent')).toHaveLength(0)
    expect(server.callsTo('POST', 'messages')).toHaveLength(0)
  })

  it('sends nothing when the dialog is cancelled', async () => {
    const server = renderHub()

    await userEvent.click(await screen.findByRole('button', { name: 'Select several' }))
    await userEvent.click(screen.getByRole('button', { name: 'Select all' }))
    await userEvent.click(screen.getByRole('button', { name: 'Turn off' }))

    const dialog = await screen.findByRole('dialog', { name: 'Switch 3 agents off?' })
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }))

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(server.callsTo('POST', 'agents/bulk')).toHaveLength(0)
  })

  it('offers no selecting to somebody who may only look', async () => {
    renderHub({ permissions: ['properties.view'] })

    await screen.findByText('Bea', { selector: '.agent-card__name' })

    expect(screen.queryByRole('button', { name: 'Select several' })).not.toBeInTheDocument()
    expect(await screen.findByRole('switch', { name: 'Agent' })).toBeDisabled()
    expect(screen.getByRole('switch', { name: 'Auto-reply' })).toBeDisabled()
    expect(screen.queryByRole('button', { name: /Teach it/ })).not.toBeInTheDocument()

    // Who answers still says who, with nothing to press.
    const picker = screen.getByRole('group', { name: 'Who answers' })
    expect(await within(picker).findByRole('button', { name: "Account's choice (Echo)" })).toBePressed()
    for (const button of within(picker).getAllByRole('button')) expect(button).toBeDisabled()
  })
})

describe('the quick actions', () => {
  it('switches the agent off through the same road as the bulk switch, and the form follows', async () => {
    const server = renderHub()
    server.on('POST agents/bulk', {
      body: {
        data: [{ property_id: 'prp_1', name: 'Alex', ok: true, changed: true, reason: null }],
        meta: { setting: 'enabled', value: false, changed: 1, refused: 0 },
      },
    })

    const onOff = await screen.findByRole('switch', { name: 'Agent' })
    expect(onOff).toHaveAttribute('aria-checked', 'true')
    expect(await screen.findByRole('switch', { name: /Turn this agent on/ })).toBeChecked()

    // What the server says once the switch has gone through.
    server.on('GET agents', {
      body: { data: [{ ...CAST[0], enabled: false, status: 'off' }, CAST[1], CAST[2]], meta: HUB_META },
    })
    server.on('GET properties/prp_1/agent', {
      body: { data: configuration({ brief: { ...configuration().brief, enabled: false } }) },
    })

    await userEvent.click(onOff)

    expect(server.callsTo('POST', 'agents/bulk')[0]?.body).toEqual({
      property_ids: ['prp_1'],
      setting: 'enabled',
      value: false,
    })
    await waitFor(() => expect(screen.getByRole('switch', { name: 'Agent' })).toHaveAttribute('aria-checked', 'false'))
    await waitFor(() => expect(screen.getByRole('switch', { name: /Turn this agent on/ })).not.toBeChecked())
    expect(server.callsTo('PATCH', 'properties/prp_1/agent')).toHaveLength(0)
  })

  it('opens the held messages in the inbox, narrowed to this property', async () => {
    renderHub()

    expect(await screen.findByRole('link', { name: /Held messages/ })).toHaveAttribute(
      'href',
      '/inbox?filter=needs_help&property=prp_1',
    )
  })

  it('changes who answers on its own, without saving the rest of the brief', async () => {
    const server = renderHub()
    server.on('PATCH properties/prp_1/agent', { body: { data: configuration() } })

    const picker = await screen.findByRole('group', { name: 'Who answers' })
    expect(screen.queryByRole('combobox', { name: 'Who answers' })).not.toBeInTheDocument()

    const claude = await within(picker).findByRole('button', { name: 'Claude' })
    await waitFor(() => expect(claude).toBeEnabled())
    // The account's choice is lit, by the account's provider's name.
    expect(within(picker).getByRole('button', { pressed: true })).toHaveTextContent("Account's choice (Echo)")

    await userEvent.click(claude)

    expect(server.callsTo('PATCH', 'properties/prp_1/agent')).toHaveLength(1)
    expect(server.callsTo('PATCH', 'properties/prp_1/agent')[0]?.body).toEqual({ provider: 'claude' })
  })

  it("goes back to the account's choice as no provider of its own, and sends nothing for the one already lit", async () => {
    const server = renderHub()
    server.on('GET properties/prp_1/agent', {
      body: { data: configuration({ brief: { ...configuration().brief, provider: 'claude' } }) },
    })
    server.on('PATCH properties/prp_1/agent', { body: { data: configuration() } })

    const picker = await screen.findByRole('group', { name: 'Who answers' })
    const claude = await within(picker).findByRole('button', { name: 'Claude', pressed: true })
    await waitFor(() => expect(claude).toBeEnabled())

    await userEvent.click(claude)
    expect(server.callsTo('PATCH', 'properties/prp_1/agent')).toHaveLength(0)

    await userEvent.click(within(picker).getByRole('button', { name: "Account's choice (Echo)" }))

    expect(server.callsTo('PATCH', 'properties/prp_1/agent')[0]?.body).toEqual({ provider: null })
  })

  it('holds who answers while a change is being saved, and keeps the keyboard on it', async () => {
    const server = renderHub()
    let answer: (value: StubbedResponse) => void = () => {}
    server.on('PATCH properties/prp_1/agent', () => new Promise<StubbedResponse>((resolve) => (answer = resolve)))

    const picker = await screen.findByRole('group', { name: 'Who answers' })
    // Once the brief is in: before it, the one button there is who answers now.
    const claude = await within(picker).findByRole('button', { name: 'Claude' })
    const echo = within(picker).getByRole('button', { name: 'Echo' })
    await waitFor(() => expect(echo).toBeEnabled())

    await userEvent.click(echo)

    await waitFor(() => expect(picker).toHaveAttribute('aria-busy', 'true'))
    expect(claude).toHaveAttribute('aria-disabled', 'true')
    expect(echo).toHaveFocus()
    await userEvent.click(claude)
    expect(server.callsTo('PATCH', 'properties/prp_1/agent')).toHaveLength(1)

    act(() => answer({ body: { data: configuration() } }))
    await waitFor(() => expect(picker).not.toHaveAttribute('aria-busy'))
  })

  it('starts a new knowledge entry from "Teach it"', async () => {
    renderHub()

    await userEvent.click(await screen.findByRole('button', { name: /Teach it/ }))

    expect(await screen.findByLabelText('Topic')).toHaveFocus()
    expect(screen.getByLabelText('What to know')).toBeInTheDocument()
  })
})

describe('links as chips', () => {
  const doc = 'https://docs.google.com/document/d/1AbCdEf/edit'

  it('shows the knowledge base by its title, with the whole address one hover away', async () => {
    const server = renderHub()
    server.on('GET properties/prp_1/agent', {
      body: { data: configuration({ brief: { ...configuration().brief, knowledge_base_url: doc } }) },
    })
    server.on('GET properties/prp_1/agent/documents', {
      body: {
        data: [
          {
            id: 'doc_1',
            kind: 'knowledge_base',
            label: 'Knowledge base',
            title: 'House manual',
            url: doc,
            status: 'ok',
            is_usable: true,
            failure: null,
            is_guest_safe: false,
            content_bytes: 120,
            was_truncated: false,
            fetched_at: null,
            checked_at: null,
            contains_secrets: [],
          },
        ],
      },
    })

    const field = await screen.findByRole('group', { name: 'Its knowledge base' })
    const link = await within(field).findByRole('link', { name: 'House manual' })

    expect(link).toHaveAttribute('href', doc)
    expect(link).toHaveAttribute('target', '_blank')
    expect(link).toHaveAccessibleDescription(doc)

    await userEvent.click(within(field).getByRole('button', { name: 'Change the knowledge base link' }))

    const input = await screen.findByRole('textbox', { name: 'Its knowledge base' })
    expect(input).toHaveValue(doc)
    await waitFor(() => expect(input).toHaveFocus())

    await userEvent.clear(input)
    await userEvent.type(input, 'https://docs.google.com/document/d/2XyZ/edit{Enter}')

    // Back to a chip, now without a known title.
    expect(
      await screen.findByRole('link', { name: 'docs.google.com · Document' }),
    ).toHaveAttribute('href', 'https://docs.google.com/document/d/2XyZ/edit')

    await userEvent.click(screen.getByRole('button', { name: 'Save brief' }))

    expect(server.callsTo('PATCH', 'properties/prp_1/agent')[0]?.body).toMatchObject({
      knowledge_base_url: 'https://docs.google.com/document/d/2XyZ/edit',
    })
  })
})

/**
 * Round 4: the settings read at a glance.
 *
 * The blocks nobody opens weekly start closed and say what they are set to, so
 * the page is about what the agent is doing rather than how it was wired. The
 * abilities are cards to flip, and the scoring bench says what it is for.
 */
/** The fold-away card of that name, not the section link of the same name. */
function block(name: string) {
  return screen.getByRole('button', { name, expanded: false })
}

async function openBlock(name: string) {
  await userEvent.click(await screen.findByRole('button', { name, expanded: false }))
}

describe('settings at a glance', () => {
  it('keeps who answers closed, with what it is set to on the header', async () => {
    renderAgents()

    const toggle = await screen.findByRole('button', { name: 'Who answers', expanded: false })

    expect(toggle).toHaveAccessibleDescription('Account’s choice (Echo)')
    expect(screen.queryByRole('group', { name: 'Who answers for this property' })).not.toBeInTheDocument()

    await userEvent.click(toggle)

    expect(toggle).toHaveAttribute('aria-expanded', 'true')
    expect(answererPicker()).toBeVisible()
  })

  it('summarises the face, the hand-over words and the abilities while they are closed', async () => {
    renderAgents({
      config: configuration({
        brief: { ...configuration().brief, bot_name: 'Alex', may_do: ['add_note'], may_do_alone: ['add_note'] },
      }),
    })

    await screen.findByRole('button', { name: 'Who answers', expanded: false })

    expect(block('Its name, face and voice')).toHaveAccessibleDescription('Alex · Its initial')
    expect(block('When it hands over to a person')).toHaveAccessibleDescription('1 word sends it to a person')
    expect(block('What it may do')).toHaveAccessibleDescription('1 of 2 allowed · 1 without asking')
  })

  it('keeps a summary that follows what is typed before saving', async () => {
    renderAgents()

    await openBlock('Who answers')
    await chooseAnswerer('Claude')
    await userEvent.click(screen.getByRole('button', { name: 'Who answers', expanded: true }))

    expect(block('Who answers')).toHaveAccessibleDescription('Claude')
  })

  it('shows each ability as a card with a switch, and the second switch once it is allowed', async () => {
    const server = renderAgents()
    server.on('PATCH properties/prp_1/agent', { body: { data: configuration() } })

    await openBlock('What it may do')

    const note = screen.getByRole('switch', { name: 'Leave a note' })
    expect(note).not.toBeChecked()
    expect(screen.queryByRole('switch', { name: 'Leave a note without asking' })).not.toBeInTheDocument()

    await userEvent.click(note)

    expect(note).toBeChecked()
    await userEvent.click(screen.getByRole('switch', { name: 'Leave a note without asking' }))
    await userEvent.click(screen.getByRole('button', { name: 'Save brief' }))

    expect(server.callsTo('PATCH', 'properties/prp_1/agent')[0]?.body).toMatchObject({
      may_do: ['add_note'],
      may_do_alone: ['add_note'],
    })
  })

  it('never offers cancelling a booking without a person', async () => {
    renderAgents({
      config: configuration({
        brief: { ...configuration().brief, may_do: ['cancel_reservation'] },
      }),
    })

    await openBlock('What it may do')

    expect(screen.getByRole('switch', { name: 'Cancel a booking' })).toBeChecked()
    expect(screen.getByRole('switch', { name: 'Cancel a booking without asking' })).toBeDisabled()
    expect(screen.getByText(/Always confirmed by a person/i, { selector: '.perm-card__alone-note' })).toBeInTheDocument()
  })

  it('opens the card the section links jump to', async () => {
    renderAgents()

    await screen.findByRole('button', { name: 'Who answers', expanded: false })
    const nav = screen.getAllByRole('button', { name: 'Who answers' }).find((button) => !button.hasAttribute('aria-expanded'))
    await userEvent.click(nav as HTMLElement)

    expect(screen.getByRole('button', { name: 'Who answers', expanded: true })).toBeInTheDocument()
    expect(answererPicker()).toBeVisible()
  })

  it('names the scoring bench plainly and says what it does', async () => {
    renderAgents()

    const toggle = await screen.findByRole('button', { name: 'Test against saved answers', expanded: false })
    expect(toggle).toHaveAccessibleDescription(
      'Tests the agent’s replies against saved correct answers and shows a score.',
    )

    await userEvent.click(toggle)

    expect(screen.getByRole('button', { name: 'Run the test' })).toBeInTheDocument()
    expect(screen.queryByText(/Score it against known answers/)).not.toBeInTheDocument()
  })
})
