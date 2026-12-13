import { useEffect, useId, useRef, type ReactNode } from 'react'
import { createPortal } from 'react-dom'

/**
 * "Are you sure?" for an action a person must confirm: a re-clean, a ticket,
 * a claim, copying or re-issuing a checklist. Esc and Cancel back out; the
 * focus starts on Cancel so Enter never confirms by accident.
 */
export function ConfirmDialog({
  title,
  confirmLabel,
  busy = false,
  danger = false,
  disabled = false,
  onConfirm,
  onCancel,
  children,
}: {
  title: string
  confirmLabel: string
  busy?: boolean
  danger?: boolean
  disabled?: boolean
  onConfirm: () => void
  onCancel: () => void
  children?: ReactNode
}) {
  const id = useId()
  const cancel = useRef<HTMLButtonElement>(null)

  useEffect(() => {
    cancel.current?.focus()
  }, [])

  return createPortal(
    <div
      className="dialog-backdrop th-confirm"
      role="presentation"
      onClick={() => {
        if (!busy) onCancel()
      }}
      onKeyDown={(event) => {
        if (event.key === 'Escape' && !busy) {
          event.stopPropagation()
          onCancel()
        }
      }}
    >
      <div
        className="dialog"
        role="alertdialog"
        aria-modal="true"
        aria-labelledby={`${id}-title`}
        aria-describedby={`${id}-body`}
        onClick={(event) => event.stopPropagation()}
      >
        <header className="dialog__header">
          <h2 id={`${id}-title`}>{title}</h2>
        </header>
        <div className="dialog__body stack">
          <div id={`${id}-body`} className="stack th-confirm__body">
            {children}
          </div>
          <div className="row th-confirm__actions">
            <button
              type="button"
              className={`btn ${danger ? 'btn--danger' : 'btn--primary'}`}
              onClick={onConfirm}
              disabled={busy || disabled}
              aria-busy={busy}
            >
              {busy ? 'Working…' : confirmLabel}
            </button>
            <button ref={cancel} type="button" className="btn" onClick={onCancel} disabled={busy}>
              Cancel
            </button>
          </div>
        </div>
      </div>
    </div>,
    document.body,
  )
}
