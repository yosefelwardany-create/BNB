import type { ThreadTopic } from '@/api/types'

/**
 * How each flag looks wherever it appears: its chip on the thread list and
 * in the thread header, and its highlight on the guest's words. Each has its
 * own colour and its own line under the words, so a highlight never rests on
 * colour alone; the highlight also starts with the flag's name.
 */
export type FlagLine = 'solid' | 'thick' | 'wavy' | 'double' | 'dashed' | 'dotted'

const TOPIC_LOOKS: Record<ThreadTopic['key'], { colour: string; line: FlagLine }> = {
  review_risk: { colour: 'orange', line: 'wavy' },
  complaint: { colour: 'indigo', line: 'double' },
  money_claim: { colour: 'emerald', line: 'dashed' },
  check_in_issue: { colour: 'amber', line: 'dotted' },
  change_request: { colour: 'sky', line: 'solid' },
}

export const FLAG_LOOKS: Record<string, { colour: string; line: FlagLine }> = {
  // A guest waiting on a person: the strongest colour, and a heavy line.
  needs_help: { colour: 'rose', line: 'thick' },
  ...TOPIC_LOOKS,
}

/** The colour of each topic's chip, on the thread list and the thread alike. */
export const TOPIC_COLOURS = Object.fromEntries(
  Object.entries(TOPIC_LOOKS).map(([key, look]) => [key, look.colour]),
) as Record<ThreadTopic['key'], string>

/** States a booking is only being asked about in, shown on the row. */
export const ENQUIRIES = ['inquiry', 'pre_approved', 'quote']

/**
 * The colour of a booking channel's chip in the inbox. Airbnb is dark red,
 * close to its own colour, and never the bright red that is kept for what is
 * urgent; every other channel stays neutral.
 */
export function channelChipColour(channel: string | null | undefined): string {
  return channel === 'airbnb' ? 'wine' : 'slate'
}
