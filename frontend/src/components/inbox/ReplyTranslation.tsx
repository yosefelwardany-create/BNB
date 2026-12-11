import { Languages } from 'lucide-react'
import type { ReplyTranslation } from '@/api/types'

/**
 * A reply in the guest's language, read before it goes.
 *
 * The person wrote in the account's language and asked for it in the
 * guest's. Here is the translation, in a box they can edit, with what they
 * wrote beneath it; nothing is sent until they press the button that says
 * which language it goes in. "Back to editing" returns to their own words,
 * kept as they were.
 */
export interface ReplyPreview extends ReplyTranslation {
  conversationId: string
  /** What the person wrote. */
  original: string
  /** The translation as it came back, to tell whether they changed it. */
  machine: string
}

export function TranslationPreview({
  preview,
  confirmLabel,
  pending,
  canConfirm,
  onChange,
  onBack,
  onConfirm,
}: {
  preview: ReplyPreview
  confirmLabel: string
  pending: boolean
  canConfirm: boolean
  onChange: (text: string) => void
  onBack: () => void
  onConfirm: () => void
}) {
  const edited = preview.text.trim() !== preview.machine.trim()

  return (
    <div className="reply-translation" role="group" aria-label={`Your reply in ${preview.target_language_name}`}>
      <label className="reply-translation__label" htmlFor="reply-translation-text">
        <Languages size={14} aria-hidden /> In {preview.target_language_name} — read it before it goes
      </label>
      <textarea
        id="reply-translation-text"
        className="reply-translation__text"
        rows={3}
        lang={preview.target_language}
        value={preview.text}
        onChange={(event) => onChange(event.target.value)}
      />
      <div className="reply-translation__original">
        <span className="reply-translation__label">You wrote, in {preview.source_language_name}</span>
        <p lang={preview.source_language}>{preview.original}</p>
      </div>
      <div className="reply-translation__actions">
        <span className="small faint">
          {edited ? 'You changed the translation.' : 'Machine translated. Change anything that reads wrong.'}
        </span>
        <div className="row">
          <button type="button" className="btn btn--sm" onClick={onBack} disabled={pending}>
            Back to editing
          </button>
          <button
            type="button"
            className="btn btn--sm btn--primary"
            onClick={onConfirm}
            disabled={pending || !canConfirm || preview.text.trim() === ''}
          >
            {pending ? 'Saving…' : confirmLabel}
          </button>
        </div>
      </div>
    </div>
  )
}
