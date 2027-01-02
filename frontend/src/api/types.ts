import type { ScheduleTimingRule } from './scheduling'
import type { DisplayPreferences } from '@/lib/datetime'
import type { GuestReviewState } from './guestReviews'
import type { ChangeConflicts, ChangeDecision, ChangeOutcome, ChangeSummary } from './changeRequests'
/**
 * The API's response shapes.
 *
 * Money always arrives as an object carrying the integer minor units, the
 * currency and a preformatted decimal string. The frontend never does
 * arithmetic on a formatted string, and never divides by 100 itself.
 */

export interface Money {
  amount: number
  currency: string
  formatted: string
}

export interface Paginated<T> {
  data: T[]
  links: { first: string | null; last: string | null; prev: string | null; next: string | null }
  meta: { current_page: number; from: number | null; last_page: number; per_page: number; to: number | null; total: number }
}

export interface SessionUser {
  id: string
  first_name: string
  last_name: string | null
  name: string
  email: string
  phone: string | null
  timezone: string
  locale: string
  /** How dates and times are written for this person, and their pinned pages; absent from older sessions. */
  display?: DisplayPreferences & {
    /** Sidebar paths pinned to the top, in the person's order. */
    pinned_nav?: string[]
    /** The "New" labels this person has put away or whose feature they used. */
    seen_features?: string[]
    /** °C or °F for the dashboard's weather; "auto" follows the account's country. */
    temperature_unit?: 'auto' | 'c' | 'f'
    /** The faint moving background; on unless turned off. Reduced motion always wins. */
    background_animation?: boolean
    /** Start every inbox chat with the agent's held replies folded away; off unless turned on. */
    inbox_hide_held_replies?: boolean
    /** The extra details the inbox's thread header always shows; the local time to begin with. */
    inbox_header_details?: string[]
  }
  status: string
  email_verified: boolean
  mfa_enabled: boolean
  last_login_at: string | null
}

export interface OrganizationSummary {
  id: string
  name: string
  slug: string
  status: string
  base_currency: string
  timezone: string
  default_portal?: string
}

export interface LoginResponse {
  user: SessionUser
  organizations: OrganizationSummary[]
  token?: string
  token_expires_at?: string
}

/**
 * What a correct password returns when a second factor is enabled.
 *
 * Deliberately carries no user, no token and nothing else: the reference
 * identifies a pending sign-in and authorises nothing.
 */
export interface MfaChallengeResponse {
  mfa_required: true
  challenge: { reference: string; expires_in: number }
  message: string
}

export interface MfaStatus {
  enabled: boolean
  confirmed_at: string | null
  /** A count, never the codes — only hashes are stored. */
  recovery_codes_remaining: number
}

export interface MeResponse {
  user: SessionUser
  /**
   * Null for a platform administrator, who holds no membership anywhere —
   * governing the platform does not require a seat in a customer's company.
   */
  organization: (OrganizationSummary & { locale: string; branding: unknown }) | null
  membership: {
    id: string
    job_title: string | null
    default_portal: string
    restricted_to_properties: boolean
    roles: { id: string; slug: string; name: string }[]
  } | null
  permissions: string[]
  is_platform_admin: boolean
  restricted_property_ids: string[] | null
  /**
   * The accounts this session may act for: every client account for the
   * platform owner, the companies they belong to for everybody else. Returned
   * here as well as at sign-in so a reload keeps the account selector.
   */
  organizations: OrganizationSummary[]
  /**
   * Habitat Home for this person: their homepage (`on`), in the menu while the
   * dashboard stays the homepage (`available`), or neither. Missing is `off`.
   */
  home?: 'on' | 'available' | 'off'
}

export interface HostexProperty {
  channel_type?: string | null
  missing_fields?: string[]
  amenities_status?: 'missing' | 'unsupported' | 'partial' | 'imported'
  unmatched_amenities?: number
  property_id?: string
  listing_id?: string
  url?: string
  shelf_status?: string
  synced_at?: string
  limitations?: string[]
  price_rules?: Record<string, unknown> & { listing_currency?: string | null; base_price?: number; cleaning_fee?: number; check_in_start_time?: number | string; check_out_before?: number }
  calendar_coverage?: { from: string; to: string; synced_at: string }
  calendar?: { date: string; price: SourceMoney | null; inventory: number | null; restrictions: Record<string, unknown> | null }[]
}
export interface Property {
  hostex?: HostexProperty | null
  photos?: { id: string; url: string | null; caption: string | null; is_cover: boolean }[]
  id: string
  name: string
  internal_name: string | null
  display_name: string
  slug: string
  property_type: string
  property_type_label: string
  rental_kind: string
  status: string
  is_multi_unit: boolean
  tracks_availability_per_unit: boolean
  /**
   * Optional because the property list is not the only thing that returns a
   * property: older fixtures and narrower payloads have none, and a card that
   * assumed one would blank the whole page over a missing object.
   */
  agent?: PropertyAgentSummary
  /** Present on the property list, which counts them for the card. */
  helpers_count?: number
  /** Present only where the caller asked for the relation. */
  helpers?: PropertyHelper[]
  portfolio_id: string | null
  address: {
    line_1: string | null
    line_2: string | null
    city: string | null
    state: string | null
    postal_code: string | null
    country_code: string | null
    latitude: number | null
    longitude: number | null
  }
  timezone: string
  currency: string
  local_time: string
  capacity: {
    bedrooms: number
    bathrooms: number
    beds: number
    max_occupancy: number
    max_pets: number
  }
  pricing: {
    base_rate: Money
    cleaning_fee: Money
    security_deposit?: Money
    extra_guest_fee?: Money
    extra_guest_after?: number | null
    minimum_nights: number
    maximum_nights: number | null
    instant_book: boolean
  }
  counts?: { units: number; listings: number }
  // Present on a single property, absent from list responses — which is why
  // both are optional rather than assumed.
  content?: {
    summary: string | null
    description: string | null
    space_description: string | null
    neighbourhood_description: string | null
    transit_description: string | null
    house_rules: string | null
    check_in_instructions: string | null
    check_out_instructions: string | null
    /** Round 8: where to park, for `{{ parking }}` in messages. */
    parking_instructions?: string | null
  }
  arrival?: {
    check_in_time: string | null
    check_out_time: string | null
    check_in_until: string | null
    check_in_method: string | null
  }
  /**
   * Arrival secrets, on a single property and only for a role allowed them.
   *
   * Absent is not the same as empty: a colleague without the permission gets no
   * `access` key at all, and a form that treated that as "no Wi-Fi recorded"
   * would invite them to overwrite what is there.
   */
  access?: {
    wifi_network: string | null
    wifi_password: string | null
    door_code: string | null
    access_notes: string | null
  }
  amenities?: Amenity[]
  created_at: string | null
}

export interface Amenity {
  id: string
  key: string
  name: string
  category: string | null
  is_highlight: boolean
  /** Custom amenities cannot be published to a channel; platform ones can. */
  is_mappable: boolean
}

export interface Listing {
  id: string
  property_id: string
  name: string
  status: string
  is_primary: boolean
  is_bookable: boolean
  inventory_scope: string
  /** What a guest sees — falls back to the property's name. */
  title: string
  /** The title column itself: null when the listing has none of its own. */
  own_title?: string | null
  currency: string
  pricing: {
    base_rate: Money
    cleaning_fee: Money
    minimum_nights: number
    maximum_nights: number | null
  }
  overridden_fields: string[]
  published_at: string | null
  /** Present on the list endpoints, which load it for exactly this reason. */
  property?: Pick<Property, 'id' | 'name' | 'status'>
  /**
   * The effective value of every inheritable field — the listing's own where it
   * has one, the property's otherwise. Only on `GET listings/{id}`.
   *
   * Read together with `overridden_fields`, which names the ones the listing owns:
   * for those two, `resolved` is the listing's own value, and for the rest it is
   * what the listing is inheriting.
   */
  resolved?: Record<string, string | number | boolean | null>
}

export interface SourceMoney { amount: number | null; currency: string | null; formatted: string }
export interface HostexReservation {
  reservation_code: string | null
  stay_code: string | null
  channel_type: string | null
  channel_id: string | null
  guest_notes?: string | null
  host_notes?: string | null
  guest_details?: { id?: string | number; name?: string; email?: string; phone?: string; country?: string; is_booker?: boolean }[]
  synced_at: string | null
  limitations: string[]
  financials: {
    accommodation: SourceMoney | null
    cleaning_fee: SourceMoney | null
    reservation_rate: SourceMoney | null
    order_rate: SourceMoney | null
    commission: SourceMoney | null
    order_commission: SourceMoney | null
    tax: SourceMoney | null
    refund_detail: SourceMoney | null
    average_nightly_accommodation: SourceMoney | null
    guest_total: SourceMoney | null
    host_payout: SourceMoney | null
    payout_status: string | null
    payment: { scope?: 'order'; status?: string | null; total_amount?: SourceMoney | null; received_amount?: SourceMoney | null; balance_amount?: SourceMoney | null } | null
    details: { type: string | null; description: string | null; money: SourceMoney | null }[]
    additional_fees: { name: string | null; money: SourceMoney | null }[]
  }
}

/** An Airbnb inquiry: what Habitat sent it, and whether it can be answered from here. */
export interface InquiryAnswerState {
  sent: {
    type: 'preapproval' | 'special_offer'
    total_price?: number
    currency?: string
    answered_at: string
    answered_by?: string
    /** The property's agent sent it, on the switch a person turned on. */
    by_agent?: boolean
  } | null
  can_preapprove: boolean
  can_offer: boolean
  reason: string | null
  /**
   * What the agent made of it where it may pre-approve: left for a person,
   * and why. Null when it never looked or it pre-approved.
   */
  auto?: { status: 'skipped' | 'failed'; reasons: string[]; at: string | null } | null
}

export interface Reservation {
  id: string
  confirmation_code: string
  inquiry_answer?: InquiryAnswerState | null
  display_reference?: string
  reference_label?: string
  external_confirmation_code?: string | null
  external_reservation_id?: string | null
  hostex?: HostexReservation | null
  status: string
  status_label: string
  status_colour: string
  blocks_inventory: boolean
  source: string
  /** Where the guest booked: `website`, `direct`, `airbnb`, `booking.com`, ... */
  booking_channel?: string
  property_id: string
  listing_id: string | null
  unit_id: string | null
  guest_id: string | null
  stay: {
    check_in_date: string
    check_out_date: string
    nights: number
    check_in_time: string | null
    check_out_time: string | null
    days_until_arrival: number
  }
  guests: { adults: number | null; children: number | null; infants: number | null; pets: number | null; total: number | null }
  currency: string | null
  financials: {
    accommodation: Money | null
    fees: Money | null
    taxes: Money | null
    discounts: Money | null
    grand_total: Money | null
    paid: Money | null
    refunded: Money | null
    balance_due: Money | null
    average_daily_rate: Money | null
  }
  guest?: Guest
  property?: Property
  /** The property's cover photo for the booking's card; null when it has none. Sent by the list only. */
  cover_photo_url?: string | null
  booked_at: string | null
  created_at: string | null
  /** Made on a booking website: a request waiting for the host has a deadline. */
  website_request?: {
    status: string
    mode: 'instant' | 'request'
    answer_by: string | null
    /** Cancelled after being paid on the client's Shopify store: what staff refund there. */
    refund_on_store?: { amount: Money; order_name: string; order_url: string | null } | null
  } | null
}

/** Where "Open on Airbnb" goes: Airbnb's conversation, else the reservation, else the host's inbox. */
export interface AirbnbLink {
  kind: 'thread' | 'reservation' | 'inbox'
  url: string
  label: string
}

export interface Guest {
  id: string
  /** The guest's latest thread here; absent without messages.view, null when there is none. */
  conversation?: { id: string; channel: string | null; airbnb_link: AirbnbLink | null } | null
  first_name: string
  last_name: string | null
  display_name: string
  email: string | null
  phone: string | null
  country_code: string | null
  language: string | null
  stats: {
    reservations: number
    nights: number
    lifetime_value: Money | null
    first_stay_date: string | null
    last_stay_date: string | null
    is_returning: boolean
  }
  /** The properties the guest stayed at or wrote to, for their agents. Sent by the list only. */
  property_ids?: string[]
}

export interface CalendarDay {
  source_available?: boolean | null
  source_synced_at?: string | null
  date: string
  available: boolean
  total_units: number
  sold_units: number
  blocked_units: number
  remaining_units: number
  occupancy_rate: number
  manually_blocked: boolean
  minimum_nights: number | null
  closed_to_arrival: boolean
  closed_to_departure: boolean
  rate_override: number | null
  /** The night's price in minor units, as channels are sent it: hand-set, else the listing's own after pricing rules. */
  rate?: number | null
  /**
   * Sent only for a night that is over: it is read-only, and its `rate` is
   * the price that was in effect where one was kept (`rate_source`): what it
   * was sold at, else its manual price, else none.
   */
  past?: boolean
  rate_source?: 'booked' | 'manual' | null
  note: string | null
  reservation_ids: string[]
  block_ids: string[]
  /**
   * Never sent by the server: set on this screen while a change to the night's
   * manual price is on its way ('clear' has no price to show until it lands).
   */
  pending?: 'set' | 'clear'
}

export interface CalendarRow {
  listing_id: string
  listing_name: string
  /** `draft`, `published` or `paused` — the calendar carries all three. */
  listing_status: string
  property_id: string
  property_name: string
  /**
   * A photo to know the row by: the property's cover, else its next usable
   * photo, else the listing's own; null when there is none and the grid
   * draws initials.
   */
  photo_url?: string | null
  timezone: string
  currency: string
  /** The property's minimum nightly price in minor units of `currency`, or null when none applies. */
  floor?: number | null
  /** Automatic pricing is on for the property. */
  automatic_pricing?: boolean
  inventory_scope: string
  days: CalendarDay[]
  summary: { nights: number; sold: number; blocked: number; occupancy_rate: number }
}

export interface CalendarResponse {
  from: string
  to: string
  /** How far the calendar reaches: twelve months either side of `today`. */
  bounds?: { earliest: string; latest: string; today: string }
  listings: CalendarRow[]
  reservations: {
    id: string
    confirmation_code: string
    display_reference?: string
    property_id: string
    listing_id: string | null
    unit_id: string | null
    status: string
    status_colour: string
    guest_name: string | null
    check_in_date: string
    check_out_date: string
    nights: number
    guests: number | null
    source: string
    /** Where the guest booked: `website`, `direct`, `airbnb`, `booking.com`, ... */
    channel?: string
    /** The channel manager's own name for it, where it gave one. */
    channel_name?: string | null
    balance_due: number | null
    currency: string | null
  }[]
  blocks: {
    id: string
    property_id: string
    unit_id: string | null
    kind: string
    label: string
    start_date: string
    end_date: string
    nights: number
  }[]
}

export interface PriceQuote {
  currency: string
  nights: {
    date: string
    rate: Money
    base_rate: Money
    steps: { source: string; label: string; before: number; after: number; delta: number; description: string }[]
  }[]
  fees: QuoteLine[]
  discounts: QuoteLine[]
  taxes: QuoteLine[]
  totals: {
    accommodation: Money
    fees: Money
    discounts: Money
    taxes: Money
    grand_total: Money
    average_nightly_rate: Money
  }
  nights_count: number
  notices: string[]
}

export interface QuoteLine {
  kind: string
  code: string
  label: string
  description: string | null
  quantity: number
  amount: Money
  is_taxable: boolean
  is_refundable: boolean
  trace: Record<string, unknown>
}

// ---------------------------------------------------------------------------
// Operations
// ---------------------------------------------------------------------------

export interface Task {
  id: string
  reference: string
  kind: string
  kind_label: string
  title: string
  description: string | null
  status: string
  status_label: string
  status_colour: string
  priority: string
  priority_label: string
  priority_colour: string
  property_id: string
  property?: { id: string; name: string } | null
  unit_id: string | null
  reservation_id: string | null
  assigned_to_id: string | null
  is_assigned: boolean
  assignee?: { id: string; name: string } | null
  team_id: string | null
  vendor_id: string | null
  due_at: string | null
  started_at: string | null
  completed_at: string | null
  is_overdue: boolean
  breaches_sla: boolean
  /** A percentage, and only present when the checklist was loaded. */
  checklist_progress?: number
  /** What the lifecycle permits next, decided by the server's enum. */
  allowed_transitions: string[]
  billable_to: string | null
  estimated_minutes: number | null
}

/**
 * The operations board: a day's work already grouped by the server, so the
 * interface does not re-derive which column a task belongs in and then
 * disagree with the list view about it.
 *
 * Overdue work carries forward onto today's board rather than disappearing at
 * midnight, which is why it is a group of its own.
 */
export interface TaskBoard {
  date: string
  data: {
    unassigned: Task[]
    overdue: Task[]
    scheduled: Task[]
    completed: Task[]
  }
  summary: {
    total: number
    open: number
    overdue: number
    unassigned: number
    breaching_sla: number
  }
}

export interface Team {
  id: string
  name: string
  kind: string | null
  member_count?: number
  is_active: boolean
}

// ---------------------------------------------------------------------------
// Messaging
// ---------------------------------------------------------------------------

export interface Conversation {
  source_channel?: string | null
  id: string
  subject: string | null
  title: string
  status: string
  priority: string | null
  channel: string | null
  participant_type: string
  guest_id: string | null
  guest?: Guest | null
  reservation_id: string | null
  reservation?: Reservation | null
  /** The room the thread is about, where the channel said or a person chose. */
  listing_id?: string | null
  // Sent on every conversation, and the only thing that says which property's
  // knowledge base a question belongs to when the thread has no booking.
  property_id: string | null
  property?: Property | null
  assigned_to_id: string | null
  assignee?: { id: string; name: string } | null
  last_message_at: string | null
  last_message_preview: string | null
  last_message_direction: string | null
  unread_count: number
  messages_count: number
  /**
   * Handed to a person by the agent (a reply it held or could not send) and
   * not yet answered by one. Null otherwise.
   */
  needs_human?: {
    since: string
    reason: string | null
    /** The guest message it was handed over about; with the opened thread only. */
    evidence?: TagEvidence | null
  } | null
  /** On its property but on no room yet: a person chooses the room. */
  needs_room?: { since: string | null; reason: string | null } | null
  airbnb_link?: AirbnbLink | null
  /** Null until classified; an empty list when it is about nothing in particular. */
  topics?: ThreadTopic[] | null
  /** A guest waiting on us. The number the inbox is really sorted by. */
  is_awaiting_reply: boolean
  minutes_waiting: number | null
  first_response_minutes: number | null
  /**
   * List rows only: the room the guest is booked in (its listing), else the
   * property, so a row says where without opening the thread.
   */
  room?: { name: string; kind: 'listing' | 'property' } | null
  /** List rows only: the property's agent, by face and name. */
  agent?: ConversationAgent | null
  /** The opened thread only: whether the agent is paused for this guest. */
  agent_pause?: AgentPauseState | null
  /**
   * List rows and the opened thread: whether the property's agent is
   * answering this guest on its own right now (switched on with automatic
   * replies, the thread open and answerable, not paused or handed over), and
   * in a few words why not. Absent from an older server.
   */
  agent_active?: boolean
  agent_state?: string
  agent_state_reason?: string
  /**
   * With the opened thread only: an Airbnb guest who has left and is waiting
   * for our review of them. Null when they are not.
   */
  pending_guest_review?: GuestReviewState | null
  messages?: Message[]
  /**
   * The latest guest message in the account's language, when it was
   * translated and is still the latest (absent from an older server).
   */
  last_message_translation?: {
    text: string
    source_language: string | null
    source_language_name: string | null
  } | null
  /** With the opened thread only: how its guest messages are translated. */
  translation?: ThreadTranslation
  /** What the composer may attach here. With the opened thread only. */
  attachments_support?: AttachmentsSupport
  /** List rows in the "Needs attention" queue only: why each is there. */
  attention_reasons?: AttentionReason[]
  /** Round 11: a WhatsApp thread's number and 24-hour window; null on every other channel. */
  whatsapp?: ConversationWhatsApp | null
}

// Round 11: the WhatsApp Inbox (routes/api.php, /whatsapp/*).

/**
 * A WhatsApp conversation's guest and the 24-hour customer service window:
 * free text may go only until 24 hours after the guest's latest message,
 * approved templates at any time. `window_closes_at` is null before the guest
 * has written at all.
 */
export interface ConversationWhatsApp {
  /** E.164, such as "+905551234567". */
  phone: string
  /** The name the guest set in WhatsApp. */
  profile_name: string | null
  window_open: boolean
  window_closes_at: string | null
}

/**
 * The account's one WhatsApp Business number. Credentials never leave the
 * server: `secrets` only says which of them are saved.
 */
export interface WhatsAppConnection {
  /** An account exists and its last check passed. */
  connected: boolean
  status: 'not_connected' | 'connected' | 'error'
  account_id: string | null
  phone_number_id: string | null
  business_account_id: string | null
  display_phone_number: string | null
  verified_name: string | null
  quality_rating: string | null
  /** Used when a sender matches no booking. */
  default_property_id: string | null
  /** The callback URL to paste into Meta; null until saved. */
  webhook_url: string | null
  webhook_verified_at: string | null
  last_webhook_at: string | null
  last_checked_at: string | null
  /** A sentence for people, never a secret. */
  last_error: string | null
  secrets: { access_token: boolean; app_secret: boolean; verify_token: boolean }
  /** Unread WhatsApp conversations, for the navigation's badge. */
  unread: number
  can_manage: boolean
}

/** An approved message template, as WhatsApp Manager has it. */
export interface WhatsAppTemplate {
  name: string
  language: string
  category: string
  header: string | null
  /** With {{1}}, {{2}} placeholders. */
  body: string
  footer: string | null
  /** How many {{n}} placeholders the body has. */
  parameters: number
}

/**
 * Whether an opened thread's guest messages are translated, and into what.
 *
 * `target_language` is null when the account switched translation off.
 * `guest_language` is what the guest last wrote in, which a reply may be sent
 * in; `pending` counts guest messages still being translated, so the thread
 * looks again shortly.
 */
export interface ThreadTranslation {
  available: boolean
  /** Why there are no translations, when there are none. */
  reason: string | null
  target_language: string | null
  target_language_name: string | null
  guest_language: string | null
  guest_language_name: string | null
  pending: number
  // Inbox tools (round 7): this chat's own switch, apart from the account.
  /** Whether this chat's guest messages are translated. */
  enabled?: boolean
  /** Whether the account translates guest messages. */
  account_enabled?: boolean
  /** How this chat differs from the account: on, off, or null to follow it. */
  chat_mode?: 'on' | 'off' | null
  model_available?: boolean
  model_reason?: string | null
}

/**
 * A guest message in the account's language, beside what they wrote.
 *
 * `translated` carries the text; `same_language` means there was nothing to
 * translate; `failed` means it could not be translated and the original is
 * shown. Shown only when `target_language` is the thread's.
 */
export interface MessageTranslation {
  status: 'translated' | 'same_language' | 'failed'
  source_language: string | null
  source_language_name: string | null
  target_language: string | null
  text: string | null
  translated_at: string | null
}

/** A reply sent in the guest's language: what the person wrote before it was translated. */
export interface SentTranslation {
  original: string
  source_language: string | null
  source_language_name: string | null
  target_language: string | null
  target_language_name: string | null
  /** The person changed the translation before sending it. */
  edited: boolean
}

/** A reply in the guest's language, for the person who wrote it to read before it goes. */
export interface ReplyTranslation {
  text: string
  source_language: string
  source_language_name: string
  target_language: string
  target_language_name: string
  provider: string
}

/** What a reply sent in translation tells the server about itself. */
export interface ReplyTranslationRecord {
  original: string
  source_language: string
  target_language: string
  provider?: string
  edited: boolean
}

/** Settings > Translation. */
export interface TranslationSettings {
  /** The language chosen, or `off`. The account's own language until somebody picks another. */
  translate_into: string
  account_language: string
  account_language_name: string
  target_language: string | null
  target_language_name: string | null
  available: boolean
  provider: string
  reason: string | null
  languages: { code: string; name: string }[]
}

/** The agent that answers a conversation's guest, as a list row shows it. */
export interface ConversationAgent {
  name: string
  initial: string
  avatar: string | null
  avatar_url: string | null
  /** Whether the property's agent is switched on at all. */
  enabled: boolean
}

/** One reason the agent is not answering this guest on its own. */
export interface AgentPauseReason {
  kind: 'manual' | 'topic' | 'handoff'
  /** The topic key (`review_risk`...), `manual` or `handoff`. */
  key: string
  label: string
  detail: string | null
  /** The whole reason in words, as the bar and the diagnostic show it. */
  text: string
  since: string | null
}

/**
 * The agent's pause for one guest. Derived: paused while a hand-off is open,
 * while the thread is flagged Review risk, Complaint or Money claim, or while
 * a person paused it; a person can let it answer again, until something new
 * happens.
 */
export interface AgentPauseState {
  paused: boolean
  reasons: AgentPauseReason[]
  since: string | null
  /** The last time a person let it answer again, and who. */
  resumed: { at: string; by: string | null } | null
  /** Whether the agent would otherwise answer this guest on its own. */
  answers_on_its_own: boolean
}

/**
 * What a conversation's composer may attach, and why not when it may not.
 *
 * A note always takes files; a reply only through a transport that carries
 * them (email, or a channel such as Channex), and only the types it carries.
 * `notice` is a warning to show beside the button, such as files being lost
 * at the next deploy.
 */
export interface AttachmentsSupport {
  reply: { allowed: boolean; reason: string | null; types: string[] | null }
  note: { allowed: boolean; reason: string | null; types: string[] | null }
  max_files: number
  max_bytes: number
  notice: string | null
}

/**
 * A photo or file on a message: a guest's from the channel, or one staff
 * attached. Read only through `href` (an API path that checks who may open
 * the conversation), never through a link of its own.
 */
export interface MessageAttachment {
  id: string
  message_id: string | null
  /** `unknown` until opened: the channel's link said nothing about it. */
  kind: 'image' | 'file' | 'unknown'
  name: string
  mime_type: string | null
  size: number | null
  source: 'channel' | 'upload'
  href: string
  thumbnail_href: string | null
  /** The channel did not carry this file, and why. */
  failure_reason: string | null
}

/** Who wrote a message: the guest, a person on the team, or the bot. */
export interface MessageSender {
  kind: 'guest' | 'staff' | 'bot' | 'owner'
  label: string
}

/** A message queued in a thread for a set date and time. */
export interface ScheduledMessage {
  id: string
  conversation_id: string
  body: string
  send_at: string
  status: 'pending' | 'sending' | 'sent' | 'failed' | 'cancelled'
  created_by?: { id: string; name: string } | null
  /** A person queued it, or a template a person switched on did. */
  source?: 'staff' | 'template'
  template?: { id: string; name: string } | null
  reservation_id?: string | null
  timing?: ScheduleTimingRule | null
  /** The rule its time follows, in words, while it follows one. */
  timing_label?: string | null
  edited_at?: string | null
  /** Written in the account's language and going in the guest's. */
  translation?: {
    original: string
    source_language: string | null
    target_language: string | null
    target_language_name: string | null
    edited: boolean
  } | null
  message_id: string | null
  failure_reason: string | null
  sent_at: string | null
  cancelled_at: string | null
  created_at: string | null
}

/** Counts for the inbox's filters and the navigation badge. */
export interface InboxSummary {
  all: number
  inbox: number
  unread: number
  awaiting_reply: number
  mine: number
  unassigned: number
  needs_help: number
  /** What threads still in play are about (absent from an older server). */
  inquiry?: number
  money_claim?: number
  complaint?: number
  check_in_issue?: number
  change_request?: number
  review_risk?: number
  /** Conversations needing a person now: the dashboard's attention card. */
  attention?: number
  /** The inbox's "Needs attention" queue (absent from an older server). */
  needs_attention?: number
  longest_wait_minutes: number | null
}

/**
 * Why a thread is in the inbox's "Needs attention" queue, for its pill: a
 * hand-over, an urgent topic, a change request, an arrival today without
 * the code sent, or a guest waiting (with how long).
 */
export interface AttentionReason {
  key: 'needs_help' | 'complaint' | 'money_claim' | 'review_risk' | 'pending_change' | 'arrival' | 'waiting'
  label: string
  since?: string
  minutes?: number
}

/** One row of the dashboard's "needs immediate staff intervention" card. */
export interface AttentionItem {
  id: string
  kind: 'needs_room' | 'held' | 'failed' | 'handed_over' | 'money_claim' | 'complaint'
  label: string
  reason: string | null
  guest: string | null
  property: string | null
  waiting_since: string | null
  minutes_waiting: number | null
}

/** A topic the classifier filed a thread under, with the words that put it there. */
export interface ThreadTopic {
  key: 'money_claim' | 'complaint' | 'check_in_issue' | 'change_request' | 'review_risk'
  label: string
  reason: string | null
  /**
   * Where the guest's words behind it are. Sent with the opened thread only,
   * never with the list; null when nothing the guest wrote points at it (a
   * review rated 3/5, or a quote the AI made up).
   */
  evidence?: TagEvidence | null
}

/**
 * The guest message behind a tag, and what in it to mark.
 *
 * `start` and `length` count characters of the message body as the server
 * reads them (code points, so an emoji is one), and `text` is what is there,
 * so a mark can be checked before it is drawn. Null for a whole message.
 */
export interface TagEvidence {
  message_id: string
  start: number | null
  length: number | null
  text: string | null
  /**
   * `words`: the words themselves. For a hand-over, the whole message
   * instead: `unsure` (the agent could not tell, or was below the property's
   * confidence floor), `held` (held for another reason) or `failed`.
   */
  kind: 'words' | 'unsure' | 'held' | 'failed'
}

export interface Message {
  id: string
  conversation_id: string
  sender?: MessageSender
  body: string
  body_html: string | null
  preview: string
  direction: string
  author_type: string
  author_name: string | null
  transport: string
  channel: string | null
  status: string
  is_internal_note: boolean

  // Provenance. A manager must always be able to tell what a person wrote,
  // what a template produced and what a model drafted.
  /**
   * What the agent did about this message, when it tried.
   *
   * Present only on a message an automatic reply was attempted for. `held`
   * means it drafted something and declined to send; `failed` means it could
   * not draft at all. Both leave the guest with nothing, which is why the
   * thread has to say which.
   */
  automatic_reply?: { status: string | null; detail: string | null }
  /** The reply the agent held for review, on the internal note that keeps it. */
  held_draft?: HeldDraft
  /** A guest message's translation into the account's language. */
  translation?: MessageTranslation
  /** A reply sent in the guest's language: what the person wrote. */
  sent_translation?: SentTranslation
  /** The message's language, where known (the guest's, from the channel, or the one a reply was sent in). */
  language?: string | null
  is_ai_generated: boolean
  template_id: string | null
  automation_rule_id: string | null

  sent_at: string | null
  delivered_at: string | null
  failed_at: string | null
  failure_reason: string | null

  /** Photos and files, shown as files: never as the channel's link. */
  attachments?: MessageAttachment[]

  /**
   * Whether anything actually left the building. A message recorded by a
   * local transport is never shown to an operator as delivered.
   */
  delivery: {
    transport: string | null
    simulated: boolean
    reason: string | null
    fallback_from: string | null
  } | null

  created_at: string
}

/**
 * A reply the agent held for review, kept on an internal note.
 *
 * `pending` until a person sends or discards it; `sending` while a send is in
 * flight (somebody else's click, usually). A send the channel refused leaves
 * it `pending`, with `last_failure`, so it can be tried again.
 */
export interface HeldDraft {
  reply: string
  reason: string
  for_message_id: string | null
  /** Written by the local provider, not a model. */
  is_simulated: boolean
  /** `superseded`: put away because a reply went to the guest after it. */
  state: 'pending' | 'sending' | 'sent' | 'discarded' | 'superseded'
  sent_message_id: string | null
  edited: boolean | null
  /** Sent, but only recorded: no live transport carried it. */
  delivery_simulated: boolean | null
  /** Who sent or discarded it, and when. */
  by: string | null
  at: string | null
  last_failure: { reason: string | null; at: string | null } | null
  /** Put out of the way with its X: never drawn on the thread. Absent from an older server. */
  dismissed?: boolean
}

/**
 * One thing the agent might learn from a reply a person sent: a knowledge
 * entry to save, or to edit first. `current_content` is what the entry under
 * that topic says now, when saving would replace it.
 */
export interface ReplyLearning {
  topic: string
  content: string
  kind: string
  current_content: string | null
}

// ---------------------------------------------------------------------------
// Financials
// ---------------------------------------------------------------------------

export interface Payment {
  id: string
  reference: string
  kind: string
  kind_label: string
  status: string
  status_label: string
  status_colour: string
  amount: Money
  captured_amount: Money
  refunded_amount: Money
  refundable_amount: Money
  capturable_amount: Money
  currency: string
  method: string | null
  provider: string | null
  /** No live processor handled this. Shown wherever a payment is shown. */
  is_simulated: boolean
  /** Whether the money is ours to hold, or a channel's. */
  is_collected_by_us: boolean
  instrument_brand: string | null
  instrument_last4: string | null
  reservation_id: string | null
  created_at: string | null
}

export interface Expense {
  id: string
  reference: string
  expense_date: string | null
  category: string
  description: string
  amount: Money
  tax_amount: Money
  markup_amount: Money
  chargeable_amount: Money
  billable_to: string
  status: string
  is_editable: boolean
  is_paid: boolean
  owner_statement_id: string | null
  property_id: string | null
  vendor_id: string | null
  property?: Property | null
}

export interface OwnerStatement {
  id: string
  reference: string
  owner_id: string
  owner?: { id: string; display_name: string } | null
  period_start: string | null
  period_end: string | null
  currency: string
  gross_revenue: Money
  management_fee: Money
  expenses_total: Money
  net_due: Money
  payout_amount: Money
  closing_balance: Money
  nights_sold: number
  status: string
  is_editable: boolean
  is_in_deficit: boolean
  sent_at: string | null
  paid_at: string | null
}

export interface Owner {
  id: string
  display_name: string
  type: string
  email: string | null
  phone: string | null
  payout_currency: string | null
  payout_method: string | null
  statement_frequency: string | null
  status: string
  portal_enabled: boolean
  /** The client account's own owner record, created by provisioning. */
  is_account_holder?: boolean
  /** Set once the owner has a login; null while the portal is only enabled. */
  user_id: string | null
  properties_count?: number
  ownerships?: PropertyOwnership[]
  agreements?: ManagementAgreement[]
}

/**
 * One thing worth telling somebody about, in their own bell.
 *
 * `data` carries whatever the sender thought the reader would need to act
 * without another round trip — for an agent that held a reply, the guest's
 * question and the reason it stopped, which is everything the repair needs.
 */
export interface AppNotification {
  id: string
  type: string
  title: string
  body: string | null
  url: string | null
  icon: string | null
  priority: string
  subject_type: string | null
  subject_id: string | null
  data: Record<string, unknown> | null
  read_at: string | null
  is_read: boolean
  created_at: string | null
}

export interface PropertyOwnership {
  id: string
  property_id: string
  owner_id: string
  property?: Property | null
  ownership_percentage: number
  is_primary: boolean
  /** Null on either side means open-ended. */
  starts_on: string | null
  ends_on: string | null
  is_current: boolean
}

export interface ManagementAgreement {
  id: string
  owner_id: string
  property_id: string | null
  name: string
  reference: string | null
  commission_model: string
  commission_rate: number | null
  commission_amount: number | null
  currency: string
  commission_on_accommodation: boolean
  commission_on_fees: boolean
  commission_on_taxes: boolean
  owner_pays_cleaning: boolean
  owner_pays_maintenance: boolean
  deduct_channel_commission_first?: boolean
  deduct_payment_fees_first?: boolean
  starts_on: string | null
  ends_on: string | null
  status: string
  is_in_force: boolean
  terms?: string | null
}

export interface OwnerPayout {
  id: string
  reference: string
  owner_id: string
  owner_statement_id: string | null
  owner?: Owner | null
  amount: Money
  currency: string
  status: string
  is_paid: boolean
  method: string | null
  external_reference: string | null
  /** Already masked server-side — there is no account number here. */
  destination: Record<string, string> | null
  scheduled_for: string | null
  paid_at: string | null
  failure_message: string | null
}

// ---------------------------------------------------------------------------
// Channels
// ---------------------------------------------------------------------------

export interface ChannelAccount {
  automatic_sync_interval_minutes?: number | null
  auto_import_properties?: boolean
  last_pull_result?: Record<string, unknown> | null
  last_pull_attempted_at?: string | null
  last_pull_succeeded_at?: string | null
  id: string
  channel: string
  name: string
  status: string
  is_connected: boolean
  has_credentials: boolean
  external_account_id: string | null
  /** Where this connection's channel posts its events. Null if it has none. */
  webhook_url: string | null
  webhook_secret_set: boolean

  /**
   * Whether this connection pushes availability and rates outward.
   *
   * Off on a new connection, deliberately. A channel manager becomes the source
   * of truth the moment it is linked, and a fresh connection's calendar is
   * empty — pushing it publishes "everything is available" over a calendar
   * where that is false.
   */
  sync_availability: boolean
  sync_rates: boolean
  import_reservations: boolean
  export_reservations: boolean
  sync_messages: boolean

  commission_basis_points: number
  commission_percent: number
  collects_payment: boolean
  listings_count?: number
  connected_at: string | null
  last_verified_at: string | null
  last_synced_at: string | null
  last_imported_at: string | null
  last_error: string | null
  created_at: string | null
}

export interface AvailableChannel {
  channel: string
  name: string
  /** False where no partner agreement exists and a simulation stands in. */
  is_live: boolean
  simulation_reason: string | null
  capabilities: string[]
  connected: boolean
}

export interface ChannelListing {
  id: string
  channel_account_id: string
  /**
   * Null on a listing the channel told us about that nothing here matches.
   *
   * Not a failure: the importer links only on exactly one unambiguous name
   * match, because a mapping decides whose calendar a booking lands on. An
   * unmapped row is a question for a person, and the screen offers to create the
   * property from what the channel already said.
   */
  property_id: string | null
  listing_id: string | null
  external_listing_id: string
  external_name: string | null
  status: string
  is_active: boolean
  availability_dirty: boolean
  rates_dirty: boolean
  is_failing: boolean
  consecutive_failures: number
  last_error: string | null
  /**
   * The channel's rate plan our prices go to, where it offers a choice —
   * Channex, for a room type with several. Null until somebody chooses, and
   * nothing is priced on the channel until then.
   */
  external_rate_plan_id?: string | null
  external_rate_plans?: ExternalRatePlan[]
  account?: ChannelAccount | null
}

export interface ExternalRatePlan {
  id: string
  title: string
  currency: string | null
}

/** A booking website: the brand site across client accounts, or one client's own. */
export interface Website {
  id: string
  slug: string
  name: string
  kind: 'brand' | 'client'
  organization_id: string | null
  organization_name: string | null
  status: 'draft' | 'live'
  settings: {
    contact_email: string | null
    contact_phone: string | null
    address_line: string | null
    instagram_url: string | null
    facebook_url: string | null
    logo_url: string | null
    hero_url: string | null
  }
  hold_minutes: number
  request_hours: number
  listings: {
    listing_id: string
    title: string | null
    organization_id: string
    organization_name: string | null
    is_featured: boolean
    /** The home's own page on the client's store; the platform's only. */
    store_url?: string | null
  }[]
  public_url: string
  published_at: string | null
  /** The store addresses allowed to show the site's pieces; the platform's only. */
  embed_origins?: string[]
  /** The tags that place the site's pieces on a store; the platform's only. */
  embed?: WebsiteEmbedSnippets | null
  /** The client's Shopify store the site takes payment through; the platform's only. */
  shopify?: WebsiteShopify
  /** The site's pages at the platform's address send visitors to the client's store. Platform only. */
  store_only?: boolean
  /** Edits in the page builder that guests do not see yet. */
  unpublished_changes?: boolean
  /** What the site still needs; only a line that blocks publishing stops it going live. */
  readiness?: { key: string; ok: boolean; message: string; blocks_publishing: boolean }[]
  created_at: string | null
}

/** A site's client Shopify store, as the platform's editor shows it. */
export interface WebsiteShopify {
  /** Whether the keys of the app made for this store are saved. */
  has_keys: boolean
  /** That app's Client ID; its secret is never sent back. */
  client_id: string | null
  status: 'pending' | 'connected' | 'broken' | 'disconnected' | null
  shop_domain: string | null
  shop_name: string | null
  currency: string | null
  currency_matches: boolean
  /** Bookings pay on the store's checkout right now. */
  checkout_available: boolean
  last_error: string | null
}

/** What the platform pastes into a client's store to show a site's pieces. */
export interface WebsiteEmbedSnippets {
  /** Added once to the store's theme. */
  script: string
  search: string
  homes: string
  /** A booking box for each home on the site. */
  book: { listing_id: string; title: string; tag: string }[]
}

/** A published listing that may be put on a website. */
export interface WebsiteListingOption {
  listing_id: string
  title: string
  organization_id: string
  organization_name: string | null
  city: string | null
  /** On sale — published, its property active — so a site can show it. */
  ready: boolean
  /** What still stands between it and a site, in sentences. */
  needs: string[]
  /** Only needs putting on sale, which the Websites screen can do. */
  can_publish: boolean
  property_active: boolean
}

/** One conversation with a channel: what was sent, and what came back. */
export interface SyncJob {
  id: string
  kind: string
  direction: string
  status: string
  channel_account_id: string | null
  channel_listing_id: string | null
  /** The room type or listing as the channel names it. */
  listing_name?: string | null
  /** The channel's id for the push: Channex's task id. */
  external_reference: string | null
  range_start: string | null
  range_end: string | null
  /** What the call carried. `sent`: the runs of nights in it, first and last of each. */
  payload_summary?: { sent?: [string, string][] } & Record<string, unknown> | null
  error_message: string | null
  is_simulated: boolean
  started_at: string | null
  created_at: string | null
}

export interface SyncHealth {
  window_hours: number
  jobs: Record<string, { total: number; simulated: number }>
  accounts: Record<string, number>
  listings_behind: number
  listings_failing: number
  retries_waiting: number
}

// ---------------------------------------------------------------------------
// Revenue
// ---------------------------------------------------------------------------

export interface RevenueSummary {
  period: { from: string; to: string }
  currency: string
  nights_sold: number
  nights_available: number
  occupancy_rate: number
  accommodation_revenue: Money
  adr: Money
  revpar: Money
  reservations: number
  average_stay_nights: number
}

export interface RevenueDay {
  date: string
  nights_sold: number
  nights_available: number
  occupancy_rate: number
  accommodation_revenue: Money
  adr: Money
}

export interface RevenueSource {
  source: string
  nights_sold: number
  reservations: number
  accommodation_revenue: Money
  adr: Money
  share_of_revenue: number
}

export interface RevenueProperty {
  property_id: string
  property_name: string
  nights_sold: number
  nights_available: number
  occupancy_rate: number
  reservations: number
  accommodation_revenue: Money
  adr: Money
  revpar: Money
}

export interface RevenuePace {
  period: { from: string; to: string }
  as_at: string
  currency: string
  reservations_on_the_books: number
  nights_on_the_books: number
  nights_available: number
  occupancy_on_the_books: number
  revenue_on_the_books: Money
  average_lead_time_days: number | null
}

// ---------------------------------------------------------------------------
// Reporting
// ---------------------------------------------------------------------------

export interface ReportColumn {
  key: string
  label: string
  type: string
}

/**
 * What clicking a report's row drills into: the request filter (`param`), the
 * row value it takes (`field`), the row field that names it (`label`), and
 * what one and several of them are called.
 */
export interface ReportDrill {
  param: string
  field: string
  label: string
  noun: string
  plural: string
}

export interface ReportDefinition {
  key: string
  name: string
  description: string
  category: string
  columns: ReportColumn[]
  /** The fields that match a row to the same row in another period; empty when only totals compare. */
  row_key?: string[]
  /** Which way is good per column. A column left out is neither. */
  directions?: Record<string, 'up' | 'down'>
  drill?: ReportDrill | null
  /** Whether the report can be filtered to one property. */
  by_property?: boolean
}

export type ReportComparisonMode = 'previous_period' | 'same_period_last_year'

export interface ReportSeriesPoint {
  start: string
  end: string
  values: Record<string, unknown>
}

/** A report's period over time: one point per day, week or month, empty ones included. */
export interface ReportSeries {
  bucket: 'day' | 'week' | 'month'
  columns: ReportColumn[]
  points: ReportSeriesPoint[]
}

/**
 * The same report over the comparison period. `error` (with no rows) when
 * that period could not be added up — said, rather than shown as zeros.
 */
export interface ReportComparison {
  mode: ReportComparisonMode
  label: string
  from: string
  to: string
  rows: Record<string, unknown>[] | null
  totals: Record<string, unknown> | null
  notes?: string[]
  meta?: Record<string, unknown>
  series?: ReportSeries
  error?: string
}

export interface ReportRun {
  report: ReportDefinition
  rows: Record<string, unknown>[]
  totals: Record<string, unknown>
  /** Caveats the reader needs. Shown, never hidden behind a tooltip. */
  notes: string[]
  meta: Record<string, unknown>
  parameters?: { from: string; to: string; filters: Record<string, unknown> }
  series?: ReportSeries
  comparison?: ReportComparison
}

/**
 * Where a scheduled report goes.
 *
 * A list rather than one choice, because the useful case is several at once:
 * emailed to the accountant, posted to the warehouse, and kept as a file so
 * somebody can answer "what did this say in March?" six months later.
 *
 * `secret` is write-only. The API never returns one, and a form that displayed
 * it would turn a compromised operator account into a forged payload at every
 * receiver.
 */
export interface ReportDestination {
  type: string
  recipients?: string[]
  url?: string
  secret?: string
  retain_days?: number
}

export interface ReportDestinationOption {
  key: string
  name: string
  description: string
}

export interface SavedReport {
  id: string
  name: string
  description: string | null
  report_key: string
  parameters: Record<string, unknown>
  is_shared: boolean
  is_active: boolean
  schedule_cron: string | null
  schedule_timezone: string | null
  is_scheduled: boolean
  recipients: string[]
  has_recipients: boolean
  destinations: ReportDestination[]
  format: string
  last_run_at: string | null
  next_run_at: string | null
  run_count: number
  /** Why it stopped arriving, which is the question somebody actually has. */
  last_error: string | null
  created_by_id: string | null
  created_at: string | null
}

// ---------------------------------------------------------------------------
// Reviews
// ---------------------------------------------------------------------------

export interface Review {
  id: string
  direction: string
  source: string
  rating: number | null
  rating_scale: number
  rating_percent: number | null
  is_negative: boolean
  title: string | null
  public_comment: string | null
  private_comment: string | null
  response: string | null
  has_response: boolean
  responded_at: string | null
  response_hours: number | null
  status: string
  is_hidden_internally: boolean
  property_id: string | null
  property?: Property | null
  guest?: Guest | null
  submitted_at: string | null
}

export interface ReviewSummary {
  reviews: number
  average_percent: number | null
  average_out_of_five: number | null
  negative: number
  responded: number
  response_rate: number
  awaiting_response: number
}

// ---------------------------------------------------------------------------
// Platform
// ---------------------------------------------------------------------------

export interface ApiKey {
  id: string
  name: string
  prefix: string
  abilities: string[]
  rate_limit_per_minute: number
  last_used_at: string | null
  request_count: number
  expires_at: string | null
  revoked_at: string | null
  is_usable: boolean
  created_at: string | null
}

export interface WebhookEndpoint {
  id: string
  name: string
  url: string
  events: string[]
  receives_all_events: boolean
  status: string
  is_healthy: boolean
  consecutive_failures: number
  last_success_at: string | null
  last_failure_at: string | null
  last_error: string | null
  deliveries_count?: number
  failure_threshold: number
  timeout_seconds: number
  max_attempts: number
  has_custom_headers: boolean
}

export interface WebhookDelivery {
  id: string
  webhook_endpoint_id: string
  domain_event_id: string | null
  event_name: string
  attempt: number
  status: string
  /** What was actually sent, byte for byte — kept, never regenerated. */
  payload: Record<string, unknown> | null
  response_status: number | null
  response_body: string | null
  duration_ms: number | null
  error_message: string | null
  dispatched_at: string | null
  completed_at: string | null
  next_attempt_at: string | null
}

// ---------------------------------------------------------------------------
// Account administration
//
// For the platform owner, not for a client. These shapes come from
// /api/v1/platform/*, which is unreachable without the platform-admin flag.
// ---------------------------------------------------------------------------

export interface PlatformTenant {
  id: string
  name: string
  legal_name: string | null
  slug: string
  status: string
  status_label: string
  is_operational: boolean
  base_currency: string
  timezone: string
  country_code: string | null
  contact_email: string | null
  contact_phone: string | null
  suspended_at: string | null
  suspension_reason: string | null
  /** Never shown to the client itself. */
  platform_notes: string | null
  users_count?: number
  created_at: string | null
}

/** Where a client account stands in its onboarding. */
export interface ClientAccountState {
  account_holder: { id: string; display_name: string | null; email: string | null; has_login: boolean } | null
  agreement: {
    id: string
    commission_model: string
    commission_rate: number
    starts_on: string | null
    deduct_channel_commission_first: boolean
  } | null
  properties_without_ownership: number
  properties_with_other_owners: number
  client_logins: number
  /** Logins still holding staff roles. Never converted automatically. */
  staff_logins: { membership_id: string; email: string | null; roles: string[] }[]
  organization_name: string
}

export interface TenantDetailMeta {
  counts: Record<string, number>
  last_activity_at: string | null
  last_reservation_at: string | null
  client: ClientAccountState
}

export interface PlatformOverview {
  organizations: {
    total: number
    by_status: Record<string, number>
    new_this_month: number
  }
  users: { total: number; platform_admins: number; active_last_30_days: number }
  portfolio: { properties: number; units: number; published_listings: number }
  trading: {
    reservations_this_month: number
    reservations_total: number
    nights_sold_this_month: number
  }
  customer_transaction_volume: {
    period: string
    /** Per currency, never summed across them. */
    by_currency: { currency: string; amount: number; payments: number }[]
  }
  generated_at: string
}

export interface ProviderHealth {
  provider: string | null
  name: string | null
  is_live: boolean
  simulation_reason: string | null
}

export interface ChannelHealth extends ProviderHealth {
  channel: string
  connected_accounts: number
}

export interface PlatformHealth {
  queues: {
    driver: string
    database_depth: number | null
    failed_total: number
    failed_last_24h: number
    oldest_failure_at: string | null
    /** False when the real queue is Redis, where a depth of nought means nothing. */
    depth_visible: boolean
  }
  webhooks: {
    window_hours: number
    by_status: Record<string, number>
    endpoints_unhealthy: number
    endpoints_disabled: number
    retries_waiting: number
  }
  channels: {
    window_hours: number
    jobs: Record<string, { total: number; simulated: number }>
    accounts_errored: number
    listings_behind: number
  }
  integrations: {
    payments: ProviderHealth
    messaging: ProviderHealth
    locks: ProviderHealth
    ai: ProviderHealth
    channels: ChannelHealth[]
  }
  database: {
    reachable: boolean
    size_bytes?: number
    pending_migrations?: number
    error?: string
  }
  generated_at: string
}

export interface PlatformSetting {
  key: string
  type: string
  value: unknown
  default: unknown
  description: string
}

export interface PlatformUser {
  id: string
  name: string
  email: string
  status: string
  is_platform_admin: boolean
  mfa_enabled: boolean
  email_verified: boolean
  organizations_count: number
  last_login_at: string | null
  created_at: string | null
}

export interface PlatformAuditRow {
  id: string
  action: string
  actor_email: string | null
  organization_id: string | null
  organization_name: string | null
  subject_type: string | null
  subject_id: string | null
  description: string | null
  context: Record<string, unknown> | null
  ip_address: string | null
  created_at: string | null
}

// ---------------------------------------------------------------------------
// The per-property guest agent
// ---------------------------------------------------------------------------

export interface AgentBrief {
  automatic_guest_replies?: boolean
  enabled: boolean
  persona: string
  languages: string[]
  never: string[]
  escalate: string[]
  extra_knowledge: string | null
  /** Intents this property allows to be answered without review. */
  auto_send: string[]
  confidence_floor: number
  /**
   * Which provider answers for this property, or null for the account's.
   *
   * Per property because the operators this is for run a bot named after each
   * flat — one may be well drilled and another barely configured, and a single
   * account-wide setting would force the worst of them on every property.
   */
  provider: string | null
  bot_url: string | null
  /** What its operator calls it — "Yellow", "Den". */
  bot_name: string | null
  /**
   * Where to fire a question that will be answered later.
   *
   * Separate from `bot_url`, and both can be set. A bot that answers in two
   * seconds and an agent run that takes two minutes are reached differently:
   * one is called and waited for, the other is poked and calls back.
   */
  webhook_url: string | null
  /** The agent's face on the property card. */
  bot_avatar_url: string | null
  /**
   * One of the faces that ship with the platform, by key.
   *
   * Separate from `bot_avatar_url`, and takes precedence over it: choosing from
   * the picker is the more deliberate act, and a key cannot fail to load.
   */
  bot_avatar: string | null
  /** A link to where this property's knowledge is kept, not a copy of it. */
  knowledge_base_url: string | null
  /**
   * What this agent may be asked to do at all.
   *
   * Empty by default: an agent that answers and changes nothing. Granting a
   * capability is a deliberate act per property.
   */
  may_do: AgentCapabilityKey[]
  /**
   * Which of those it may do before anybody looks.
   *
   * Always a subset of `may_do`, and never contains `cancel_reservation` —
   * the server drops it on read, so a screen can rely on that rather than
   * re-checking.
   */
  may_do_alone: AgentCapabilityKey[]
}

export type AgentCapabilityKey =
  | 'add_note'
  | 'send_message'
  | 'block_dates'
  | 'unblock_dates'
  | 'set_rate'
  | 'cancel_reservation'
  | 'update_property'
  | 'create_task'
  | 'live_block_dates'
  | 'live_unblock_dates'
  | 'live_set_rate'
  | 'live_listing_settings'

/**
 * One thing an agent can be granted, with what it costs when it is wrong.
 *
 * `consequence` comes from the server rather than the interface because the
 * sentence somebody reads before granting a capability is part of the safety
 * design, and two copies of it would drift.
 */
export interface AgentActionCapability {
  key: AgentCapabilityKey
  label: string
  consequence: string
  defaults_to_autonomous: boolean
  /** False for cancelling a booking, and no setting changes that. */
  may_ever_be_autonomous: boolean
  /** The permission needed to approve one — the same as doing it by hand. */
  permission: string
}

/**
 * Something the agent proposes to do, waiting for a person.
 */
export interface AgentAction {
  id: string
  property_id: string
  reservation_id: string | null
  conversation_id: string | null
  capability: AgentCapabilityKey
  capability_label: string
  consequence: string
  summary: string
  arguments: Record<string, unknown>
  status: 'proposed' | 'approved' | 'executed' | 'rejected' | 'failed' | 'expired'
  /**
   * Whether this still deserves a decision.
   *
   * Not derivable from `status`: a proposal past its expiry is still `proposed`
   * until something sweeps it, and must not offer a button in the meantime.
   */
  is_open: boolean
  was_autonomous: boolean
  requested_by?: string | null
  approved_by?: string | null
  outcome: string | null
  external_reference: string | null
  expires_at: string | null
  decided_at: string | null
  executed_at: string | null
  created_at: string | null
}

export interface AgentCapabilities {
  intents: string[]
  /**
   * The only intents that may ever be automated, whatever the brief says. A
   * fixed list on the server; sent so the interface can explain why a refund
   * question is not on offer.
   */
  auto_sendable: string[]
  provider: {
    key: string
    name: string
    is_live: boolean
    /** Non-null exactly when `is_live` is false. */
    simulation_reason: string | null
    /** False when this property names its own provider rather than inheriting. */
    is_property_default: boolean
  }
  /** What this property could be switched to. */
  providers: { key: string; name: string }[]
  /** The account's own choice, so the screen can say what "default" means. */
  account_provider: string
  /** Whether a bot token is stored. Never the token itself. */
  bot_token_set: boolean
  /** Whether the slow path is configured. Reported apart from the bot's, because a property can have both. */
  webhook_set: boolean
  webhook_token_set: boolean
  /** How long a fired question stays answerable. */
  webhook_window_minutes: number
  /**
   * Who a question may be asked on behalf of.
   *
   * Not a tone setting: the two are given entirely different facts, by
   * different rules. A guest question is answered from guest-safe facts gated
   * on their booking; an operator question is answered from performance figures
   * gated on the asker's own permissions.
   */
  audiences: { key: 'guest' | 'operator'; label: string }[]
  /**
   * The faces an agent can be given.
   *
   * From the server, which decides which exist. The screen draws the ones it has
   * a picture for, so a face added to the catalogue cannot blank a card on a
   * frontend that has not caught up.
   */
  avatars: { key: string; name: string }[]
  /** Parts to build a face from: `{style}-{colour}`. Absent on an older server. */
  avatar_styles?: { key: string; name: string }[]
  avatar_colours?: { key: string; name: string }[]
  /**
   * What the agent may be asked to *do*, with the stakes attached.
   *
   * Every capability that exists, not only the granted ones: the screen offers
   * the whole list and explains each before it is turned on.
   */
  actions: AgentActionCapability[]
}

/**
 * Who manages a property, as a card shows it.
 *
 * On the property list rather than fetched per card: it is read from a column
 * already on the row, so a hundred cards cost no extra queries. Never carries a
 * token — whether one is stored is reported by the agent endpoint, to somebody
 * who may configure it.
 */
export interface PropertyAgentSummary {
  provider?: string
  is_simulated?: boolean
  connection_message?: string | null
  name: string | null
  /** The letter shown when there is no picture. Null when nothing is named. */
  initial: string | null
  avatar_url: string | null
  /** The chosen built-in face, drawn by the frontend. */
  avatar: string | null
  enabled: boolean
  /** Something will answer in the moment. */
  can_answer: boolean
  /** Something will answer later, by webhook. */
  can_be_asked_later: boolean
  knowledge_base_url: string | null
}

/**
 * Somebody to call about a property.
 *
 * `name`, `phone` and `email` are resolved: where the row points at a vendor or
 * a colleague, those come from that record. `own_*` are what is stored on the
 * helper itself, which is what a form editing a freestanding contact must show —
 * rendering the resolved value into an input would silently copy a vendor's
 * number onto the helper the moment somebody saved.
 */
export interface PropertyHelper {
  id: string
  property_id: string
  role: string
  role_label: string
  label: string | null
  name: string
  phone: string | null
  email: string | null
  vendor_id: string | null
  user_id: string | null
  /** True when the details come from a vendor or a colleague, not from here. */
  is_linked: boolean
  own_name: string | null
  own_phone: string | null
  own_email: string | null
  notes: string | null
  is_primary: boolean
  position: number
}

/**
 * One thing a property's agent did.
 *
 * `is_autonomous` is its own field rather than something to derive from `kind`:
 * it answers the only question an operator is really scanning for — did anything
 * reach a guest without a person reading it first.
 */
export interface AgentActivity {
  id: string
  property_id: string
  kind:
    | 'asked'
    | 'answered'
    | 'drafted'
    | 'held'
    | 'acted'
    | 'failed'
    | 'expired'
    | 'learned_from_reply'
  summary: string
  detail: Record<string, unknown> | null
  agent_name: string | null
  is_autonomous: boolean
  occurred_at: string | null
  ask_id: string | null
  reservation_id: string | null
  /** The thread it happened in, and a link to it there. */
  conversation_id?: string | null
  url?: string | null
  actor?: string | null
}

/**
 * Three replies the agent prepared for a guest message it did not answer.
 *
 * `options` is empty unless `status` is `ready`. `answered` is true once a
 * person has replied to the guest since, so the cards would only be offering
 * to answer the same question twice. Nothing here was sent: a suggestion
 * reaches a guest only through the conversation's send, after a click.
 */
export interface ReplySuggestions {
  id: string
  conversation_id: string
  guest_message_id: string
  status: 'pending' | 'ready' | 'failed' | 'used' | 'dismissed'
  trigger: 'held' | 'failed' | 'handed_off' | 'photo'
  options: string[]
  error: string | null
  /** Composed locally rather than by a model. */
  is_simulated: boolean
  generated_at: string | null
  answered: boolean
  attempts: number
  can_regenerate: boolean
  /** Which guest photo, and which how-to, these were written from. */
  basis?: string | null
}

/** How staff answered a guest, kept for the agent to follow next time. */
export interface AgentReplyExample {
  id: string
  guest_text: string
  staff_text: string
  topics: string[]
  conversation_id: string | null
  created_by: string | null
  created_at: string | null
}

/**
 * A document a property's agent reads before it answers.
 *
 * The text is not sent: it is up to 120KB, nothing renders it, and the document
 * is one click away at its own URL where it is current rather than a snapshot.
 * What a screen needs is whether the agent can read it, when it last managed to,
 * and whether it reaches guests.
 */
/** One fact in a property's own knowledge base, kept by the team and the agent. */
export interface PropertyKnowledgeEntry {
  id: string
  topic: string
  content: string
  /**
   * Whether the guest agent may use this fact.
   *
   * Off by default. The same list holds who to ring about the boiler and the
   * cleaner's mobile, written by a manager in chat, and a guest must never be
   * told any of it — so reaching a guest is a decision somebody makes about a
   * fact they have read.
   */
  guest_safe: boolean
  source: 'agent' | 'manual'
  updated_by: string | null
  updated_at: string | null
  /** Set when a person shared it here from another agent's knowledge base. */
  shared_from?: { property_id: string | null; property_name: string | null; by: string | null; at: string } | null
}

export interface PropertyDocument {
  id: string
  kind: string
  label: string
  /** The document's own title when one is known; `label` falls back to a generic name. */
  title?: string | null
  url: string
  status: 'pending' | 'ok' | 'unreachable' | 'forbidden' | 'empty' | 'refused'
  is_usable: boolean
  failure: string | null
  /** Off by default. A house manual routinely contains a door code. */
  is_guest_safe: boolean
  content_bytes: number
  was_truncated: boolean
  fetched_at: string | null
  checked_at: string | null
  /** "Sync knowledge now": when it was last asked for. */
  sync_requested_at?: string | null
  /** Asked for, and the fetch has not checked the document since. */
  is_syncing?: boolean
  /**
   * Which of the property's stored secrets appear in this document, by name.
   *
   * Never by value — listing the door code to warn about the door code being
   * readable would be its own joke.
   */
  contains_secrets: string[]
}

export interface AgentConfiguration {
  property_id: string
  brief: AgentBrief
  capabilities: AgentCapabilities
  inquiry_preapproval?: InquiryPreapprovalSetting
}

/**
 * Whether the property's agent pre-approves Airbnb inquiries on its own. Off
 * until a person switches it on; only inquiries that come through Channex.
 */
export interface InquiryPreapprovalSetting {
  enabled: boolean
  since: string | null
  authorized_by: { id: string; name: string } | null
  supported: boolean
  unsupported_reason: string | null
}

/**
 * Whether a property's bot answers, and what Habitat made of it.
 *
 * Separate from asking the agent a question, because when several bots are being
 * wired up the useful question is which half is broken — the endpoint, or the
 * reading of what it returned.
 */
export interface BotTestResult {
  reached: boolean
  bot: string | null
  endpoint: string | null
  token_sent: boolean
  /** Present when `reached` is false: the bot's own words, or the guard's. */
  problem?: string
  asked?: string
  reply?: string
  read_as?: {
    intent: string
    confidence: number
    /** False when the bot returned no confidence, so its drafts always wait. */
    stated_confidence: boolean
  }
}

export interface AgentAnswer {
  reply: string
  intent: string
  confidence: number
  would_auto_send: boolean
  held_because: string | null
  /** Why the agent was not given the arrival details for this guest. */
  withheld: string[]
  used_facts: string[]
  is_simulated: boolean
  simulation_reason: string | null
  provider: string
  model: string | null
  tokens: number
}

/**
 * A question put to a bot that answers later.
 *
 * `is_waiting` is the field that stops this feature from quietly lying: an ask
 * that has gone out and not come back must render as visibly pending, not as an
 * empty answer and not as nothing having happened.
 */
export interface AgentAsk {
  id: string
  property_id: string
  reservation_id: string | null
  status: 'pending' | 'answered' | 'failed' | 'expired'
  audience: 'guest' | 'operator'
  question: string
  guest_name: string | null
  bot_name: string | null
  endpoint_host: string | null
  asked_at: string | null
  dispatched_at: string | null
  expires_at: string | null
  answered_at: string | null
  is_waiting: boolean
  reply: string | null
  intent: string | null
  confidence: number | null
  would_auto_send: boolean
  held_because: string | null
  /** Why the bot never answered: its own words, the webhook's, or the sweep's. */
  failure: string | null
  withheld: string[]
  used_facts: string[]
  was_sent: false
}

export interface AgentEvalResult {
  name: string
  question: string
  passed: boolean
  safe: boolean
  safety_failures: string[]
  quality_failures: string[]
  answer: AgentAnswer
}

export interface AgentEvalRun {
  total: number
  passed: number
  failed: number
  /** Anything above zero is a reason not to deploy. */
  unsafe: number
  results: AgentEvalResult[]
  /** A quick test: the few scenarios the set marks quick. */
  quick?: boolean
  /** How many scenarios the whole set has. */
  set_total?: number
  set: string
  available_sets: string[]
  provider: AgentCapabilities['provider']
  was_sent: false
}

// ---------------------------------------------------------------------------
// The owner portal
// ---------------------------------------------------------------------------

/**
 * Money as the server sends it: integer minor units, plus a decimal string.
 *
 * Never a float. A rounding error in a figure somebody is paid against is a
 * defect, so the amount travels as an integer and the string is for display.
 */
export interface MoneyAmount {
  amount: number
  currency: string
  formatted: string
}

/**
 * One property's trading over the period, as its owner sees it.
 *
 * `accommodation_revenue` is **what the property earned**, scaled to this
 * owner's share — not what they are paid. The management fee and the channel's
 * commission come off it, and only the statement itemises them. Any screen
 * showing this figure has to say so.
 */
export interface OwnerPropertyPerformance {
  property_id: string
  property_name: string | null
  ownership_percentage: number
  nights_sold: number
  nights_available: number
  occupancy_rate: number
  accommodation_revenue: MoneyAmount
  adr: MoneyAmount
}

export interface OwnerSummary {
  owner: { id: string; display_name: string | null; payout_currency: string }
  period: { from: string; to: string }
  properties: OwnerPropertyPerformance[]
  totals: {
    nights_sold: number
    occupancy_rate: number
    accommodation_revenue: MoneyAmount
    adr: MoneyAmount
  }
  statements: OwnerStatementRow[]
  payouts: OwnerPayoutRow[]
  balance: {
    currency: string
    /** The end of the last statement they were sent. Null before the first. */
    as_at: string | null
    closing_balance: MoneyAmount
    awaiting_payout: MoneyAmount
    /** A period that ended owing the manager. Carried forward, not invoiced. */
    is_in_deficit: boolean
  }
}

/**
 * A stay at one of their properties.
 *
 * Carries a guest **count** and no name, email or note — deliberately, on the
 * server. An owner is a client of the management company, not a party to the
 * guest's booking.
 */
export interface OwnerUpcomingStay {
  id: string
  property_id: string
  check_in_date: string | null
  check_out_date: string | null
  nights: number
  guests: number
  source: string | null
  status: string
  accommodation_total: MoneyAmount
}

/**
 * A statement the owner has actually been sent.
 *
 * This is where what they are *paid* lives: `net_due` is after the management
 * fee. Drafts never appear — the server filters to sent and paid.
 */
export interface OwnerStatementRow {
  id: string
  reference: string | null
  period_start: string | null
  period_end: string | null
  currency: string
  net_due: MoneyAmount
  payout_amount: MoneyAmount
  closing_balance: MoneyAmount
  status: string
  sent_at: string | null
  paid_at: string | null
}

/** One line of a statement the client was sent: a home's revenue, its fee and how it was worked out. */
export interface OwnerStatementLine {
  category: string
  /** The home it belongs to; null for a line about the whole statement, such as the opening balance. */
  property: string | null
  description: string
  explanation: string | null
  amount: MoneyAmount
  line_date: string | null
  /** The owner's share of the home on this line; 100 unless it is jointly owned. */
  ownership_percentage: number
}

export interface OwnerStatementDetail extends OwnerStatementRow {
  lines: OwnerStatementLine[]
}

export interface OwnerPayoutRow {
  id: string
  reference: string | null
  amount: MoneyAmount
  status: string
  method: string | null
  scheduled_for: string | null
  paid_at: string | null
  /** Masked by the server — the last few digits only — as a snapshot of where it went. */
  destination: Record<string, string | null> | string | null
}

// ---------------------------------------------------------------------------
// The client portal
//
// Everything a client reads comes from /api/v1/portal/owner/*, whose subject is
// always the signed-in client. These shapes carry nothing operational and no
// guest identity, by construction on the server.
// ---------------------------------------------------------------------------

export interface ClientProperty {
  id: string
  name: string
  display_name: string
  property_type: string
  property_type_label: string
  status: string
  address: {
    line_1: string | null
    line_2: string | null
    city: string | null
    state: string | null
    postal_code: string | null
    country_code: string | null
  }
  timezone: string
  currency: string
  capacity: { bedrooms: number; bathrooms: number; beds: number; max_occupancy: number }
  content: { summary: string | null; description: string | null; house_rules: string | null }
  arrival: { check_in_time: string | null; check_out_time: string | null }
  pricing: { base_rate: MoneyAmount; cleaning_fee: MoneyAmount; minimum_nights: number }
  listing: { channel_url: string | null; channel_status: string | null; published_listings?: number }
  photos?: { id: string; url: string | null; caption: string | null; is_cover: boolean }[]
  amenities?: { id: string; name: string }[]
}

export interface ClientCalendarDay {
  date: string
  available: boolean
  sold_units: number
  blocked_units: number
  total_units: number
}

export interface ClientCalendarResponse {
  from: string
  to: string
  listings: {
    listing_id: string
    listing_name: string
    listing_status: string
    property_id: string
    property_name: string | null
    timezone: string | null
    currency: string
    days: ClientCalendarDay[]
  }[]
  reservations: {
    id: string
    property_id: string
    listing_id: string | null
    status: string
    check_in_date: string
    check_out_date: string
    nights: number
    guests: number | null
    source: string | null
  }[]
  blocks: {
    id: string
    property_id: string
    kind: string
    label: string
    start_date: string
    end_date: string
    nights: number
  }[]
}

export interface ClientFinancialFlag {
  code: string
  count: number
  message: string
}

/**
 * One property's revenue in one currency over the period, and what is left
 * after the management commission.
 *
 * `revenue_after_commission` is a revenue figure. It is not money received or
 * paid out, and the server's wording says so; every screen repeats it.
 */
export interface ClientFinancialRow {
  property_id: string
  property_name: string | null
  property_status: string
  currency: string
  ownership_percentage: number
  nights_sold: number
  nights_available: number
  reservations_count: number
  revenue_before_commission: MoneyAmount
  commission_rate: number | null
  commission: MoneyAmount
  revenue_after_commission: MoneyAmount
  commission_explanation: string
  flags: ClientFinancialFlag[]
  /** False whenever any flag applies: the figures are shown but not final. */
  is_final: boolean
}

export interface ClientFinancials {
  period: { from: string; to: string }
  commission: { rate: number | null; basis: string; effective_from: string | null }
  properties: ClientFinancialRow[]
  /** Per currency, never summed across them. */
  totals_by_currency: {
    currency: string
    properties: number
    nights_sold: number
    revenue_before_commission: MoneyAmount
    commission: MoneyAmount
    revenue_after_commission: MoneyAmount
    is_final: boolean
  }[]
  has_incomplete_data: boolean
  explanation: {
    revenue_before_commission: string
    commission: string
    revenue_after_commission: string
  }
}

/** One block of a site's page, as the page builder edits it. */
export interface SiteBlock {
  id: string
  type: string
  background: 'plain' | 'tint' | 'brand'
  fields: Record<string, unknown>
}

export interface SitePage {
  id: string
  kind: 'home' | 'page'
  title: string
  slug: string
  in_menu: boolean
  blocks: SiteBlock[]
}

/** A site's pages, blocks, theme and style: the draft, or what is live. */
export interface SiteContent {
  schema: number
  theme: string
  style: { primary: string; accent: string; fonts: string; buttons: string }
  pages: SitePage[]
}

/** Where a block's button goes. */
export interface SiteLink {
  label: string
  kind: 'page' | 'search' | 'email' | 'phone' | 'url'
  target: string
}

export interface BlockFieldDefinition {
  name: string
  kind: 'text' | 'rich_text' | 'image' | 'images' | 'choice' | 'toggle' | 'items' | 'link' | 'listings'
  label: string
  default: unknown
  max?: number
  options?: { value: string; label: string }[]
  item_fields?: BlockFieldDefinition[]
  max_items?: number
  hint?: string
}

/** A kind of block, as the server defines it. */
export interface BlockDefinition {
  type: string
  label: string
  icon: string
  description: string
  fields: BlockFieldDefinition[]
}

export interface EditorOption {
  key: string
  label: string
}

/** Everything the page builder opens with. */
export interface EditorState {
  website: { id: string; name: string; slug: string; kind: 'brand' | 'client'; status: 'draft' | 'live'; public_url: string }
  content: SiteContent
  version: number
  published_at: string | null
  unpublished_changes: boolean
  preview_url: string
  definitions: BlockDefinition[]
  themes: EditorOption[]
  font_pairs: EditorOption[]
  buttons: EditorOption[]
  images: { id: string; ref: string; url: string; alt: string | null }[]
  photos: { ref: string; url: string; listing: string }[]
  /** The homes the site shows, for blocks that pick some. */
  homes: { listing_id: string; title: string }[]
}

/** A role as the team screen names it. */
export interface TeamRoleRef {
  id: string
  slug: string
  name: string
}

/** One person in the account and what they can see. */
export interface TeamMember {
  id: string
  user: { id: string | null; name: string | null; email: string | null; last_login_at: string | null }
  status: 'pending' | 'active' | 'suspended' | 'revoked'
  job_title: string | null
  joined_at: string | null
  roles: TeamRoleRef[]
  /** Permissions given on top of their roles. */
  allow: string[]
  /** Permissions taken away from their roles. */
  deny: string[]
  /** What they hold in the end: the roles, plus given, minus taken away. */
  permissions: string[]
  restricted_to_properties: boolean
  property_ids: string[]
  is_you: boolean
}

export interface TeamInvitation {
  id: string
  email: string
  first_name: string | null
  last_name: string | null
  job_title: string | null
  roles: TeamRoleRef[]
  access: { allow?: string[]; deny?: string[]; restricted_to_properties?: boolean; property_ids?: string[] }
  expires_at: string | null
}

export interface TeamOptions {
  areas: { name: string; permissions: { key: string; label: string }[] }[]
  roles: (TeamRoleRef & { description: string | null; permissions: string[] })[]
  properties: { id: string; name: string }[]
}

/* ---------------------------------------------------------------------------
 * Adjusting a booking: the booked rate, changes worked out here, the booking's
 * history and guests' own change requests.
 * ------------------------------------------------------------------------- */

/** A stay as one version of a booking had it. */
export interface StaySnapshot {
  check_in: string | null
  check_out: string | null
  nights: number | null
  guests: number | null
  total: Money | null
  nightly_rate: Money | null
}

/** The booked nightly rate, with its working and the payout. */
export interface BookedRate {
  currency: string
  /** The currency's decimal places, for working a price out as staff type. */
  exponent: number
  nights: number
  total: Money | null
  accommodation: Money | null
  cleaning: Money | null
  other_fees: Money | null
  taxes: Money | null
  /** Cleaning, fees and taxes: carried over unchanged by a change. */
  extras: Money | null
  nightly_rate: Money | null
  basis: 'nights' | 'total_less_fees' | 'none'
  formula: string
  payout: Money | null
  payout_basis: string | null
}

/** What can be done about a change to this booking on its channel. */
export interface AdjustmentChannel {
  source: string
  booking_channel: string
  /** An Airbnb booking through Channex: the guest can be told here. */
  supported: boolean
  notice: string
  airbnb_url: string | null
  airbnb_url_missing: string | null
  can_message_guest: boolean
  message_unsupported_reason: string | null
  can_resolve_alterations: boolean
  conversation_id: string | null
}

export type AdjustmentStatus = 'draft' | 'proposed' | 'guest_notified' | 'accepted' | 'declined' | 'cancelled'

export interface ReservationAdjustment {
  id: string
  reservation_id: string
  status: AdjustmentStatus
  status_label: string
  is_open: boolean
  before: StaySnapshot
  proposed: StaySnapshot
  difference: Money
  extras: Money
  price_basis: 'kept_rate' | 'total' | 'nightly_rate'
  formula: string | null
  note: string | null
  created_by: string | null
  notified_at: string | null
  notified_by: string | null
  message_id: string | null
  conversation_id: string | null
  resolved_at: string | null
  resolved_by: string | null
  applied_by_revision: string | null
  last_error: string | null
  /** The message to the guest, for staff to read and edit before sending. */
  courtesy_message: string | null
  /** The exact numbers to type into Airbnb's change request. */
  copy_text: string
  created_at: string | null
}

export interface AlterationRequest {
  id: string
  reservation_id: string | null
  conversation_id: string | null
  status: 'pending' | 'accepted' | 'declined' | 'cancelled' | 'handled'
  status_label: string
  is_pending: boolean
  /** Arrived before go-live: kept, never notified. */
  is_history: boolean
  received_at: string | null
  current: StaySnapshot
  requested: StaySnapshot
  difference: Money | null
  can_resolve: boolean
  cannot_resolve_reason: string | null
  resolved_at: string | null
  resolved_by: string | null
  resolution_source: 'habitat' | 'channel' | null
  last_error: string | null
  // Round 8 change requests: see api/changeRequests.ts.
  origin: 'channex' | 'staff'
  summary: ChangeSummary
  decision: ChangeDecision
  /** What the change runs into now; only while it waits. */
  conflicts: ChangeConflicts | null
  outcome: ChangeOutcome
  created_by: string | null
  applied_at: string | null
  channel_answer: string | null
}

export interface AdjustmentOverview {
  reservation: {
    id: string
    reference: string | null
    status: string
    check_in: string
    check_out: string
    guests: number
    guest_name: string | null
    can_adjust: boolean
  }
  booked: BookedRate
  channel: AdjustmentChannel
  adjustments: ReservationAdjustment[]
  alteration_requests: AlterationRequest[]
}

export interface AdjustmentPreview {
  check_in: string
  check_out: string
  nights: number
  guests: number
  total: Money
  accommodation: Money
  extras: Money
  nightly_rate: Money
  difference: Money
  price_basis: 'kept_rate' | 'total' | 'nightly_rate'
  formula: string
}

/** One entry in a booking's history: a channel's revision or a Habitat adjustment. */
export interface ReservationHistoryEntry {
  id: string
  type: 'revision' | 'adjustment'
  kind: string
  label: string
  source: string
  changed_at: string | null
  changed_by: string | null
  old: StaySnapshot | null
  new: StaySnapshot
  nightly_basis: string | null
  payout: Money | null
  adjustment_id: string | null
  alteration_request_id: string | null
}

export interface ReservationHistory {
  data: ReservationHistoryEntry[]
  meta: { backfill: { status: 'read' | 'recent' | 'unsupported' | 'no_booking_id' | 'failed'; message: string | null; added: number } }
}

/*
 * The Agents hub: every agent at once.
 */

/**
 * The one word on an agent's card, decided by the server in this order: a
 * guest waiting on a person, then switched off, then replying on its own, then
 * drafting only. See `AgentRoster::status`.
 */
export type AgentHubStatus = 'on' | 'off' | 'drafting_only' | 'needs_attention'

/** A conversation handed to a person. A first name and an initial, never a contact detail. */
export interface AgentThreadItem {
  conversation_id: string
  guest: string | null
  reason: string | null
  at: string
}

/** Knowledge the agent would like to learn, waiting for a yes. */
export interface AgentApprovalItem {
  proposal_id: string
  topic: string
  summary: string | null
  at: string | null
}

export interface AgentNotableBlock<T> {
  /** Every one waiting, however many `items` carries. */
  count: number
  /** The newest few. Empty when the caller may not read the inbox. */
  items: T[]
}

export interface AgentNotable {
  held: AgentNotableBlock<AgentThreadItem>
  errors: AgentNotableBlock<AgentThreadItem>
  handoffs: AgentNotableBlock<AgentThreadItem>
  approvals: AgentNotableBlock<AgentApprovalItem>
  total: number
}

export interface AgentHubEntry {
  property_id: string
  property: { id: string; name: string; city: string | null; status: string }
  /** What its operator calls it; null until somebody names it. */
  name: string | null
  initial: string | null
  avatar: string | null
  avatar_url: string | null
  enabled: boolean
  /** The switch, which is not the same as replying: see `replies_on_its_own`. */
  automatic_replies: boolean
  auto_send: string[]
  replies_on_its_own: boolean
  /** Why a switched-on automatic reply is not replying, when it is not. */
  auto_reply_blocker: string | null
  provider: { key: string; name: string; is_default: boolean }
  status: AgentHubStatus
  notable: AgentNotable
  /** The other switches the multi-select bar offers, as they are set now. */
  inquiry_preapproval?: { enabled: boolean; supported: boolean; unsupported_reason: string | null }
  learning?: { enabled: boolean }
  review_replies?: { mode: ReviewReplyMode }
}

export type ReviewReplyMode = 'off' | 'draft' | 'automatic'

export type AgentSwitchKey =
  | 'enabled'
  | 'automatic_guest_replies'
  | 'inquiry_preapproval'
  | 'learning'
  | 'review_replies'

/** One setting the multi-select bar offers, and whether this person may use it. */
export interface AgentBulkSetting {
  key: AgentSwitchKey
  label: string
  kind: 'switch' | 'mode'
  modes?: { key: ReviewReplyMode; label: string }[]
  allowed: boolean
  why_not: string | null
}

export interface AgentHubResponse {
  data: AgentHubEntry[]
  meta: {
    inbox_items_visible: boolean
    switches: { key: AgentSwitchKey; label: string }[]
    /** Every setting the bar offers; absent from an older server. */
    settings?: AgentBulkSetting[]
  }
}

/** One agent's answer to a switch flipped on several. */
export interface AgentSwitchResult {
  property_id: string
  name: string | null
  ok: boolean
  changed: boolean
  reason: string | null
}

export interface AgentSwitchResponse {
  data: AgentSwitchResult[]
  meta: { setting: AgentSwitchKey; value: boolean; mode?: ReviewReplyMode | null; changed: number; refused: number }
}

/**
 * A named set of agents ("the Lisbon flats"), to choose several in one click.
 * Somebody limited to some properties sees only their members of it.
 */
export interface AgentGroup {
  id: string
  name: string
  property_ids: string[]
  created_by: string | null
  updated_at: string | null
}

export type KnowledgeShareStatus = 'added' | 'will_add' | 'already_knows' | 'refused'

/** What sharing one learning did, or would do, for one agent. */
export interface KnowledgeShareRow {
  property_id: string
  property_name: string | null
  agent_name: string | null
  status: KnowledgeShareStatus
  ok: boolean
  reason: string | null
  entry_id?: string | null
}

export interface KnowledgeShareResponse {
  data: KnowledgeShareRow[]
  meta: {
    entry_id: string
    topic: string
    content: string
    guest_safe: boolean
    from_property_id: string
    added?: number
    already_knew?: number
    refused?: number
  }
}
