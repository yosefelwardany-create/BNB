import { useEffect, useRef, useState } from 'react'
import { X } from 'lucide-react'
import { NEW_FEATURES, useNewFeature, type NewFeatureKey } from '@/lib/newFeatures'

/**
 * A small "New" label beside something recently added.
 *
 * Inside a link, button or tab, using that control is the first use and puts
 * the label away; nothing else is drawn, since a button inside a button is
 * neither valid nor reachable. Anywhere else the label carries its own small
 * × to put it away. Either way it lapses by itself after its days.
 */

const INTERACTIVE = 'a[href], button, summary, label, [role="tab"], [role="button"], [role="switch"], [role="menuitem"]'

export function NewBadge({ feature, className }: { feature: NewFeatureKey; className?: string }) {
  const { show, markSeen } = useNewFeature(feature)
  const ref = useRef<HTMLSpanElement>(null)
  // Unknown until mounted: the × is drawn only once it is clear the label is
  // not inside a control of its own.
  const [inside, setInside] = useState<boolean | null>(null)

  useEffect(() => {
    if (!show) return

    const control = ref.current?.parentElement?.closest(INTERACTIVE) ?? null
    setInside(control !== null)

    if (control === null) return

    // Once the click is over. Taken away in the middle of it, a label that was
    // itself pressed is gone before its link hears of the click, and the
    // browser then loads the whole page instead.
    const used = () => void window.setTimeout(markSeen)
    control.addEventListener('click', used)

    return () => control.removeEventListener('click', used)
  }, [markSeen, show])

  if (!show) return null

  return (
    <span ref={ref} className={['new-badge', className].filter(Boolean).join(' ')}>
      New
      {inside === false && (
        <button
          type="button"
          className="new-badge__dismiss"
          aria-label={`Hide the New label on ${NEW_FEATURES[feature].label}`}
          title="Hide this label"
          onClick={(event) => {
            event.stopPropagation()
            markSeen()
          }}
        >
          <X aria-hidden="true" size={10} strokeWidth={3} />
        </button>
      )}
    </span>
  )
}
