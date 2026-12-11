import { useMutation, useQueryClient } from '@tanstack/react-query'
import { api } from '@/api/client'
import type { InquiryAnswerState, Reservation } from '@/api/types'
import { formatMoment } from '@/lib/datetime'
import { toast } from '@/lib/toast'

export type InquiryChoice = { type: 'preapproval' } | { type: 'special_offer'; total: number }

/**
 * Whether an inquiry still waits for an answer, and so has a card under
 * "To act on". Once the guest is pre-approved (by a person or by the agent),
 * or an offer went, there is nothing left there to do: the thread's header
 * says who answered and when, and a special offer is in its actions.
 */
export function inquiryAwaitsAnswer(reservation: Reservation | null | undefined): boolean {
  const state = reservation?.inquiry_answer

  return state != null && state.sent === null && reservation?.status !== 'pre_approved'
}

/**
 * Who answered the inquiry and when, in a few words for the header's
 * booking line. Null while nobody has.
 */
export function inquiryAnsweredLine(
  state: InquiryAnswerState | null | undefined,
  currency: string,
  timeZone?: string | null,
): string | null {
  const sent = state?.sent
  if (sent == null) return null

  const what =
    sent.type === 'preapproval'
      ? 'Pre-approved'
      : `Special offer of ${sent.total_price ?? ''} ${sent.currency ?? currency} sent`
  const who = sent.answered_by !== undefined ? ` by ${sent.answered_by}${sent.by_agent === true ? ' (agent)' : ''}` : ''

  return `${what}${who}, ${formatMoment(sent.answered_at, { timeZone })}`
}

/**
 * Pre-approving or sending an offer through Channex, shared by the card and
 * the header's special offer.
 */
export function useInquiryAnswer(reservationId: string, conversationId: string, onDone?: () => void) {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (choice: InquiryChoice) =>
      api.post(`reservations/${reservationId}/inquiry-answer`, {
        type: choice.type,
        total_price: choice.type === 'special_offer' ? choice.total : undefined,
        confirm: true,
      }),
    onSuccess: (_result, choice) => {
      onDone?.()
      toast(choice.type === 'preapproval' ? 'Guest pre-approved' : 'Special offer sent', {
        body: 'Channex took it; Airbnb tells the guest.',
      })
      void queryClient.invalidateQueries({ queryKey: ['conversation', conversationId] })
      void queryClient.invalidateQueries({ queryKey: ['conversations'] })
      void queryClient.invalidateQueries({ queryKey: ['reservations'] })
    },
  })
}
