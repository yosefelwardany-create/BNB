import { Undo2 } from 'lucide-react'
import type { SuggestionBatch } from '@/api/pricingAssistant'
import type { UndoFlow, UndoOrigin } from './useUndoFlow'

/**
 * Undo for one batch: the button, or why it cannot be undone now, and what
 * the server said when it refused.
 */
export function UndoControls({
  batch,
  origin,
  undo,
  canApply,
}: {
  batch: SuggestionBatch
  origin: UndoOrigin
  undo: UndoFlow
  canApply: boolean
}) {
  if (!canApply || batch.status !== 'applied') return null

  if (!batch.can_undo) {
    return <p className="small muted pb-undo__blocked">{batch.undo_blocked_reason ?? 'This batch can no longer be undone.'}</p>
  }

  const attempt = undo.attemptFor(batch.id, origin)
  const pending = undo.pendingId === batch.id
  const conflict = attempt?.conflict ?? null
  // Changes made by hand can be overwritten; a later batch cannot be got past.
  const canForce = conflict !== null && attempt?.forced === false && conflict.forceAllowed !== false
  const said = conflict?.message.trim() ?? ''

  return (
    <div className="pb-undo">
      {conflict === null && (
        <button
          type="button"
          className="btn btn--sm"
          disabled={undo.pendingId !== null}
          onClick={() => undo.run(batch.id, origin)}
          aria-label={origin === 'history' ? `Undo: ${batch.summary}` : undefined}
        >
          <Undo2 aria-hidden /> {pending ? 'Undoing...' : 'Undo'}
        </button>
      )}

      {attempt?.error != null && (
        <p className="field__error small" role="alert">
          Not undone: {attempt.error}
        </p>
      )}

      {conflict !== null && (
        <div className="notice notice--warning pb-conflict" role="alert">
          <p className="pb-conflict__title">
            {attempt?.forced === true && 'Still not undone. '}
            {said !== '' ? said : 'Not undone: some of what it changed has changed since.'}
          </p>
          {conflict.conflicts.length > 0 && (
            <ul className="pb-conflict__list">
              {conflict.conflicts.map((item, index) => (
                <li key={index}>{item}</li>
              ))}
            </ul>
          )}
          <p className="small pb-conflict__help">
            {canForce
              ? 'Undo anyway puts back what was there before this batch, over the changes made by hand since.'
              : 'A later batch changed the same nights or settings. Undo that one first.'}
          </p>
          <div className="row wrap">
            {canForce && (
              <button
                type="button"
                className="btn btn--sm btn--danger"
                disabled={undo.pendingId !== null}
                onClick={() => undo.run(batch.id, origin, true)}
              >
                {pending ? 'Undoing...' : 'Undo anyway'}
              </button>
            )}
            <button type="button" className="btn btn--sm btn--ghost" onClick={undo.dismiss} disabled={pending}>
              {canForce ? 'Keep it as it is' : 'Close'}
            </button>
          </div>
        </div>
      )}
    </div>
  )
}
