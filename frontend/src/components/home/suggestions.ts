import type { HomeAgent, HomeAttention, HomeFocus } from '@/api/home'

/**
 * The five things people ask every day, worded for who is being spoken to.
 *
 * To one agent "this apartment" and "here" are plain. To Habitat they are not,
 * so a place is named, and a question about somebody in particular is only
 * offered when there is somebody it could be about.
 */
export function suggestionsFor(focus: HomeFocus, agents: HomeAgent[], attention: HomeAttention[]): string[] {
  const today = 'How are we doing today? What needs me before the next check-in?'
  const compare = 'Compare last month’s revenue and occupancy with the month before.'

  if (focus.mode === 'agent') {
    return [
      today,
      'Why is this apartment still unchecked?',
      'Pause replies for this guest and show me the last three messages.',
      compare,
      'Put review replies in draft-for-approval mode here.',
    ]
  }

  if (focus.mode === 'group') {
    return [today, 'Which of these are still unchecked, and why?', compare, 'Put review replies in draft-for-approval mode here.']
  }

  const unchecked = attention.find((item) => item.kind === 'unchecked_arrival' && item.property_name !== null)
  const waiting = attention.find((item) => item.kind === 'guest_waiting' && item.property_name !== null)
  const place = attention.find((item) => item.property_name !== null)?.property_name ?? agents[0]?.property_name

  return [
    today,
    unchecked === undefined ? 'Which apartments are still unchecked?' : `Why is ${unchecked.property_name} still unchecked?`,
    ...(waiting === undefined
      ? []
      : [`Pause replies for the guest waiting at ${waiting.property_name} and show me the last three messages.`]),
    compare,
    ...(place === undefined ? [] : [`Put review replies in draft-for-approval mode at ${place}.`]),
  ]
}
