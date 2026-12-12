import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MessageAttachments } from '@/components/inbox/MessageAttachments'
import type { AttachmentInsights, AttachmentReadingView } from '@/components/inbox/attachmentInsights'
import type { MessageAttachment } from '@/api/types'
import { forgetAttachmentBlobs } from '@/lib/attachments'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi, type ApiStub } from '@/test/server'

/**
 * Under each photo and file in a thread: what the agent saw in it, and the
 * ticket raised from it. Read from what was stored in the background; the
 * thread never waits on it, and nothing here reaches the guest.
 */
function attachment(overrides: Partial<MessageAttachment> = {}): MessageAttachment {
  const id = overrides.id ?? 'att_1'

  return {
    id,
    message_id: 'msg_1',
    kind: 'image',
    name: 'door.jpg',
    mime_type: 'image/jpeg',
    size: 182_000,
    source: 'channel',
    href: `conversations/con_1/attachments/${id}`,
    thumbnail_href: `conversations/con_1/attachments/${id}?variant=thumb`,
    failure_reason: null,
    ...overrides,
  }
}

function reading(overrides: Partial<AttachmentReadingView> = {}): AttachmentReadingView {
  return {
    id: 'rdg_1',
    attachment_id: 'att_1',
    message_id: 'msg_1',
    status: 'read',
    origin: 'guest',
    summary: 'A large red stain on the grey sofa cushion.',
    extracted_text: null,
    category: 'damage',
    subject: 'sofa stain',
    confidence: 0.9,
    confident: true,
    is_live: true,
    provider: 'claude',
    error: null,
    knowledge: null,
    ticket_draft: null,
    read_at: '2026-12-12T10:00:00Z',
    attempts: 1,
    can_read_again: true,
    ...overrides,
  }
}

const PHOTOS = [
  attachment({ id: 'att_1', name: 'sofa.jpg' }),
  attachment({ id: 'att_2', name: 'keypad.png', mime_type: 'image/png' }),
  attachment({ id: 'att_3', name: 'street.webp', mime_type: 'image/webp' }),
]

const native = {
  createObjectURL: Object.getOwnPropertyDescriptor(URL, 'createObjectURL'),
  revokeObjectURL: Object.getOwnPropertyDescriptor(URL, 'revokeObjectURL'),
}
let blobs = 0

beforeEach(() => {
  blobs = 0
  forgetAttachmentBlobs()
  Object.assign(URL, {
    createObjectURL: vi.fn(() => `blob:picture-${++blobs}`),
    revokeObjectURL: vi.fn(),
  })
})

afterEach(() => {
  for (const [name, descriptor] of Object.entries(native)) {
    if (descriptor === undefined) Reflect.deleteProperty(URL, name)
    else Object.defineProperty(URL, name, descriptor)
  }
})

function render(
  attachments: MessageAttachment[],
  insights: AttachmentInsights | null,
  { permissions = [], routes = {} }: { permissions?: string[]; routes?: Parameters<typeof stubApi>[0] } = {},
): ApiStub {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions }) },
    ...Object.fromEntries(
      attachments.map((item) => [`GET conversations/con_1/attachments/${item.id}`, { body: { ok: true } }]),
    ),
    ...(insights === null ? {} : { 'GET conversations/con_1/attachment-insights': { body: { data: insights } } }),
    ...routes,
  })

  renderWithProviders(<MessageAttachments attachments={attachments} />)

  return server
}

describe('what the agent saw', () => {
  it('says what was read, what could not be and why, and what has not been read yet', async () => {
    const user = userEvent.setup()
    const server = render(PHOTOS, {
      readings: {
        att_1: reading({ knowledge: null }),
        att_2: reading({
          id: 'rdg_2',
          attachment_id: 'att_2',
          status: 'not_read',
          summary: null,
          category: null,
          subject: null,
          confident: false,
          is_live: false,
          error: 'No vision-capable AI is configured, so the photo was not read.',
        }),
      },
      tickets: {},
    })

    const saw = await screen.findByRole('button', { name: 'What the agent saw' })
    // The sentence on hover.
    expect(saw).toHaveAttribute('title', 'A large red stain on the grey sofa cushion.')
    expect(saw).toHaveAttribute('aria-expanded', 'false')

    await user.click(saw)
    const panel = screen.getByRole('region', { name: 'What the agent saw in sofa.jpg' })
    expect(within(panel).getByText('A large red stain on the grey sofa cushion.')).toBeInTheDocument()
    expect(within(panel).getByText('Looks like: Damage (sofa stain)')).toBeInTheDocument()
    // Nobody here may ask for it to be read again.
    expect(within(panel).queryByRole('button', { name: /read again/i })).not.toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Couldn’t read' }))
    expect(
      screen.getByText('Couldn’t read: No vision-capable AI is configured, so the photo was not read.'),
    ).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Not read yet' }))
    expect(screen.getByRole('region', { name: 'What the agent saw in street.webp' })).toHaveTextContent('Not read yet.')

    // One request for the whole thread, and nothing that reads a file anew.
    expect(server.callsTo('GET', 'conversations/con_1/attachment-insights')).toHaveLength(1)
    expect(server.calls.filter((call) => call.method === 'POST')).toHaveLength(0)
  })

  it('lets somebody who may answer the guest have it read again, in the background', async () => {
    const user = userEvent.setup()
    const server = render(
      [PHOTOS[1]!],
      {
        readings: {
          att_2: reading({ id: 'rdg_2', attachment_id: 'att_2', status: 'failed', summary: null, error: 'The model could not be reached.' }),
        },
        tickets: {},
      },
      {
        permissions: ['messages.send'],
        routes: {
          'POST conversations/con_1/attachments/att_2/reading': {
            status: 202,
            body: { data: reading({ id: 'rdg_2', attachment_id: 'att_2', status: 'pending', summary: null, can_read_again: false }) },
          },
        },
      },
    )

    await user.click(await screen.findByRole('button', { name: 'Couldn’t read' }))
    expect(screen.getByText('Couldn’t read: The model could not be reached.')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Read again' }))

    expect(await screen.findByRole('button', { name: 'Reading…' })).toBeInTheDocument()
    expect(server.callsTo('POST', 'conversations/con_1/attachments/att_2/reading')).toHaveLength(1)
  })

  it('shows nothing extra when the insights cannot be had, and the photo as always', async () => {
    render(PHOTOS, null, { permissions: ['tasks.create', 'messages.send'] })

    await waitFor(() => expect(screen.getAllByRole('img')).toHaveLength(3))
    expect(screen.queryByRole('button', { name: 'Not read yet' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /ticket/i })).not.toBeInTheDocument()
  })
})

describe('a ticket from a photo', () => {
  it('opens a form filled from what the agent saw, and shows the ticket once created', async () => {
    const user = userEvent.setup()
    const server = render(
      [PHOTOS[0]!],
      {
        readings: {
          att_1: reading({
            ticket_draft: {
              kind: 'maintenance',
              title: 'Damage: sofa stain',
              description: 'A large red stain on the grey sofa cushion.\n\nReported with a photo in the guest conversation.',
              priority: 'high',
              property_id: 'prp_1',
              unit_id: 'unt_1',
              reservation_id: 'res_1',
            },
          }),
        },
        tickets: {},
      },
      {
        permissions: ['tasks.create'],
        routes: {
          'POST conversations/con_1/attachments/att_1/ticket': {
            status: 201,
            body: {
              data: {
                attachment_id: 'att_1',
                task_id: 'tsk_1',
                reference: 'MAI-00012',
                title: 'Damage: sofa stain',
                status: 'pending',
                kind: 'maintenance',
                created: true,
                photo_attached: true,
                photo_note: null,
              },
            },
          },
        },
      },
    )

    await user.click(await screen.findByRole('button', { name: 'Create maintenance ticket from sofa.jpg' }))

    const dialog = screen.getByRole('dialog', { name: 'Create maintenance ticket' })
    expect(within(dialog).getByLabelText(/Ticket for/)).toHaveValue('maintenance')
    expect(within(dialog).getByLabelText(/Title/)).toHaveValue('Damage: sofa stain')
    expect(within(dialog).getByLabelText(/Priority/)).toHaveValue('high')
    expect(within(dialog).getByLabelText(/What to do/)).toHaveValue(
      'A large red stain on the grey sofa cushion.\n\nReported with a photo in the guest conversation.',
    )
    // Nothing is created by opening it.
    expect(server.callsTo('POST', 'conversations/con_1/attachments/att_1/ticket')).toHaveLength(0)

    await user.click(within(dialog).getByRole('button', { name: 'Create ticket' }))

    await waitFor(() => expect(server.callsTo('POST', 'conversations/con_1/attachments/att_1/ticket')).toHaveLength(1))
    expect(server.callsTo('POST', 'conversations/con_1/attachments/att_1/ticket')[0]?.body).toEqual({
      kind: 'maintenance',
      title: 'Damage: sofa stain',
      priority: 'high',
      description: 'A large red stain on the grey sofa cushion.\n\nReported with a photo in the guest conversation.',
    })

    const chip = await screen.findByRole('link', { name: 'Ticket MAI-00012 · Open' })
    expect(chip).toHaveAttribute('href', '/operations')
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Create .*ticket/ })).not.toBeInTheDocument()
  })

  it('offers a plain ticket named after the file when nothing was read', async () => {
    const user = userEvent.setup()
    render([attachment({ id: 'att_9', kind: 'file', name: 'checkout-notes.pdf', mime_type: 'application/pdf', thumbnail_href: null })], { readings: {}, tickets: {} }, {
      permissions: ['tasks.create'],
    })

    await user.click(await screen.findByRole('button', { name: 'Create ticket from checkout-notes.pdf' }))
    const dialog = screen.getByRole('dialog', { name: 'Create ticket' })
    expect(within(dialog).getByLabelText(/Title/)).toHaveValue('From the guest conversation: checkout-notes.pdf')
    expect(within(dialog).getByLabelText(/Priority/)).toHaveValue('normal')
  })

  it('shows the ticket that exists instead of offering another', async () => {
    render(
      [PHOTOS[0]!],
      {
        readings: { att_1: reading() },
        tickets: {
          att_1: { attachment_id: 'att_1', task_id: 'tsk_7', reference: 'MAI-00007', title: 'Damage: sofa stain', status: 'pending', kind: 'maintenance' },
        },
      },
      { permissions: ['tasks.create'] },
    )

    const chip = await screen.findByRole('link', { name: 'Ticket MAI-00007 · Open' })
    expect(chip).toHaveAttribute('href', '/operations')
    expect(screen.queryByRole('button', { name: /Create .*ticket/ })).not.toBeInTheDocument()
  })

  it('offers no ticket to somebody who may not create tasks', async () => {
    render([PHOTOS[0]!], { readings: { att_1: reading() }, tickets: {} })

    await screen.findByRole('button', { name: 'What the agent saw' })
    expect(screen.queryByRole('button', { name: /ticket/i })).not.toBeInTheDocument()
  })
})
