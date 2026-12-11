import { useId, useState, type ReactNode } from 'react'
import { ChevronRight } from 'lucide-react'

/**
 * A settings card that starts closed and says what it is set to.
 *
 * For the blocks somebody opens once a month: who answers, the agent's face,
 * the words that make it hand over. Closed, the header still carries the one
 * line a reader needs ("Claude · account's choice"), so most visits end there
 * without opening anything.
 *
 * The body stays mounted while closed. These cards sit inside a form whose
 * fields are held in the parent's state, and unmounting them would only lose
 * focus and scroll; hiding them loses nothing.
 */
export function CollapsibleCard({
  icon,
  title,
  badge,
  summary,
  defaultOpen = false,
  openWhen = false,
  actions,
  className,
  children,
}: {
  icon?: ReactNode
  title: string
  /** Beside the title, such as a "New" label; opening the card is using it. */
  badge?: ReactNode
  /** One line about the current setting, shown while closed. */
  summary?: ReactNode
  defaultOpen?: boolean
  /**
   * Opens the card each time this turns true, such as when something in it
   * starts waiting on the reader. Closing it again is still the reader's call.
   */
  openWhen?: boolean
  /** Controls kept in the header whether the card is open or not. */
  actions?: ReactNode
  className?: string
  children: ReactNode
}) {
  const [open, setOpen] = useState(defaultOpen || openWhen)
  const [signal, setSignal] = useState(openWhen)

  if (openWhen !== signal) {
    setSignal(openWhen)
    if (openWhen) setOpen(true)
  }

  const bodyId = useId()
  const titleId = useId()
  const summaryId = useId()
  const summarised = !open && summary !== undefined

  return (
    <section className={`card mb-3 collapsible${open ? ' is-open' : ''}${className === undefined ? '' : ` ${className}`}`}>
      <header className="card__header collapsible__header">
        <h2 className="collapsible__heading">
          <button
            type="button"
            className="collapsible__toggle"
            aria-expanded={open}
            aria-controls={bodyId}
            // Named by its title alone, so it reads the same open or closed;
            // the summary is what it says about the current setting.
            aria-labelledby={titleId}
            aria-describedby={summarised ? summaryId : undefined}
            onClick={() => setOpen((current) => !current)}
          >
            <ChevronRight size={16} aria-hidden className="collapsible__chevron" />
            {icon}
            <span id={titleId} className="collapsible__title">
              {title}
            </span>
            {badge}
            {summarised && (
              <span id={summaryId} className="collapsible__summary">
                {summary}
              </span>
            )}
          </button>
        </h2>
        {actions !== undefined && <div className="collapsible__actions">{actions}</div>}
      </header>

      <div id={bodyId} className="card__body stack" hidden={!open}>
        {children}
      </div>
    </section>
  )
}
