import type { HomeAgent, HomeAttention, HomeFocus } from '@/api/home'

/** A short name for the button, and the whole question it writes into the box. */
export interface Suggestion {
  label: string
  words: string
}

const TODAY = { label: 'How are we doing today?', words: 'How are we doing today? What needs me before the next check-in?' }
const COMPARE = { label: 'Compare last month', words: 'Compare last month’s revenue and occupancy with the month before.' }

/**
 * The five things people ask every day, worded for who is being spoken to.
 *
 * To one agent "this apartment" and "here" are plain. To Habitat they are not,
 * so a place is named, and a question about somebody in particular is only
 * offered when there is somebody it could be about.
 */
export function suggestionsFor(focus: HomeFocus, agents: HomeAgent[], attention: HomeAttention[]): Suggestion[] {
  const drafts = { label: 'Draft review replies', words: 'Put review replies in draft-for-approval mode here.' }

  if (focus.mode === 'agent') {
    return [
      TODAY,
      { label: 'Why is it still unchecked?', words: 'Why is this apartment still unchecked?' },
      { label: 'Pause replies for this guest', words: 'Pause replies for this guest and show me the last three messages.' },
      COMPARE,
      drafts,
    ]
  }

  if (focus.mode === 'group') {
    return [TODAY, { label: 'Which are still unchecked?', words: 'Which of these are still unchecked, and why?' }, COMPARE, drafts]
  }

  const unchecked = attention.find((item) => item.kind === 'unchecked_arrival' && item.property_name !== null)
  const waiting = attention.find((item) => item.kind === 'guest_waiting' && item.property_name !== null)
  const place = attention.find((item) => item.property_name !== null)?.property_name ?? agents[0]?.property_name

  return [
    TODAY,
    unchecked === undefined
      ? { label: 'Which are still unchecked?', words: 'Which apartments are still unchecked?' }
      : { label: `Why is ${unchecked.property_name} unchecked?`, words: `Why is ${unchecked.property_name} still unchecked?` },
    ...(waiting === undefined
      ? []
      : [
          {
            label: `Pause the guest at ${waiting.property_name}`,
            words: `Pause replies for the guest waiting at ${waiting.property_name} and show me the last three messages.`,
          },
        ]),
    COMPARE,
    ...(place === undefined ? [] : [{ ...drafts, words: `Put review replies in draft-for-approval mode at ${place}.` }]),
  ]
}
