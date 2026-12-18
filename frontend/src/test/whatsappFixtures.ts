import type { Conversation, ConversationWhatsApp, WhatsAppConnection, WhatsAppTemplate } from '@/api/types'
import { conversation } from '@/test/fixtures'

/**
 * The WhatsApp Inbox's own fixtures (round 11). The number, the names and the
 * ids are made up.
 */

/** Nothing connected, as the server answers before anybody sets it up. */
export function whatsappConnection(overrides: Partial<WhatsAppConnection> = {}): WhatsAppConnection {
  return {
    connected: false,
    status: 'not_connected',
    account_id: null,
    phone_number_id: null,
    business_account_id: null,
    display_phone_number: null,
    verified_name: null,
    quality_rating: null,
    default_property_id: null,
    webhook_url: null,
    webhook_verified_at: null,
    last_webhook_at: null,
    last_checked_at: null,
    last_error: null,
    secrets: { access_token: false, app_secret: false, verify_token: false },
    unread: 0,
    can_manage: true,
    ...overrides,
  }
}

/** A number that is connected and working, every secret saved. */
export function connectedWhatsApp(overrides: Partial<WhatsAppConnection> = {}): WhatsAppConnection {
  return whatsappConnection({
    connected: true,
    status: 'connected',
    account_id: 'cha_wa1',
    phone_number_id: '106540352242922',
    business_account_id: '102290129340398',
    display_phone_number: '+90 555 123 45 67',
    verified_name: 'Casa Azul Stays',
    quality_rating: 'GREEN',
    webhook_url: 'https://habitat.test/api/v1/webhooks/whatsapp/cha_wa1',
    webhook_verified_at: '2026-12-18T09:00:00+00:00',
    last_webhook_at: '2026-12-18T09:30:00+00:00',
    last_checked_at: '2026-12-18T09:00:00+00:00',
    secrets: { access_token: true, app_secret: true, verify_token: true },
    ...overrides,
  })
}

/** A guest's WhatsApp, its window open for another `minutesLeft` minutes from now. */
export function openWindow(minutesLeft: number, overrides: Partial<ConversationWhatsApp> = {}): ConversationWhatsApp {
  return {
    phone: '+905551234567',
    profile_name: 'Marta',
    window_open: true,
    window_closes_at: new Date(Date.now() + minutesLeft * 60_000).toISOString(),
    ...overrides,
  }
}

/** A guest's WhatsApp whose window closed an hour ago. */
export function closedWindow(overrides: Partial<ConversationWhatsApp> = {}): ConversationWhatsApp {
  return {
    phone: '+905551234567',
    profile_name: 'Marta',
    window_open: false,
    window_closes_at: new Date(Date.now() - 60 * 60_000).toISOString(),
    ...overrides,
  }
}

/** A WhatsApp thread: the channel says so and the window comes with it. */
export function whatsappConversation(overrides: Partial<Conversation> = {}): Conversation {
  return conversation({
    title: 'Marta Silva',
    subject: null,
    channel: 'whatsapp',
    whatsapp: openWindow(3 * 60 + 12),
    ...overrides,
  })
}

/** An approved template with two values to fill in. */
export function whatsappTemplate(overrides: Partial<WhatsAppTemplate> = {}): WhatsAppTemplate {
  return {
    name: 'stay_reminder',
    language: 'en_US',
    category: 'UTILITY',
    header: 'Your stay',
    body: 'Hi {{1}}, your stay at {{2}} starts tomorrow.',
    footer: 'Reply here with any question.',
    parameters: 2,
    ...overrides,
  }
}
