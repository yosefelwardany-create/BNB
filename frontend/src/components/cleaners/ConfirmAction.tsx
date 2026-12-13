import { useEffect, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { X } from 'lucide-react'
import { ApiError } from '@/api/client'

/**
 * "Are you sure?" for one action on this screen: switching a login off or
 * on, withdrawing an invitation, assigning a batch of turnovers. Cancel has
 * the focus, so Enter on an accidental open does nothing.
 */
export function ConfirmAction({
  title,
  children,
  confirmLabel,
  danger = false,
  busy,
  error,
  onConfirm,
  onClose,
}: {
  title: string
  children: ReactNode
  confirmLabel: string
  danger?: boolean
  busy: boolean
  error: unknown
  onConfirm: () => void
  onClose: () => void
}) {
  useEffect(() => {
    function onKey(event: KeyboardEvent) {
      if (event.key === 'Escape') onClose()
    }

    window.addEventListener('keydown', onKey)

    return () => window.removeEventListener('keydown', onKey)
  }, [onClose])

  return createPortal(
    <div className="dialog-backdrop" role="presentation" onClick={onClose}>
      <div className="dialog" role="alertdialog" aria-modal="true" aria-label={title} onClick={(event) => event.stopPropagation()}>
        <header className="dialog__header row row--between">
          <h2>{title}</h2>
          <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close">
            <X size={16} aria-hidden />
          </button>
        </header>
        <div className="dialog__body stack">
          {children}
          {error != null && (
            <div className="notice notice--error" role="alert">
              {error instanceof ApiError ? error.message : 'That did not go through. Try again.'}
            </div>
          )}
          <div className="row">
            <button type="button" className={`btn ${danger ? 'btn--danger' : 'btn--primary'}`} disabled={busy} onClick={onConfirm}>
              {busy ? 'Working…' : confirmLabel}
            </button>
            <button type="button" className="btn" onClick={onClose} autoFocus>
              Cancel
            </button>
          </div>
        </div>
      </div>
    </div>,
    document.body,
  )
}
