import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InboxPage } from '@/pages/InboxPage'
import type { AttachmentsSupport, Message, MessageAttachment, ThreadTranslation } from '@/api/types'
import { forgetAttachmentBlobs } from '@/lib/attachments'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi, type ApiStub } from '@/test/server'

/**
 * Photos and files in the inbox: a guest's shown as pictures and files, and
 * staff's attached in the composer (the button, a paste or a drop), checked
 * before upload, removable before the send, and sent by id with the reply.
 * Where the channel carries no files, the button says so instead.
 */
const ALL_TYPES = [
  'image/jpeg',
  'image/png',
  'image/gif',
  'image/webp',
  'image/heic',
  'image/heif',
  'application/pdf',
  'text/plain',
  'text/csv',
  'application/msword',
  'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
]

function support(overrides: Partial<AttachmentsSupport> = {}): AttachmentsSupport {
  return {
    reply: { allowed: true, reason: null, types: ['image/jpeg', 'image/png', 'application/pdf'] },
    note: { allowed: true, reason: null, types: ALL_TYPES },
    max_files: 5,
    max_bytes: 10 * 1024 * 1024,
    notice: null,
    ...overrides,
  }
}

const HOSTEX = support({
  reply: {
    allowed: false,
    reason:
      'Hostex does not carry files in a reply, so a photo or document cannot reach this guest from here. Attach it to an internal note for your team, or send it on Hostex itself.',
    types: [],
  },
})

function uploaded(id: string, name: string, overrides: Partial<MessageAttachment> = {}): MessageAttachment {
  return {
    id,
    message_id: null,
    kind: 'file',
    name,
    mime_type: 'application/pdf',
    size: 2048,
    source: 'upload',
    href: `conversations/con_1/attachments/${id}`,
    thumbnail_href: null,
    failure_reason: null,
    ...overrides,
  }
}

function renderInbox({
  messages = [],
  attachments = support(),
  translation,
}: { messages?: Message[]; attachments?: AttachmentsSupport; translation?: ThreadTranslation } = {}): ApiStub {
  let uploads = 0
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations': { body: page([conversation({ channel: 'channex' })]) },
    'GET conversations/con_1': {
      body: { data: conversation({ channel: 'channex', messages, attachments_support: attachments, translation }) },
    },
    'GET conversations/con_1/reply-suggestions': { body: { data: null } },
    'GET conversations/con_1/scheduled': { body: { data: [] } },
    'POST conversations/con_1/attachments': () => {
      uploads += 1
      return { status: 201, body: { data: uploaded(`att_up_${uploads}`, `file-${uploads}`) } }
    },
    'POST conversations/con_1/messages': { status: 201, body: { data: message(), notice: null } },
    'POST conversations/con_1/notes': { status: 201, body: { data: message({ is_internal_note: true }) } },
  })

  renderWithProviders(<InboxPage />)

  return server
}

function pdf(name = 'menu.pdf', size?: number): File {
  const file = new File(['%PDF-1.4'], name, { type: 'application/pdf' })
  if (size !== undefined) Object.defineProperty(file, 'size', { value: size })

  return file
}

/** What was uploaded, read from the requests the page made. */
function uploadedNames(): string[] {
  return vi
    .mocked(fetch)
    .mock.calls.filter(([, init]) => init?.method === 'POST' && init.body instanceof FormData)
    .map(([, init]) => ((init?.body as FormData).get('file') as File).name)
}

async function composer(): Promise<HTMLFormElement> {
  const box = await screen.findByPlaceholderText('Reply to the guest…')

  return box.closest('form') as HTMLFormElement
}

// jsdom keeps no blobs: a picture's address is made up.
const native = {
  createObjectURL: Object.getOwnPropertyDescriptor(URL, 'createObjectURL'),
  revokeObjectURL: Object.getOwnPropertyDescriptor(URL, 'revokeObjectURL'),
}

beforeEach(() => {
  forgetAttachmentBlobs()
  Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:picture'), revokeObjectURL: vi.fn() })
})

afterEach(() => {
  for (const [name, descriptor] of Object.entries(native)) {
    if (descriptor === undefined) Reflect.deleteProperty(URL, name)
    else Object.defineProperty(URL, name, descriptor)
  }
})

describe('attaching files to a reply', () => {
  it('uploads a picked file at once, shows it as a chip, and sends it by id with the words', async () => {
    const user = userEvent.setup()
    const server = renderInbox()
    await composer()

    await user.upload(screen.getByLabelText('Attach photos or files'), pdf('menu.pdf'))

    const chips = await screen.findByRole('list', { name: 'Files to send' })
    expect(within(chips).getByText('menu.pdf')).toBeInTheDocument()
    await waitFor(() => expect(within(chips).getByText('8 bytes')).toBeInTheDocument())
    expect(uploadedNames()).toEqual(['menu.pdf'])

    await user.type(screen.getByPlaceholderText('Reply to the guest…'), 'The menu, as promised.')
    await user.click(screen.getByRole('button', { name: 'Send' }))

    const [sent] = server.callsTo('POST', 'conversations/con_1/messages')
    expect(sent?.body).toEqual({ body: 'The menu, as promised.', attachment_ids: ['att_up_1'] })
    // Gone from the composer once sent: they went with the message.
    await waitFor(() => expect(screen.queryByRole('list', { name: 'Files to send' })).not.toBeInTheDocument())
    expect(server.callsTo('DELETE', 'conversations/con_1/attachments/att_up_1')).toHaveLength(0)
  })

  it('sends a file with no words', async () => {
    const user = userEvent.setup()
    const server = renderInbox()
    await composer()

    const send = screen.getByRole('button', { name: 'Send' })
    expect(send).toBeDisabled()

    await user.upload(screen.getByLabelText('Attach photos or files'), pdf())
    await waitFor(() => expect(send).toBeEnabled())
    await user.click(send)

    expect(server.callsTo('POST', 'conversations/con_1/messages')[0]?.body).toEqual({
      body: '',
      attachment_ids: ['att_up_1'],
    })
  })

  it('sends files with the reply in the guest’s language, and files alone without asking for a translation', async () => {
    const user = userEvent.setup()
    const server = renderInbox({
      translation: {
        available: true,
        reason: null,
        target_language: 'en',
        target_language_name: 'English',
        guest_language: 'pt',
        guest_language_name: 'Portuguese',
        pending: 0,
      },
    })
    server.on('POST conversations/con_1/translate-reply', {
      body: {
        data: {
          text: 'Aqui está o menu.',
          source_language: 'en',
          source_language_name: 'English',
          target_language: 'pt',
          target_language_name: 'Portuguese',
          provider: 'claude',
        },
        reason: null,
        was_sent: false,
      },
    })
    await composer()
    await user.click(screen.getByRole('switch', { name: 'Write in English, send in Portuguese' }))

    // Words and a file: translated first, then both go together once confirmed.
    await user.upload(screen.getByLabelText('Attach photos or files'), pdf('menu.pdf'))
    await user.type(screen.getByPlaceholderText('Write in English. You will see it in Portuguese before it goes.'), 'Here is the menu.')
    await user.click(await screen.findByRole('button', { name: 'Translate to Portuguese' }))
    const preview = await screen.findByRole('group', { name: 'Your reply in Portuguese' })
    await user.click(within(preview).getByRole('button', { name: 'Send in Portuguese' }))

    await waitFor(() => expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(1))
    expect(server.callsTo('POST', 'conversations/con_1/messages')[0]?.body).toMatchObject({
      body: 'Aqui está o menu.',
      attachment_ids: ['att_up_1'],
      translation: { original: 'Here is the menu.', target_language: 'pt' },
    })

    // A file with no words has nothing to translate: it simply goes.
    await user.upload(screen.getByLabelText('Attach photos or files'), pdf('map.pdf'))
    const send = await screen.findByRole('button', { name: 'Send' })
    await waitFor(() => expect(send).toBeEnabled())
    await user.click(send)

    await waitFor(() => expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(2))
    expect(server.callsTo('POST', 'conversations/con_1/messages')[1]?.body).toEqual({ body: '', attachment_ids: ['att_up_2'] })
    expect(server.callsTo('POST', 'conversations/con_1/translate-reply')).toHaveLength(1)
  })

  it('takes a file off before sending, and removes the upload', async () => {
    const user = userEvent.setup()
    const server = renderInbox()
    server.on('DELETE conversations/con_1/attachments/att_up_1', { status: 204 })
    await composer()

    await user.upload(screen.getByLabelText('Attach photos or files'), pdf('menu.pdf'))
    await screen.findByText('8 bytes')

    await user.click(screen.getByRole('button', { name: 'Remove menu.pdf' }))

    expect(screen.queryByText('menu.pdf')).not.toBeInTheDocument()
    await waitFor(() => expect(server.callsTo('DELETE', 'conversations/con_1/attachments/att_up_1')).toHaveLength(1))

    await user.type(screen.getByPlaceholderText('Reply to the guest…'), 'Never mind.')
    await user.click(screen.getByRole('button', { name: 'Send' }))
    expect(server.callsTo('POST', 'conversations/con_1/messages')[0]?.body).toEqual({ body: 'Never mind.' })
  })

  it('attaches a photo dropped on the composer, and one pasted into it', async () => {
    renderInbox()
    const form = await composer()
    const photo = new File(['jpeg'], 'parking.jpg', { type: 'image/jpeg' })

    fireEvent.dragOver(form, { dataTransfer: { types: ['Files'], files: [photo], dropEffect: 'none' } })
    expect(form).toHaveClass('inbox__composer--dropping')

    fireEvent.drop(form, { dataTransfer: { types: ['Files'], files: [photo] } })
    expect(form).not.toHaveClass('inbox__composer--dropping')
    expect(await screen.findByText('parking.jpg')).toBeInTheDocument()

    const screenshot = new File(['png'], 'image.png', { type: 'image/png' })
    fireEvent.paste(screen.getByPlaceholderText('Reply to the guest…'), {
      clipboardData: { files: [screenshot], getData: () => '' },
    })
    expect(await screen.findByText('image.png')).toBeInTheDocument()

    await waitFor(() => expect(uploadedNames()).toEqual(['parking.jpg', 'image.png']))
    // Its own picture on the chip, from the person's device.
    const pictures = form.querySelectorAll('img.composer-file__picture')
    expect(pictures).toHaveLength(2)
    expect(pictures[0]).toHaveAttribute('src', 'blob:picture')
  })

  it('refuses a file over the size limit, one the channel does not carry, and a sixth, saying why', async () => {
    renderInbox()
    const form = await composer()

    fireEvent.drop(form, {
      dataTransfer: {
        types: ['Files'],
        files: [
          pdf('scan.pdf', 11 * 1024 * 1024),
          new File(['PK'], 'house-rules.docx', { type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' }),
          new File(['MZ'], 'setup.exe', { type: 'application/x-msdownload' }),
        ],
      },
    })

    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('scan.pdf is 11 MB. Files can be up to 10 MB each.')
    expect(alert).toHaveTextContent(
      "house-rules.docx cannot go to this guest: this conversation's channel carries photos (JPEG or PNG) and PDFs only. Attach it to an internal note instead.",
    )
    expect(alert).toHaveTextContent('setup.exe cannot go to this guest')
    expect(uploadedNames()).toEqual([])

    fireEvent.drop(form, {
      dataTransfer: { types: ['Files'], files: ['1', '2', '3', '4', '5', '6'].map((n) => pdf(`page-${n}.pdf`)) },
    })

    expect(await screen.findByText(/A message can carry up to 5 files, so page-6\.pdf was left out\./)).toBeInTheDocument()
    await waitFor(() => expect(uploadedNames()).toHaveLength(5))
  })

  it('shows the server refusing an upload on the chip, and holds the send until it is removed', async () => {
    const user = userEvent.setup()
    const server = renderInbox()
    server.on('POST conversations/con_1/attachments', {
      status: 422,
      body: {
        message: 'The given data was invalid.',
        errors: { file: ['menu.pdf is not a file that can be attached. Attach photos (JPEG, PNG, GIF, WebP, HEIC), PDFs or office documents.'] },
      },
    })
    await composer()

    await user.upload(screen.getByLabelText('Attach photos or files'), pdf('menu.pdf'))

    expect(await screen.findByText(/menu\.pdf is not a file that can be attached/)).toBeInTheDocument()
    await user.type(screen.getByPlaceholderText('Reply to the guest…'), 'Here it is.')
    expect(screen.getByRole('button', { name: 'Send' })).toBeDisabled()
    expect(screen.getByText('Remove the file that could not be uploaded, or attach it again.')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Remove menu.pdf' }))
    expect(screen.getByRole('button', { name: 'Send' })).toBeEnabled()
  })

  it('says files are lost at the next deploy when the server keeps them on its own disk', async () => {
    const user = userEvent.setup()
    renderInbox({
      attachments: support({
        notice:
          "Files are kept on the server's own disk, which is replaced at every deploy: a file attached here is lost at the next one. Set ATTACHMENTS_DISK and a private bucket to keep them.",
      }),
    })
    await composer()

    await user.upload(screen.getByLabelText('Attach photos or files'), pdf())

    expect(await screen.findByText(/lost at the next one/)).toBeInTheDocument()
  })
})

describe('a channel that carries no files', () => {
  it('explains on the attach button instead of opening a picker, and still lets a note carry files', async () => {
    const user = userEvent.setup()
    const server = renderInbox({ attachments: HOSTEX })
    await composer()

    const attach = screen.getByRole('button', { name: 'Attach' })
    expect(attach).toHaveAttribute('aria-disabled', 'true')

    await user.click(attach)
    expect(await screen.findByRole('alert')).toHaveTextContent(
      'Hostex does not carry files in a reply, so a photo or document cannot reach this guest from here.',
    )

    // A dropped file is refused the same way: nothing is uploaded.
    fireEvent.drop(await composer(), { dataTransfer: { types: ['Files'], files: [pdf()] } })
    expect(uploadedNames()).toEqual([])

    // An internal note carries files whatever the channel.
    await user.click(screen.getByLabelText(/Internal note/))
    expect(screen.getByRole('button', { name: 'Attach' })).toHaveAttribute('aria-disabled', 'false')
    await user.upload(screen.getByLabelText('Attach photos or files'), pdf('floor-plan.pdf'))
    await screen.findByText('8 bytes')
    await user.click(screen.getByRole('button', { name: 'Add note' }))

    expect(server.callsTo('POST', 'conversations/con_1/notes')[0]?.body).toEqual({
      body: '',
      attachment_ids: ['att_up_1'],
    })
  })

  it('holds files attached to a note when the message is switched to a reply the channel cannot carry', async () => {
    const user = userEvent.setup()
    renderInbox({ attachments: HOSTEX })
    await composer()

    await user.click(screen.getByLabelText(/Internal note/))
    await user.upload(screen.getByLabelText('Attach photos or files'), pdf('floor-plan.pdf'))
    await screen.findByText('8 bytes')
    await user.click(screen.getByLabelText(/Internal note/))

    await user.type(screen.getByPlaceholderText('Reply to the guest…'), 'See attached.')
    expect(screen.getByRole('button', { name: 'Send' })).toBeDisabled()
    expect(screen.getByText(/Hostex does not carry files in a reply/, { selector: '.composer-files__blocked' })).toBeInTheDocument()
  })
})

describe('a guest’s photo in the thread', () => {
  it('shows the photo, not the link, under the words', async () => {
    renderInbox({
      messages: [
        message({
          id: 'msg_7',
          direction: 'inbound',
          author_type: 'guest',
          author_name: 'Marta Example',
          channel: 'channex',
          body: 'Here is my passport.',
          attachments: [
            {
              id: 'att_7',
              message_id: 'msg_7',
              kind: 'image',
              name: 'passport.jpg',
              mime_type: 'image/jpeg',
              size: 220_000,
              source: 'channel',
              href: 'conversations/con_1/attachments/att_7',
              thumbnail_href: 'conversations/con_1/attachments/att_7?variant=thumb',
              failure_reason: null,
            },
          ],
        }),
      ],
    }).on('GET conversations/con_1/attachments/att_7', { body: { ok: true } })

    expect(await screen.findByRole('button', { name: 'Open passport.jpg' })).toBeInTheDocument()
    expect(screen.getByText('Here is my passport.')).toBeInTheDocument()
    expect(screen.queryByText(/Attachment:/)).not.toBeInTheDocument()
  })
})
