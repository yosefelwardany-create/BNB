import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MessageAttachments } from '@/components/inbox/MessageAttachments'
import type { MessageAttachment } from '@/api/types'
import { forgetAttachmentBlobs } from '@/lib/attachments'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi, type ApiStub } from '@/test/server'

/**
 * A message's photos and files: thumbnails that open a lightbox, and chips
 * that download. Every one is read through the conversation's endpoint with
 * the person's credentials; the channel's link is never on screen.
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

const PHOTOS = [
  attachment({ id: 'att_1', name: 'door.jpg' }),
  attachment({ id: 'att_2', name: 'lockbox.png', mime_type: 'image/png' }),
  attachment({ id: 'att_3', name: 'street.webp', mime_type: 'image/webp' }),
]

// jsdom keeps no blobs: each picture read gets an address of its own.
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

function render(attachments: MessageAttachment[], routes: Parameters<typeof stubApi>[0] = {}): ApiStub {
  const server = stubApi({
    'GET auth/me': { body: session() },
    ...Object.fromEntries(
      attachments.map((item) => [`GET conversations/con_1/attachments/${item.id}`, { body: { ok: true } }]),
    ),
    ...routes,
  })

  renderWithProviders(
    <>
      <button type="button">Before</button>
      <MessageAttachments attachments={attachments} />
    </>,
  )

  return server
}

describe('photos on a message', () => {
  it('shows each photo as a thumbnail read through the API, never by a link of its own', async () => {
    const server = render(PHOTOS)

    const thumbs = await screen.findAllByRole('img')
    await waitFor(() => expect(screen.getAllByRole('img')).toHaveLength(3))

    expect(thumbs[0]).toHaveAttribute('alt', 'door.jpg')
    expect(screen.getByRole('img', { name: 'door.jpg' }).getAttribute('src')).toMatch(/^blob:/)

    // The small version, with the person's token, and nothing else.
    const read = server.callsTo('GET', 'conversations/con_1/attachments/att_1')
    expect(read).toHaveLength(1)
    expect(read[0]?.query.get('variant')).toBe('thumb')
    expect(read[0]?.headers.Authorization).toBe('Bearer test-token')

    expect(document.body.innerHTML).not.toMatch(/https?:\/\//)
  })

  it('opens a photo in a lightbox that moves with the arrow keys and closes with Esc, giving the focus back', async () => {
    const user = userEvent.setup()
    render(PHOTOS)

    const opener = await screen.findByRole('button', { name: 'Open lockbox.png' })
    await user.click(opener)

    const dialog = screen.getByRole('dialog', { name: 'lockbox.png, photo 2 of 3' })
    expect(dialog).toHaveAttribute('aria-modal', 'true')
    expect(within(dialog).getByText('2 of 3')).toBeInTheDocument()
    // The full photo, not the thumbnail.
    expect(await within(dialog).findByRole('img', { name: 'lockbox.png' })).toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: 'Close' })).toHaveFocus()

    await user.keyboard('{ArrowRight}')
    expect(screen.getByRole('dialog', { name: 'street.webp, photo 3 of 3' })).toBeInTheDocument()

    // Round from the last to the first.
    await user.keyboard('{ArrowRight}')
    expect(screen.getByRole('dialog', { name: 'door.jpg, photo 1 of 3' })).toBeInTheDocument()

    await user.keyboard('{ArrowLeft}')
    expect(screen.getByRole('dialog', { name: 'street.webp, photo 3 of 3' })).toBeInTheDocument()

    await user.keyboard('{Escape}')
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(opener).toHaveFocus()
  })

  it('keeps Tab inside the lightbox while it is open', async () => {
    const user = userEvent.setup()
    render(PHOTOS)

    await user.click(await screen.findByRole('button', { name: 'Open door.jpg' }))
    const dialog = screen.getByRole('dialog')
    const buttons = within(dialog).getAllByRole('button')

    for (let step = 0; step < buttons.length + 2; step++) {
      await user.tab()
      expect(dialog.contains(document.activeElement)).toBe(true)
    }

    await user.tab({ shift: true })
    expect(dialog.contains(document.activeElement)).toBe(true)
    expect(screen.getByRole('button', { name: 'Before' })).not.toHaveFocus()
  })

  it('moves with the arrows on screen and with a swipe, as on a phone', async () => {
    const user = userEvent.setup()
    render(PHOTOS)

    await user.click(await screen.findByRole('button', { name: 'Open door.jpg' }))
    await user.click(screen.getByRole('button', { name: 'Next photo' }))
    expect(screen.getByRole('dialog', { name: 'lockbox.png, photo 2 of 3' })).toBeInTheDocument()

    const dialog = screen.getByRole('dialog')
    fireEvent.touchStart(dialog, { touches: [{ clientX: 300 }] })
    fireEvent.touchEnd(dialog, { changedTouches: [{ clientX: 120 }] })
    expect(screen.getByRole('dialog', { name: 'street.webp, photo 3 of 3' })).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Close' }))
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('says so when a photo can no longer be read', async () => {
    render([attachment()], {
      'GET conversations/con_1/attachments/att_1': {
        status: 404,
        body: { message: 'Channex no longer has this file.' },
      },
    })

    expect(await screen.findByText('Channex no longer has this file.')).toBeInTheDocument()
  })
})

describe('files on a message', () => {
  it('shows a file as a chip with its name and size that downloads it', async () => {
    const user = userEvent.setup()
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => undefined)
    const server = render([
      attachment({
        id: 'att_9',
        kind: 'file',
        name: 'house-rules.pdf',
        mime_type: 'application/pdf',
        size: 2_400_000,
        thumbnail_href: null,
      }),
    ])

    const chip = await screen.findByRole('button', { name: 'Download house-rules.pdf, 2.3 MB' })
    expect(chip).toHaveTextContent('house-rules.pdf')
    expect(chip).toHaveTextContent('2.3 MB')

    await user.click(chip)

    await waitFor(() => expect(click).toHaveBeenCalled())
    const read = server.callsTo('GET', 'conversations/con_1/attachments/att_9')
    expect(read[0]?.query.get('download')).toBe('1')
    click.mockRestore()
  })

  it('opens a file whose link said nothing, and shows it as what it turned out to be', async () => {
    render([attachment({ id: 'msg_1-0', kind: 'unknown', name: 'Attachment', mime_type: null, size: null, thumbnail_href: null })], {
      'GET conversations/con_1/attachments/msg_1-0/details': {
        body: {
          data: attachment({ id: 'att_5', name: 'Photo', kind: 'image' }),
        },
      },
      'GET conversations/con_1/attachments/att_5': { body: { ok: true } },
    })

    expect(await screen.findByRole('button', { name: 'Open Photo' })).toBeInTheDocument()
  })

  it('says under a file that the channel did not pass it on', async () => {
    render([
      attachment({
        id: 'att_4',
        kind: 'file',
        name: 'menu.pdf',
        mime_type: 'application/pdf',
        thumbnail_href: null,
        source: 'upload',
        failure_reason: 'Channex did not send this file: the conversation is closed.',
      }),
    ])

    expect(await screen.findByText('Channex did not send this file: the conversation is closed.')).toBeInTheDocument()
  })
})
