import { useState } from 'react'
import { Clock, LockKeyhole, MessageSquareText } from 'lucide-react'
import type { Message } from '@/api/types'
import { WhatsAppTemplateDialog } from './WhatsAppTemplateDialog'
import { timeLeftText, untilText, type WhatsAppWindow } from './window'

export const WINDOW_CLOSED_TEXT =
  'The 24-hour WhatsApp window is closed. WhatsApp only allows approved templates until the guest writes again.'

/**
 * One line above a WhatsApp thread's composer: whether free text can still
 * go and until when, or that only templates can until the guest writes
 * again, with the way to send one.
 */
export function WhatsAppWindowNotice({
  state,
  conversationId,
  canSend,
  onSent,
}: {
  state: WhatsAppWindow
  conversationId: string
  canSend: boolean
  onSent: (message: Message) => void
}) {
  const [choosing, setChoosing] = useState(false)

  return (
    <div
      className={state.open ? 'wa-window wa-window--open' : 'wa-window wa-window--closed'}
      // Said aloud when it closes; the countdown ticking is not.
      role={state.open ? undefined : 'status'}
      data-testid="wa-window"
    >
      {state.open ? (
        <Clock size={15} aria-hidden className="wa-window__icon" />
      ) : (
        <LockKeyhole size={15} aria-hidden className="wa-window__icon" />
      )}
      <p className="wa-window__text">
        {state.open
          ? state.closesAt !== null && state.leftMs !== null
            ? `WhatsApp window open: you can reply freely until ${untilText(state.closesAt, state.at)} (${timeLeftText(state.leftMs)} left).`
            : 'WhatsApp window open: you can reply freely.'
          : WINDOW_CLOSED_TEXT}
      </p>
      {canSend && (
        <button
          type="button"
          className={state.open ? 'btn btn--ghost btn--sm wa-window__action' : 'btn btn--primary btn--sm wa-window__action'}
          onClick={() => setChoosing(true)}
        >
          <MessageSquareText size={14} aria-hidden /> Send a template
        </button>
      )}

      {choosing && (
        <WhatsAppTemplateDialog conversationId={conversationId} onSent={onSent} onClose={() => setChoosing(false)} />
      )}
    </div>
  )
}
