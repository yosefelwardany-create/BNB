import { queryOptions, useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query'
import { api, ApiError } from '@/api/client'
import { FRESH, INBOX_POLL_MS, type InboxChannel } from '@/api/queries'
import type { Message, WhatsAppConnection, WhatsAppTemplate } from '@/api/types'

/**
 * The WhatsApp Inbox (round 11): one WhatsApp Business number per account,
 * through Meta's WhatsApp Business Platform.
 *
 * Credentials go up and never come back: the connection only says which of
 * them are saved. Nothing here reaches Meta directly; the server checks the
 * token, receives the webhook and sends the messages.
 */

/** The channel the conversation endpoints are asked for to see WhatsApp's threads. */
export const WHATSAPP_CHANNEL: InboxChannel = 'whatsapp'

type ConnectionAnswer = { data: WhatsAppConnection }

export const WHATSAPP_CONNECTION_KEY = ['whatsapp', 'connection'] as const

/**
 * The connection, its status and the unread count. One entry for the
 * navigation's badge (which polls it), the WhatsApp Inbox and its
 * connection screen.
 */
export const whatsappConnectionQuery = () =>
  queryOptions({
    queryKey: WHATSAPP_CONNECTION_KEY,
    queryFn: () => api.get<ConnectionAnswer>('whatsapp/connection'),
    staleTime: FRESH.live,
    refetchOnWindowFocus: true,
    retry: false,
  })

/** The approved templates, read from Meta by the server (and cached there briefly). */
export const whatsappTemplatesQuery = () =>
  queryOptions({
    queryKey: ['whatsapp', 'templates'] as const,
    queryFn: () => api.get<{ data: WhatsAppTemplate[] }>('whatsapp/templates'),
    staleTime: FRESH.list,
    retry: false,
  })

/**
 * The unread WhatsApp conversations, for the navigation's badge. Polled with
 * the inbox counts; nothing while no number is connected.
 */
export function useWhatsAppUnread(enabled: boolean): number {
  const connection = useQuery({ ...whatsappConnectionQuery(), enabled, refetchInterval: INBOX_POLL_MS })
  const data = connection.data?.data

  return data?.connected === true && typeof data.unread === 'number' ? data.unread : 0
}

/** What the connection form holds. Secrets are blank unless somebody typed a new one. */
export interface WhatsAppConnectionForm {
  phone_number_id: string
  business_account_id: string
  access_token: string
  app_secret: string
  verify_token: string
  default_property_id: string
}

const SECRETS = ['access_token', 'app_secret', 'verify_token'] as const

/**
 * The PUT body. A secret left blank is left out, so the saved one is kept:
 * an empty string would read as "remove it", and a secret is never sent back
 * to the browser to be sent up again.
 */
export function connectionPayload(form: WhatsAppConnectionForm): Record<string, string | null> {
  const body: Record<string, string | null> = {
    phone_number_id: form.phone_number_id.trim(),
    business_account_id: form.business_account_id.trim(),
    default_property_id: form.default_property_id === '' ? null : form.default_property_id,
  }

  for (const secret of SECRETS) {
    const value = form[secret].trim()
    if (value !== '') body[secret] = value
  }

  return body
}

/** Put the server's answer where the badge and both screens read it. */
function remember(client: QueryClient, answer: ConnectionAnswer) {
  client.setQueryData(whatsappConnectionQuery().queryKey, answer)
  // Whatever was read from Meta before belongs to the previous credentials.
  void client.invalidateQueries({ queryKey: ['whatsapp', 'templates'] })
}

/** Save and check: the server tries the token against Meta before keeping anything. */
export function useSaveWhatsAppConnection() {
  const client = useQueryClient()

  return useMutation({
    mutationFn: (form: WhatsAppConnectionForm) => api.put<ConnectionAnswer>('whatsapp/connection', connectionPayload(form)),
    onSuccess: (answer) => remember(client, answer),
  })
}

/** Check again: the same test against Meta, with the saved credentials. */
export function useCheckWhatsAppConnection() {
  const client = useQueryClient()

  return useMutation({
    mutationFn: () => api.post<ConnectionAnswer>('whatsapp/connection/check'),
    onSuccess: (answer) => remember(client, answer),
  })
}

/** Forget the credentials. The conversations and their messages stay. */
export function useDisconnectWhatsApp() {
  const client = useQueryClient()

  return useMutation({
    mutationFn: () => api.delete<ConnectionAnswer>('whatsapp/connection'),
    onSuccess: (answer) => remember(client, answer),
  })
}

export interface TemplateSend {
  name: string
  language: string
  /** The values for {{1}}, {{2}}..., in order. */
  parameters: string[]
}

/** Send an approved template on a WhatsApp conversation, open window or not. */
export function useSendWhatsAppTemplate(conversationId: string) {
  return useMutation({
    mutationFn: (template: TemplateSend) =>
      api.post<{ data: Message }>(`conversations/${conversationId}/whatsapp-template`, template),
  })
}

/** The server refused free text because the conversation's 24-hour window is closed. */
export function isWindowClosedError(error: unknown): boolean {
  if (!(error instanceof ApiError) || error.status !== 422) return false

  const payload = error.payload

  return typeof payload === 'object' && payload !== null && (payload as { code?: unknown }).code === 'whatsapp_window_closed'
}
