import { describe, expect, it } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InboxPage } from '@/pages/InboxPage'
import type { AgentPauseState, Conversation, InquiryAnswerState, Property, Reservation } from '@/api/types'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'

/**
 * The inbox and the agent: each row says where the guest is booked and which
 * agent answers them; a thread says when the agent is paused for its guest,
 * why, and lets a person let it answer again or pause it; an answered
 * inquiry leaves "To act on", and a special offer is in the header.
 */
const PROPERTY = {
  id: 'prp_1',
  name: 'Casa Example',
  timezone: 'UTC',
  agent: { name: 'Alex', initial: 'A', avatar: null, avatar_url: null, enabled: true, can_answer: true },
} as unknown as Property

const REVIEW_RISK: AgentPauseState = {
  paused: true,
  reasons: [
    {
      kind: 'topic',
      key: 'review_risk',
      label: 'Review risk',
      detail: 'Threatens a one-star review',
      text: 'Review risk: Threatens a one-star review',
      since: '2030-01-09T10:00:00+00:00',
    },
    {
      kind: 'handoff',
      key: 'handoff',
      label: 'Handed to a person',
      detail: 'The guest asked for a person.',
      text: 'Handed to a person: The guest asked for a person.',
      since: '2030-01-09T10:05:00+00:00',
    },
  ],
  since: '2030-01-09T10:00:00+00:00',
  resumed: null,
  answers_on_its_own: true,
}

const ANSWERING: AgentPauseState = {
  paused: false,
  reasons: [],
  since: null,
  resumed: { at: '2030-01-09T11:00:00+00:00', by: 'Ana Example' },
  answers_on_its_own: true,
}

function inquiry(answer: Partial<InquiryAnswerState> = {}, status = 'inquiry'): Reservation {
  return {
    id: 'res_1',
    confirmation_code: 'HB-000036',
    status,
    status_label: status === 'inquiry' ? 'Inquiry' : 'Pre-approved',
    status_colour: 'sky',
    source: 'channex',
    currency: 'CAD',
    property_id: 'prp_1',
    stay: { check_in_date: '2030-02-01', check_out_date: '2030-02-04', nights: 3 },
    inquiry_answer: { sent: null, can_preapprove: true, can_offer: true, reason: null, ...answer },
  } as unknown as Reservation
}

function renderInbox({
  thread = {},
  rows = [conversation()],
  permissions = ['messages.view', 'messages.send', 'properties.update'],
}: {
  thread?: Partial<Conversation>
  rows?: Conversation[]
  permissions?: string[]
} = {}) {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations/summary': { body: { data: {} } },
    'GET conversations': { body: page(rows) },
    'GET conversations/con_1': {
      body: { data: conversation({ property: PROPERTY, messages: [message()], reservation: null, ...thread }) },
    },
    'GET conversations/con_1/scheduled': { body: { data: [] } },
    'GET conversations/con_1/reply-suggestions': { body: { data: null } },
    'GET reservations/res_1/alteration-requests': { body: { data: [] } },
    'POST conversations/con_1/agent-resume': { body: { data: { ...REVIEW_RISK, paused: false, reasons: [] } } },
    'POST conversations/con_1/agent-pause': { body: { data: REVIEW_RISK } },
  })

  renderWithProviders(<InboxPage />)

  return server
}

describe('the list: where the guest is and who answers them', () => {
  it('shows the room and the agent’s face and name on each row', async () => {
    renderInbox({
      rows: [
        conversation({
          room: { name: 'Grey room', kind: 'listing' },
          agent: { name: 'Alex', initial: 'A', avatar: null, avatar_url: null, enabled: true },
        }),
        conversation({
          id: 'con_2',
          title: 'Rowan Example',
          room: { name: 'Casa Example', kind: 'property' },
          agent: { name: 'Sol', initial: 'S', avatar: null, avatar_url: null, enabled: false },
        }),
      ],
    })

    const list = await screen.findByRole('complementary')
    const grey = await within(list).findByTitle('Room: Grey room')
    expect(grey).toHaveTextContent('Grey room')
    expect(within(list).getByTitle('Answered by Alex')).toHaveTextContent('AAlex')
    expect(within(list).getByTitle('Property: Casa Example')).toBeInTheDocument()
    expect(within(list).getByTitle('Sol is switched off for this property')).toHaveTextContent('(switched off)')
  })

  it('leaves the line out when the thread is on no property', async () => {
    renderInbox({ rows: [conversation({ room: null, agent: null })] })

    const list = await screen.findByRole('complementary')
    await within(list).findByText('Marta Silva — Arrival on Friday')
    expect(list.querySelector('.inbox-where')).toBeNull()
  })
})

describe('the agent paused for one guest', () => {
  it('says why and since when, and lets it answer again after a confirmation', async () => {
    const user = userEvent.setup()
    const server = renderInbox({ thread: { agent_pause: REVIEW_RISK } })

    const bar = await screen.findByRole('status', { name: 'Agent paused for this guest' })
    expect(bar).toHaveTextContent('Alex is paused for this guest')
    expect(bar).toHaveTextContent('since')
    expect(bar).toHaveTextContent('Review risk: Threatens a one-star review')
    expect(bar).not.toHaveTextContent('Handed to a person')

    await user.click(within(bar).getByRole('button', { name: 'and 1 more reason' }))
    expect(bar).toHaveTextContent('Handed to a person: The guest asked for a person.')

    await user.click(within(bar).getByRole('button', { name: 'Let the agent answer this guest again' }))
    expect(bar).toHaveTextContent('A new hand-off or a newly flagged review risk, complaint or money claim pauses it again.')
    expect(server.callsTo('POST', 'conversations/con_1/agent-resume')).toHaveLength(0)

    await user.click(within(bar).getByRole('button', { name: 'Let it answer' }))
    await waitFor(() => expect(server.callsTo('POST', 'conversations/con_1/agent-resume')).toHaveLength(1))
  })

  it('does not offer to let it answer again without the right to manage the agent', async () => {
    renderInbox({ thread: { agent_pause: REVIEW_RISK }, permissions: ['messages.view', 'messages.send'] })

    const bar = await screen.findByRole('status', { name: 'Agent paused for this guest' })
    expect(within(bar).queryByRole('button', { name: 'Let the agent answer this guest again' })).toBeNull()
    expect(bar).toHaveTextContent('Letting it answer again needs permission to manage this property’s agent.')
  })

  it('pauses it again by hand, with an optional note', async () => {
    const user = userEvent.setup()
    const server = renderInbox({ thread: { agent_pause: ANSWERING }, permissions: ['messages.view', 'messages.send'] })

    const bar = await screen.findByLabelText('Agent for this guest')
    expect(bar).toHaveTextContent('Alex answers this guest on its own.')
    expect(bar).toHaveTextContent('Let back in by Ana Example')

    await user.click(within(bar).getByRole('button', { name: 'Pause the agent for this guest' }))
    await user.type(within(bar).getByLabelText('Note for the team (optional)'), 'Owner is calling them')
    await user.click(within(bar).getByRole('button', { name: 'Pause' }))

    await waitFor(() =>
      expect(server.callsTo('POST', 'conversations/con_1/agent-pause')[0]?.body).toEqual({ note: 'Owner is calling them' }),
    )
  })

  it('offers no pause to someone who may not message guests', async () => {
    renderInbox({ thread: { agent_pause: ANSWERING }, permissions: ['messages.view'] })

    const bar = await screen.findByLabelText('Agent for this guest')
    expect(within(bar).queryByRole('button', { name: 'Pause the agent for this guest' })).toBeNull()
  })

  it('stays out of the way where the property does not let the agent answer on its own', async () => {
    renderInbox({ thread: { agent_pause: { ...REVIEW_RISK, answers_on_its_own: false } } })

    await screen.findByRole('button', { name: 'Why no bot reply?' })
    expect(screen.queryByRole('status', { name: 'Agent paused for this guest' })).toBeNull()
  })

  it('says in “Why no bot reply?” that it is paused, beside what stopped it first', async () => {
    const user = userEvent.setup()
    const server = renderInbox({ thread: { agent_pause: REVIEW_RISK } })
    server.on('GET conversations/con_1/bot-status', {
      body: {
        data: {
          state: 'blocked',
          code: 'outside_hours',
          reason: 'It is outside the agent’s hours.',
          message_id: null,
          message_at: null,
          pause: REVIEW_RISK,
        },
      },
    })

    await user.click(await screen.findByRole('button', { name: 'Why no bot reply?' }))

    const answer = await screen.findByRole('status', { name: 'Bot status' })
    await waitFor(() =>
      expect(answer).toHaveTextContent('It is also paused for this guest: Review risk: Threatens a one-star review'),
    )
  })
})

describe('an Airbnb inquiry in the thread', () => {
  it('keeps the card while it waits, and puts the special offer in the header', async () => {
    renderInbox({ thread: { reservation: inquiry() } })

    expect(await screen.findByRole('region', { name: 'Answer this inquiry' })).toBeInTheDocument()
    const actions = screen.getByRole('button', { name: 'Log a message the guest sent elsewhere' }).parentElement
    expect(actions).not.toBeNull()
    expect(within(actions as HTMLElement).getByRole('button', { name: 'Send a special offer' })).toBeInTheDocument()
  })

  it('hides the card once the agent pre-approved it, and says who and when in the booking line', async () => {
    renderInbox({
      thread: {
        reservation: inquiry(
          {
            sent: { type: 'preapproval', answered_at: '2030-01-09T10:00:00+00:00', answered_by: 'Alex', by_agent: true },
            can_preapprove: false,
          },
          'pre_approved',
        ),
      },
    })

    expect(await screen.findByText(/Pre-approved by Alex \(agent\), /)).toBeInTheDocument()
    expect(screen.queryByRole('region', { name: 'Answer this inquiry' })).toBeNull()
    // An offer can still follow a pre-approval.
    expect(screen.getByRole('button', { name: 'Send a special offer' })).toBeInTheDocument()
  })

  it('offers no special offer where the channel cannot send one, or to someone who may not message guests', async () => {
    renderInbox({
      thread: {
        reservation: inquiry({
          can_preapprove: false,
          can_offer: false,
          reason: 'This inquiry did not come through Channex. Answer it on Airbnb.',
        }),
      },
    })

    expect(await screen.findByText('This inquiry did not come through Channex. Answer it on Airbnb.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Send a special offer' })).toBeNull()
  })

  it('offers no special offer to someone who may not message guests', async () => {
    renderInbox({ thread: { reservation: inquiry() }, permissions: ['messages.view'] })

    expect(await screen.findByRole('region', { name: 'Answer this inquiry' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Send a special offer' })).toBeNull()
  })
})
