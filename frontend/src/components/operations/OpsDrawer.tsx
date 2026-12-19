import { useEffect, useRef, type KeyboardEvent, type ReactNode } from 'react'
import { createPortal } from 'react-dom'

/**
 * A panel at the side of the board: a card's details, or the removed cards.
 * A drawer from the right on a computer and the whole screen on a phone
 * (styles/operations-board.css).
 *
 * The focus goes into it when it opens and stays there, Escape or a press on
 * the backdrop closes it, and the focus goes back to where it was.
 */
export function OpsDrawer({
  className,
  labelledBy,
  onClose,
  children,
}: {
  className?: string
  /** The id of the panel's heading, which names it. */
  labelledBy: string
  onClose: () => void
  children: ReactNode
}) {
  const panel = useRef<HTMLElement>(null)

  useEffect(() => {
    const before = document.activeElement instanceof HTMLElement ? document.activeElement : null
    const element = panel.current

    // The first thing marked to take it, else the panel itself.
    const first = element?.querySelector<HTMLElement>('[data-autofocus]') ?? element
    first?.focus()

    return () => {
      if (before !== null && before !== document.body && before.isConnected) before.focus()
    }
  }, [])

  // Escape closes the panel, unless something above it (the mini chat)
  // already used it.
  useEffect(() => {
    function onKey(event: globalThis.KeyboardEvent) {
      if (event.key === 'Escape' && !event.defaultPrevented) onClose()
    }

    document.addEventListener('keydown', onKey)

    return () => document.removeEventListener('keydown', onKey)
  }, [onClose])

  function keepFocusInside(event: KeyboardEvent<HTMLElement>) {
    if (event.key !== 'Tab') return

    const focusable = Array.from(
      event.currentTarget.querySelectorAll<HTMLElement>(
        'a[href], button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex="-1"])',
      ),
    )
    const first = focusable[0]
    const last = focusable[focusable.length - 1]
    if (first === undefined || last === undefined) return

    if (event.shiftKey && (document.activeElement === first || document.activeElement === event.currentTarget)) {
      event.preventDefault()
      last.focus()
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault()
      first.focus()
    }
  }

  return createPortal(
    <div className="drawer-backdrop ops-drawer-backdrop" role="presentation" onClick={onClose}>
      <aside
        ref={panel}
        className={['drawer', 'ops-drawer', className].filter(Boolean).join(' ')}
        role="dialog"
        aria-modal="true"
        aria-labelledby={labelledBy}
        tabIndex={-1}
        onClick={(event) => event.stopPropagation()}
        onKeyDown={keepFocusInside}
      >
        {children}
      </aside>
    </div>,
    document.body,
  )
}
