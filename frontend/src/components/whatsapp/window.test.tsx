import type { ReactNode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { act, renderHook } from '@testing-library/react'
import { QueryClient, QueryClientProvider, type InfiniteData } from '@tanstack/react-query'
import { ApiError } from '@/api/client'
import type { Conversation, InboxSummary, Paginated, WhatsAppConnection } from '@/api/types'
import { connectionPayload, isWindowClosedError } from '@/api/whatsapp'
import { markReadLocally } from '@/lib/inboxCache'
import { conversation } from '@/test/fixtures'
import { connectedWhatsApp, whatsappConversation } from '@/test/whatsappFixtures'
import { categoryLabel, fillTemplate, templatePieces } from './templates'
import { timeLeftText, useWhatsAppWindow, windowState } from './window'

/**
 * The WhatsApp Inbox's working parts (round 11): the 24-hour window and its
 * clock, filling in a template, what the connection form sends, and the
 * counts kept apart from the Inbox's.
 */

const NOW = Date.parse('2026-12-18T12:00:00Z')

describe('the 24-hour window', () => {
  it('is open until the moment it closes', () => {
    const whatsapp = { phone: '+905551234567', profile_name: null, window_open: true, window_closes_at: '2026-12-18T15:12:00Z' }

    expect(windowState(whatsapp, NOW)).toMatchObject({ open: true, leftMs: (3 * 60 + 12) * 60_000 })
    expect(windowState(whatsapp, Date.parse('2026-12-18T15:12:00Z')).open).toBe(false)
  })

  it('is closed when the server says so, or refused free text', () => {
    const open = { phone: '+905551234567', profile_name: null, window_open: true, window_closes_at: '2026-12-18T15:12:00Z' }

    expect(windowState({ ...open, window_open: false }, NOW).open).toBe(false)
    expect(windowState({ ...open, window_open: false, window_closes_at: null }, NOW).open).toBe(false)
    expect(windowState(open, NOW, true).open).toBe(false)
  })

  it('says the time left in hours and minutes', () => {
    expect(timeLeftText((3 * 60 + 12) * 60_000 + 59_000)).toBe('3 h 12 min')
    expect(timeLeftText(2 * 60 * 60_000)).toBe('2 h')
    expect(timeLeftText(45 * 60_000)).toBe('45 min')
    expect(timeLeftText(30_000)).toBe('under 1 min')
  })
})

describe('the window on screen', () => {
  afterEach(() => {
    vi.useRealTimers()
  })

  function wrapper({ children }: { children: ReactNode }) {
    return <QueryClientProvider client={new QueryClient()}>{children}</QueryClientProvider>
  }

  it('closes when its time runs out, without the thread being read again', () => {
    vi.useFakeTimers()
    vi.setSystemTime(NOW)
    const thread = whatsappConversation({
      whatsapp: { phone: '+905551234567', profile_name: null, window_open: true, window_closes_at: '2026-12-18T12:45:00Z' },
    })

    const { result } = renderHook(() => useWhatsAppWindow(thread, { error: null, submittedAt: 0 }, { dataUpdatedAt: NOW }), {
      wrapper,
    })

    act(() => {
      vi.advanceTimersByTime(1)
    })
    expect(result.current).toMatchObject({ open: true })
    expect(timeLeftText(result.current?.leftMs ?? 0)).toBe('45 min')

    act(() => {
      vi.advanceTimersByTime(30 * 60_000)
    })
    expect(timeLeftText(result.current?.leftMs ?? 0)).toBe('15 min')

    act(() => {
      vi.advanceTimersByTime(15 * 60_000 + 1_000)
    })
    expect(result.current).toMatchObject({ open: false, leftMs: null })
  })

  it('reads as closed once the server refused free text for it, until the thread is read again', () => {
    const thread = whatsappConversation()
    const refused = new ApiError(422, 'The 24-hour WhatsApp window is closed.', {}, { code: 'whatsapp_window_closed' })

    const before = renderHook(() => useWhatsAppWindow(thread, { error: refused, submittedAt: 2_000 }, { dataUpdatedAt: 1_000 }), {
      wrapper,
    })
    expect(before.result.current?.open).toBe(false)

    const after = renderHook(() => useWhatsAppWindow(thread, { error: refused, submittedAt: 2_000 }, { dataUpdatedAt: 3_000 }), {
      wrapper,
    })
    expect(after.result.current?.open).toBe(true)
  })

  it('is nothing for a thread that is not on WhatsApp', () => {
    const { result } = renderHook(() => useWhatsAppWindow(conversation(), { error: null, submittedAt: 0 }, { dataUpdatedAt: 0 }), {
      wrapper,
    })

    expect(result.current).toBeNull()
  })
})

describe('a refusal for the window', () => {
  it('is told apart from any other refusal', () => {
    expect(isWindowClosedError(new ApiError(422, 'Closed.', {}, { code: 'whatsapp_window_closed' }))).toBe(true)
    expect(isWindowClosedError(new ApiError(422, 'The body is required.', { body: ['Required.'] }, {}))).toBe(false)
    expect(isWindowClosedError(new ApiError(500, 'Closed.', {}, { code: 'whatsapp_window_closed' }))).toBe(false)
    expect(isWindowClosedError(new Error('Closed.'))).toBe(false)
  })
})

describe('a template', () => {
  it('is filled in where its placeholders are', () => {
    expect(fillTemplate('Hi {{1}}, your stay at {{2}} starts tomorrow.', ['Marta', 'Casa Azul'])).toBe(
      'Hi Marta, your stay at Casa Azul starts tomorrow.',
    )
    expect(fillTemplate('Hi {{1}}, see you on {{ 2 }}.', ['Marta'])).toBe('Hi Marta, see you on {{2}}.')
  })

  it('keeps the words around the values as Meta approved them', () => {
    expect(templatePieces('{{1}} and {{2}}', ['a', ''])).toEqual([
      { kind: 'value', number: 1, value: 'a' },
      { kind: 'text', text: ' and ' },
      { kind: 'value', number: 2, value: '' },
    ])
  })

  it('names its category for people', () => {
    expect(categoryLabel('UTILITY')).toBe('Utility')
    expect(categoryLabel('MARKETING')).toBe('Marketing')
  })
})

describe('the connection form', () => {
  it('sends a secret only when one was typed', () => {
    expect(
      connectionPayload({
        phone_number_id: ' 1065 ',
        business_account_id: '1022',
        access_token: '  ',
        app_secret: 'shh',
        verify_token: '',
        default_property_id: '',
      }),
    ).toEqual({ phone_number_id: '1065', business_account_id: '1022', app_secret: 'shh', default_property_id: null })
  })
})

describe('the counts, opening an unread WhatsApp thread', () => {
  function inboxSummary(): InboxSummary {
    return { all: 5, inbox: 5, unread: 2, awaiting_reply: 1, mine: 0, unassigned: 0, needs_help: 0, longest_wait_minutes: null }
  }

  function cached(client: QueryClient, thread: Conversation, view: object) {
    const list: InfiniteData<Paginated<Conversation>, unknown> = {
      pages: [
        {
          data: [thread],
          links: { first: null, last: null, prev: null, next: null },
          meta: { current_page: 1, from: 1, last_page: 1, per_page: 30, to: 1, total: 1 },
        },
      ],
      pageParams: [1],
    }
    client.setQueryData(['conversations', view], list)
  }

  it('lowers the WhatsApp Inbox counts and its badge, and leaves the Inbox counts alone', () => {
    const client = new QueryClient()
    const summary = inboxSummary()
    client.setQueryData(['conversations', 'summary'], { data: summary })
    client.setQueryData(['conversations', 'summary', 'whatsapp'], { data: summary })
    client.setQueryData<{ data: WhatsAppConnection }>(['whatsapp', 'connection'], { data: connectedWhatsApp({ unread: 2 }) })
    cached(client, whatsappConversation({ unread_count: 3 }), { channel: 'whatsapp' })

    markReadLocally(client, 'con_1')

    expect(client.getQueryData<{ data: InboxSummary }>(['conversations', 'summary'])?.data.unread).toBe(2)
    expect(client.getQueryData<{ data: InboxSummary }>(['conversations', 'summary', 'whatsapp'])?.data.unread).toBe(1)
    expect(client.getQueryData<{ data: WhatsAppConnection }>(['whatsapp', 'connection'])?.data.unread).toBe(1)
  })

  it('still lowers the Inbox counts for any other thread', () => {
    const client = new QueryClient()
    const summary = inboxSummary()
    client.setQueryData(['conversations', 'summary'], { data: summary })
    client.setQueryData(['conversations', 'summary', 'whatsapp'], { data: summary })
    cached(client, conversation({ unread_count: 1 }), {})

    markReadLocally(client, 'con_1')

    expect(client.getQueryData<{ data: InboxSummary }>(['conversations', 'summary'])?.data.unread).toBe(1)
    expect(client.getQueryData<{ data: InboxSummary }>(['conversations', 'summary', 'whatsapp'])?.data.unread).toBe(2)
  })
})
