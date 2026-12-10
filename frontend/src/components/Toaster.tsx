import { useEffect, useSyncExternalStore } from 'react'
import { Check, X } from 'lucide-react'
import {
  TOAST_DURATION,
  currentToasts,
  dismissToast,
  subscribeToasts,
  type Toast,
} from '@/lib/toast'

/** Renders the toasts raised through `toast()` in the bottom corner. */
export function Toaster() {
  const items = useSyncExternalStore(subscribeToasts, currentToasts, currentToasts)

  return (
    <div className="toaster" role="status" aria-live="polite">
      {items.map((item) => (
        <ToastCard key={item.id} item={item} />
      ))}
    </div>
  )
}

function ToastCard({ item }: { item: Toast }) {
  useEffect(() => {
    const timer = window.setTimeout(() => dismissToast(item.id), TOAST_DURATION)
    return () => window.clearTimeout(timer)
  }, [item.id])

  return (
    <div className={`toast toast--${item.tone}`} onClick={() => dismissToast(item.id)}>
      <span className="toast__icon" aria-hidden="true">
        {item.tone === 'error' ? <X size={15} strokeWidth={2.6} /> : <Check size={15} strokeWidth={2.6} />}
      </span>
      <div>
        <div className="toast__title">{item.title}</div>
        {item.body !== undefined && <div className="toast__body">{item.body}</div>}
      </div>
      <span className="toast__timer" style={{ animationDuration: `${TOAST_DURATION}ms` }} />
    </div>
  )
}
