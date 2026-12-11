import { describe, expect, it } from 'vitest'
import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { InboxPage } from '@/pages/InboxPage'
import type { Conversation, Message, ReplyTranslation, ThreadTranslation } from '@/api/types'
import { conversation, message, session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi, type ApiStub } from '@/test/server'

/**
 * Guests in the account's language, replies in theirs.
 *
 * A Portuguese message reads in English with "Translated from Portuguese ·
 * Show original" under it; the original is one click away and back. A reply
 * written in English can be sent in Portuguese, but only after the person has
 * read (and perhaps edited) the translation: the translate call sends
 * nothing, and the send carries what they wrote alongside. With no model, or
 * after a failure, the inbox says "Translation unavailable" and shows the
 * guest's own words — never anything made up.
 */
const ORIGINAL = 'Olá! A cozinha estava suja quando chegámos.'
const TRANSLATED = 'Hello! The kitchen was dirty when we arrived.'

function guestMessage(overrides: Partial<Message> = {}): Message {
  return message({
    id: 'msg_pt',
    direction: 'inbound',
    author_type: 'guest',
    author_name: 'Marta Example',
    body: ORIGINAL,
    sender: { kind: 'guest', label: 'Marta Example' },
    translation: {
      status: 'translated',
      source_language: 'pt',
      source_language_name: 'Portuguese',
      target_language: 'en',
      text: TRANSLATED,
      translated_at: '2025-06-01T10:06:00+00:00',
    },
    ...overrides,
  })
}

function state(overrides: Partial<ThreadTranslation> = {}): ThreadTranslation {
  return {
    available: true,
    reason: null,
    target_language: 'en',
    target_language_name: 'English',
    guest_language: 'pt',
    guest_language_name: 'Portuguese',
    pending: 0,
    ...overrides,
  }
}

function renderThread({
  messages = [guestMessage()],
  translation = state(),
  extra = {},
}: { messages?: Message[]; translation?: ThreadTranslation; extra?: Partial<Conversation> } = {}): ApiStub {
  const server = stubApi({
    'GET auth/me': { body: session({ permissions: ['messages.view', 'messages.send'] }) },
    'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
    'GET conversations/summary': { body: { data: {} } },
    'GET conversations': { body: page([conversation()]) },
    'GET conversations/con_1': { body: { data: conversation({ messages, translation, ...extra }) } },
    'GET conversations/con_1/scheduled': { body: { data: [] } },
    'GET conversations/con_1/reply-suggestions': { body: { data: null } },
  })

  renderWithProviders(<InboxPage />)

  return server
}

async function bubbleOf(text: string) {
  return (await screen.findByText(text)).closest('.bubble') as HTMLElement
}

describe('a translated guest message', () => {
  it('shows the translation, saying so, with the original one click away and back', async () => {
    const user = userEvent.setup()
    renderThread()

    const bubble = await bubbleOf(TRANSLATED)
    expect(within(bubble).queryByText(ORIGINAL)).toBeNull()
    expect(within(bubble).getByText('Translated from Portuguese')).toBeInTheDocument()

    await user.click(within(bubble).getByRole('button', { name: 'Show original' }))
    expect(within(bubble).getByText(ORIGINAL)).toBeInTheDocument()
    expect(within(bubble).queryByText(TRANSLATED)).toBeNull()
    expect(within(bubble).getByText('Original, in Portuguese')).toBeInTheDocument()

    await user.click(within(bubble).getByRole('button', { name: 'Show translation' }))
    expect(within(bubble).getByText(TRANSLATED)).toBeInTheDocument()
  })

  it('marks the tagged words on the original, and says where they are on the translation', async () => {
    const user = userEvent.setup()
    renderThread({
      messages: [guestMessage({ id: 'msg_marked' })],
      extra: {
        topics: [
          {
            key: 'complaint',
            label: 'Complaint',
            reason: 'Mentions suja',
            evidence: { message_id: 'msg_marked', start: ORIGINAL.indexOf('suja'), length: 4, text: 'suja', kind: 'words' },
          },
        ],
      },
    })

    const bubble = await bubbleOf(TRANSLATED)
    const pointer = within(bubble).getByText('Marked words are in the original')
    // The header's chip still finds the message while it shows the translation.
    expect(pointer).toHaveAttribute('data-flags', 'complaint')
    expect(bubble.querySelector('mark')).toBeNull()

    await user.click(within(bubble).getByRole('button', { name: 'Show original' }))
    const mark = bubble.querySelector('mark[data-flags~="complaint"]')
    expect(mark).toHaveTextContent('suja')
  })

  it('shows a translation only for the language the inbox reads in', async () => {
    renderThread({ translation: state({ target_language: 'fr', target_language_name: 'French', guest_language: null }) })

    const bubble = await bubbleOf(ORIGINAL)
    expect(within(bubble).queryByText(TRANSLATED)).toBeNull()
    expect(within(bubble).queryByRole('button', { name: 'Show original' })).toBeNull()
  })

  it('says "Translation unavailable" quietly when it failed, and shows the guest’s words', async () => {
    renderThread({
      messages: [
        guestMessage({
          translation: {
            status: 'failed',
            source_language: null,
            source_language_name: null,
            target_language: 'en',
            text: null,
            translated_at: '2025-06-01T10:06:00+00:00',
          },
        }),
      ],
      translation: state({ guest_language: null }),
    })

    const bubble = await bubbleOf(ORIGINAL)
    expect(within(bubble).getByText('Translation unavailable')).toBeInTheDocument()
    expect(within(bubble).queryByRole('button', { name: 'Show original' })).toBeNull()
  })

  it('says "Translation unavailable" when no model is configured, and offers no translated reply', async () => {
    renderThread({
      messages: [guestMessage({ translation: undefined, language: 'pt' })],
      translation: state({
        available: false,
        reason: 'No language model is configured.',
        guest_language: null,
        guest_language_name: null,
      }),
    })

    const bubble = await bubbleOf(ORIGINAL)
    expect(within(bubble).getByText('Translation unavailable')).toBeInTheDocument()
    expect(screen.queryByRole('switch', { name: /send in/ })).toBeNull()
  })

  it('looks again while translations are still being written', async () => {
    const server = renderThread({ messages: [guestMessage({ translation: undefined })], translation: state({ pending: 1, guest_language: null }) })

    await bubbleOf(ORIGINAL)
    server.on('GET conversations/con_1', { body: { data: conversation({ messages: [guestMessage()], translation: state() }) } })

    expect(await screen.findByText(TRANSLATED, {}, { timeout: 5_000 })).toBeInTheDocument()
    expect(server.callsTo('GET', 'conversations/con_1').length).toBeGreaterThanOrEqual(2)
  })

  it('shows what a reply sent in translation said before it was translated', async () => {
    const user = userEvent.setup()
    renderThread({
      messages: [
        guestMessage(),
        message({
          id: 'msg_sent',
          body: 'Lamentamos muito, a equipa de limpeza vai já a caminho.',
          sender: { kind: 'staff', label: 'Ana Ferreira' },
          sent_translation: {
            original: 'We are so sorry, the cleaners are on their way.',
            source_language: 'en',
            source_language_name: 'English',
            target_language: 'pt',
            target_language_name: 'Portuguese',
            edited: false,
          },
        }),
      ],
    })

    const bubble = await bubbleOf('Lamentamos muito, a equipa de limpeza vai já a caminho.')
    expect(within(bubble).getByText('Sent in Portuguese')).toBeInTheDocument()

    await user.click(within(bubble).getByRole('button', { name: 'Show the English' }))
    expect(within(bubble).getByText('We are so sorry, the cleaners are on their way.')).toBeInTheDocument()
    expect(within(bubble).getByText('Written in English')).toBeInTheDocument()
  })
})

describe('replying in the guest’s language', () => {
  const TRANSLATION: ReplyTranslation = {
    text: 'Lamentamos muito. A equipa de limpeza vai a caminho.',
    source_language: 'en',
    source_language_name: 'English',
    target_language: 'pt',
    target_language_name: 'Portuguese',
    provider: 'claude',
  }

  async function writeInEnglish(server: ApiStub) {
    const user = userEvent.setup()
    server.on('POST conversations/con_1/translate-reply', { body: { data: TRANSLATION, reason: null, was_sent: false } })

    await bubbleOf(TRANSLATED)
    await user.click(screen.getByRole('switch', { name: 'Write in English, send in Portuguese' }))
    await user.type(
      screen.getByPlaceholderText('Write in English. You will see it in Portuguese before it goes.'),
      'We are so sorry. The cleaners are on their way.',
    )
    await user.click(screen.getByRole('button', { name: 'Translate to Portuguese' }))

    return user
  }

  it('translates first, shows it to edit with the original kept, and sends only after confirming', async () => {
    const server = renderThread()
    server.on('POST conversations/con_1/messages', {
      status: 201,
      body: { data: message({ id: 'msg_reply', body: 'sent' }), notice: null, held_draft: null },
    })

    const user = await writeInEnglish(server)

    const [asked] = server.callsTo('POST', 'conversations/con_1/translate-reply')
    expect(asked?.body).toEqual({ text: 'We are so sorry. The cleaners are on their way.', language: 'pt' })

    // Translated, not sent: the person reads it first.
    const preview = await screen.findByRole('group', { name: 'Your reply in Portuguese' })
    expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(0)
    const box = within(preview).getByRole('textbox')
    expect(box).toHaveValue(TRANSLATION.text)
    expect(within(preview).getByText('We are so sorry. The cleaners are on their way.')).toBeInTheDocument()

    await user.type(box, ' Obrigado!')
    await user.click(within(preview).getByRole('button', { name: 'Send in Portuguese' }))

    await waitFor(() => expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(1))
    const [sent] = server.callsTo('POST', 'conversations/con_1/messages')
    expect(sent?.body).toEqual({
      body: `${TRANSLATION.text} Obrigado!`,
      translation: {
        original: 'We are so sorry. The cleaners are on their way.',
        source_language: 'en',
        target_language: 'pt',
        provider: 'claude',
        edited: true,
      },
    })
    expect(server.callsTo('POST', 'conversations/con_1/translate-reply')).toHaveLength(1)
  })

  it('goes back to the person’s own words without sending anything', async () => {
    const server = renderThread()
    const user = await writeInEnglish(server)

    const preview = await screen.findByRole('group', { name: 'Your reply in Portuguese' })
    await user.click(within(preview).getByRole('button', { name: 'Back to editing' }))

    expect(screen.queryByRole('group', { name: 'Your reply in Portuguese' })).toBeNull()
    expect(screen.getByPlaceholderText('Write in English. You will see it in Portuguese before it goes.')).toHaveValue(
      'We are so sorry. The cleaners are on their way.',
    )
    expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(0)
  })

  it('says why when there is no translation, and sends nothing', async () => {
    const user = userEvent.setup()
    const server = renderThread()
    server.on('POST conversations/con_1/translate-reply', {
      body: { data: null, reason: 'Translation unavailable. Claude is at its request limit.', was_sent: false },
    })

    await bubbleOf(TRANSLATED)
    await user.click(screen.getByRole('switch', { name: 'Write in English, send in Portuguese' }))
    await user.type(screen.getByPlaceholderText(/Write in English/), 'Thanks!')
    await user.click(screen.getByRole('button', { name: 'Translate to Portuguese' }))

    expect(await screen.findByText('Translation unavailable. Claude is at its request limit.')).toBeInTheDocument()
    expect(screen.queryByRole('group', { name: 'Your reply in Portuguese' })).toBeNull()
    expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(0)
  })

  it('schedules the translation the person read, keeping what they wrote', async () => {
    const server = renderThread()
    server.on('POST conversations/con_1/scheduled', { status: 201, body: { data: { id: 'sch_1' } } })
    const user = userEvent.setup()
    server.on('POST conversations/con_1/translate-reply', { body: { data: TRANSLATION, reason: null, was_sent: false } })

    await bubbleOf(TRANSLATED)
    await user.click(screen.getByRole('button', { name: /Schedule/ }))
    await user.click(screen.getByRole('switch', { name: 'Write in English, send in Portuguese' }))
    await user.type(screen.getByPlaceholderText(/Write in English/), 'See you tomorrow.')
    await user.click(screen.getByRole('button', { name: 'Translate to Portuguese' }))

    const preview = await screen.findByRole('group', { name: 'Your reply in Portuguese' })
    // Not until a time is chosen.
    expect(within(preview).getByRole('button', { name: 'Schedule in Portuguese' })).toBeDisabled()
    await user.click(screen.getByRole('tab', { name: 'Date and time' }))
    fireEvent.change(screen.getByLabelText('Send on'), { target: { value: '2030-01-10T15:00' } })
    await user.click(within(preview).getByRole('button', { name: 'Schedule in Portuguese' }))

    await waitFor(() => expect(server.callsTo('POST', 'conversations/con_1/scheduled')).toHaveLength(1))
    const body = server.callsTo('POST', 'conversations/con_1/scheduled')[0]?.body as Record<string, unknown>
    expect(body.body).toBe(TRANSLATION.text)
    expect(body.translation).toEqual({
      original: 'See you tomorrow.',
      source_language: 'en',
      target_language: 'pt',
      provider: 'claude',
      edited: false,
    })
    expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(0)
  })

  it('offers nothing when the guest writes in the inbox’s own language', async () => {
    renderThread({ translation: state({ guest_language: 'en', guest_language_name: 'English' }) })

    await bubbleOf(TRANSLATED)
    expect(screen.queryByRole('switch', { name: /send in/ })).toBeNull()
  })

  it('sends in the ordinary way with the switch off', async () => {
    const user = userEvent.setup()
    const server = renderThread()
    server.on('POST conversations/con_1/messages', {
      status: 201,
      body: { data: message({ id: 'msg_reply', body: 'sent' }), notice: null, held_draft: null },
    })

    await bubbleOf(TRANSLATED)
    await user.type(screen.getByPlaceholderText('Reply to the guest…'), 'Obrigado!')
    await user.click(screen.getByRole('button', { name: 'Send' }))

    await waitFor(() => expect(server.callsTo('POST', 'conversations/con_1/messages')).toHaveLength(1))
    expect(server.callsTo('POST', 'conversations/con_1/messages')[0]?.body).toEqual({ body: 'Obrigado!' })
    expect(server.callsTo('POST', 'conversations/con_1/translate-reply')).toHaveLength(0)
  })
})

describe('the conversation list', () => {
  it('shows the latest guest message in the inbox’s language when it was translated', async () => {
    stubApi({
      'GET auth/me': { body: session({ permissions: ['messages.view'] }) },
      'GET organization/announcements': { body: { data: [], meta: { maintenance_notice: null } } },
      'GET conversations/summary': { body: { data: {} } },
      'GET conversations': {
        body: page([
          conversation({
            last_message_preview: ORIGINAL,
            last_message_translation: { text: TRANSLATED, source_language: 'pt', source_language_name: 'Portuguese' },
          }),
        ]),
      },
      'GET conversations/con_1': { body: { data: conversation({ messages: [guestMessage()], translation: state() }) } },
      'GET conversations/con_1/scheduled': { body: { data: [] } },
      'GET conversations/con_1/reply-suggestions': { body: { data: null } },
    })

    renderWithProviders(<InboxPage />)

    const row = await screen.findByTitle('Translated from Portuguese')
    expect(row).toHaveTextContent(TRANSLATED)
  })
})
