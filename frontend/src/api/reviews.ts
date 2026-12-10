import type { Review, ReviewSummary } from '@/api/types'

/**
 * Reviews from the channels, replies posted to them, and the bot's drafts.
 *
 * Kept apart from `types.ts` so the review screen's shapes live in one place.
 */

/**
 * Where a reply stands on the channel.
 *
 * `local` is a reply kept here because the channel takes no replies from
 * Habitat (Hostex, iCal); the screen says so in the channel's name.
 */
export type ReplyStatus = 'posting' | 'posted' | 'failed' | 'local'

/** How the bot answers one property's reviews. Off unless a person chose otherwise. */
export type ReplyMode = 'off' | 'draft' | 'automatic'

/**
 * Each mode in full (`label`), in a word for a tight control (`short`), and
 * what it does: in full for a tooltip (`hint`) and in a phrase for a legend
 * (`brief`).
 */
export const REPLY_MODES: { value: ReplyMode; label: string; short: string; hint: string; brief: string }[] = [
  {
    value: 'off',
    label: 'Off',
    short: 'Off',
    hint: 'The bot does not answer reviews here.',
    brief: 'the bot does not answer',
  },
  {
    value: 'draft',
    label: 'Draft for approval',
    short: 'Draft',
    hint: 'The bot writes a reply and waits for a person to approve it.',
    brief: 'it writes a reply for a person to approve',
  },
  {
    value: 'automatic',
    label: 'Automatic',
    short: 'Auto',
    hint: 'Posts on its own only when nothing about the stay looks wrong. Anything else waits for a person.',
    brief: 'it posts on its own when nothing about the stay looks wrong; anything else waits',
  },
]

/** Why the bot's reply waited for a person, as the server worded it. */
export interface ReviewReplyReason {
  code: string
  label: string
}

/** The bot's draft or reply to one review. */
export interface ReviewAutoReply {
  id: string
  status: 'proposed' | 'approved' | 'executed' | 'rejected' | 'failed' | 'expired'
  /** Still waiting for a decision. */
  is_open: boolean
  /** Posted by the bot on its own, without a person approving it. */
  was_autonomous: boolean
  reply: string | null
  reasons: ReviewReplyReason[]
  outcome: string | null
  expires_at: string | null
  created_at: string | null
}

/** A review as the Reviews screen reads it. */
export interface ChannelReview extends Review {
  /** The channel's own score, with its decimals (Booking.com's 8.8). */
  rating_value: number | null
  /** How to print the score: "8.8", "5". */
  score_label: string | null
  category_ratings: Record<string, number> | null
  /** The booking site the guest wrote on: airbnb, booking.com, expedia… */
  ota: string | null
  /** That site by name, or null for a review typed in here. */
  channel_label: string | null
  reviewer_name: string | null
  /** Airbnb hides a review until the host has reviewed the guest. */
  hidden_on_channel: boolean
  reply_status: ReplyStatus | null
  /** The channel's reason, when a reply failed. */
  reply_error: string | null
  reply_posted_at: string | null
  /** Whether a reply is posted to the channel rather than kept here. */
  posts_to_channel: boolean
  /** "Saved here only, not on Airbnb", where that is so. */
  reply_note: string | null
  auto_reply?: ReviewAutoReply | null
  reservation_id: string | null
  stay_date: string | null
}

export interface ReviewTrendMonth {
  /** YYYY-MM. */
  month: string
  reviews: number
  average_out_of_five: number | null
}

export interface ReviewTrend {
  months: ReviewTrendMonth[]
  /** The last 90 days. */
  recent_out_of_five: number | null
  /** The 90 days before those. */
  previous_out_of_five: number | null
  change_out_of_five: number | null
}

export interface ReviewSummaryWithTrend extends ReviewSummary {
  trend: ReviewTrend
}

/** A connection a property's reviews come through. */
export interface ReviewChannel {
  channel: string
  name: string
  reads_reviews: boolean
  posts_replies: boolean
}

export interface ReviewSettingsProperty {
  id: string
  name: string
  selected: boolean
  reply_mode: ReplyMode
  reply_mode_since: string | null
  channels: ReviewChannel[]
}

/** "Which properties", and each one's reply mode. */
export interface ReviewSettings {
  /** The chosen properties, or null for every property. */
  property_ids: string[] | null
  can_choose_reply_mode: boolean
  /** Without a live AI the bot writes a template, and every draft waits. */
  ai_live: boolean
  ai_name: string | null
  properties: ReviewSettingsProperty[]
}
