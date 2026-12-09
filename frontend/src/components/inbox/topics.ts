import type { ThreadTopic } from '@/api/types'

/** The colour of each topic's chip, on the thread list and the thread alike. */
export const TOPIC_COLOURS: Record<ThreadTopic['key'], string> = {
  money_claim: 'rose',
  complaint: 'rose',
  check_in_issue: 'amber',
  change_request: 'sky',
  review_risk: 'orange',
}

/** States a booking is only being asked about in, shown on the row. */
export const ENQUIRIES = ['inquiry', 'pre_approved', 'quote']
