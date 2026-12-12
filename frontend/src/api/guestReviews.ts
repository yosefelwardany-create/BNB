import { useMutation, useQueryClient } from '@tanstack/react-query'
import { api } from './client'

/**
 * The host's review of an Airbnb guest, written in the guest's chat.
 *
 * Pending between checkout (on the property's clock) and Airbnb's fourteen
 * days after it, while no host review of the guest is known. Posted to
 * Airbnb through Channex only after a person confirms it; where that cannot
 * be done, `reason` says why and the dialog offers to copy the review, open
 * the stay on Airbnb and mark it posted by hand.
 */
export type GuestReviewScore = 'cleanliness' | 'communication' | 'respect_house_rules'

export const GUEST_REVIEW_SCORES: { key: GuestReviewScore; label: string }[] = [
  { key: 'cleanliness', label: 'Cleanliness' },
  { key: 'communication', label: 'Communication' },
  { key: 'respect_house_rules', label: 'Respect for house rules' },
]

export interface GuestReviewDraft {
  scores: Record<GuestReviewScore, number | null>
  public_review: string | null
  private_note: string | null
  recommend: boolean | null
  drafted_by_agent: boolean
}

export interface GuestReviewState {
  reservation_id: string
  conversation_id: string
  /** Still waiting for our review: false once posted, here or on Airbnb. */
  pending: boolean
  guest_name: string | null
  property_name: string | null
  check_in: string | null
  check_out: string | null
  nights: number | null
  guests: number | null
  checked_out_at: string
  /** When Airbnb stops taking a review of this guest. */
  deadline: string
  days_left: number
  status: 'draft' | 'posting' | 'posted' | 'failed' | null
  /** `airbnb` when Airbnb already shows a review of the guest from the host. */
  posted_via: 'channex' | 'by_hand' | 'airbnb' | null
  posted_at: string | null
  /** Why the last post failed, in Channex's words or ours. */
  error: string | null
  /** Whether "Post review to Airbnb" can work for this stay right now. */
  can_post: boolean
  /** Why it cannot be posted from here, when it cannot. */
  reason: string | null
  /** Whether this person may write and post reviews (`reviews.respond`). */
  may_post: boolean
  confirmation_code: string | null
  /** The stay on Airbnb's hosting pages, where it can be reviewed by hand. */
  airbnb_url: string | null
  draft: GuestReviewDraft | null
}

export interface GuestReviewInput {
  scores: Record<GuestReviewScore, number | null>
  public_review: string
  private_note: string
  recommend: boolean | null
}

type Answer = { data: GuestReviewState }

/**
 * Saving, drafting, posting and marking by hand. Each answers with the
 * review as the server now has it, and the thread is read again so its card
 * follows.
 */
export function useGuestReview(conversationId: string) {
  const queryClient = useQueryClient()
  const base = `conversations/${conversationId}/guest-review`
  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['conversation', conversationId] })
  }

  return {
    save: useMutation({
      mutationFn: (input: GuestReviewInput) => api.put<Answer>(base, input),
      onSuccess: refresh,
    }),
    draft: useMutation({
      mutationFn: () => api.post<Answer>(`${base}/draft`),
      onSuccess: refresh,
    }),
    post: useMutation({
      mutationFn: (input: GuestReviewInput) => api.post<Answer>(`${base}/post`, input),
      onSettled: refresh,
    }),
    byHand: useMutation({
      mutationFn: (input: GuestReviewInput) => api.post<Answer>(`${base}/posted-by-hand`, input),
      onSuccess: refresh,
    }),
  }
}

/** "12 days left", "1 day left", or "Last day" on the final one. */
export function daysLeftText(days: number): string {
  if (days <= 0) return 'Last day'
  return days === 1 ? '1 day left' : `${days} days left`
}

/** The review as text to paste into Airbnb by hand. */
export function reviewAsText(input: GuestReviewInput): string {
  const lines = GUEST_REVIEW_SCORES.map(({ key, label }) => `${label}: ${input.scores[key] ?? '–'}/5`)
  lines.push(`Recommend: ${input.recommend === null ? '–' : input.recommend ? 'Yes' : 'No'}`)
  lines.push('', 'Public review:', input.public_review.trim())
  if (input.private_note.trim() !== '') lines.push('', 'Private note to the guest:', input.private_note.trim())

  return lines.join('\n')
}

/**
 * The card's "not now", per person and per browser session: it comes back
 * in the next session for as long as the guest is still waiting.
 */
const dismissedHere = new Set<string>()

function dismissKey(userId: string | undefined, reservationId: string): string {
  return `guest-review-dismissed:${userId ?? 'anyone'}:${reservationId}`
}

export function isGuestReviewDismissed(userId: string | undefined, reservationId: string): boolean {
  const key = dismissKey(userId, reservationId)
  if (dismissedHere.has(key)) return true
  try {
    return window.sessionStorage.getItem(key) === '1'
  } catch {
    return false
  }
}

export function dismissGuestReview(userId: string | undefined, reservationId: string): void {
  const key = dismissKey(userId, reservationId)
  dismissedHere.add(key)
  try {
    window.sessionStorage.setItem(key, '1')
  } catch {
    // Remembered for this page only.
  }
}

/** For tests: forget every dismissal made in this page. */
export function forgetGuestReviewDismissals(): void {
  dismissedHere.clear()
}
