import { useId, useRef, useState, type ReactNode } from 'react'
import {
  FileSpreadsheet,
  FileText,
  Globe,
  HardDrive,
  ImageIcon,
  Pencil,
  Presentation,
  type LucideIcon,
} from 'lucide-react'
import { describeLink, type LinkKind } from '@/lib/links'

/**
 * A link, shown as what it is rather than as its address.
 *
 * A Google Docs URL is ninety characters of which a person needs none: what
 * they want to know is "it is a document, on Google, called House manual".
 * The chip says that, keeps the whole address one hover or focus away for
 * anybody checking it is the right one, and opens it in a new tab so the
 * settings screen is still there when they come back.
 */

const ICONS: Record<LinkKind, LucideIcon> = {
  doc: FileText,
  sheet: FileSpreadsheet,
  slides: Presentation,
  drive: HardDrive,
  image: ImageIcon,
  link: Globe,
}

/**
 * The chip itself: an icon for the kind, a title when one is known and a
 * friendly host otherwise, and the full address on hover and on focus.
 */
export function LinkChip({
  url,
  title,
  onEdit,
  editLabel = 'Change this link',
}: {
  url: string
  /** A known title, such as a document's own name. */
  title?: string | null
  /** Offers a pencil that reveals the full address for editing. */
  onEdit?: () => void
  editLabel?: string
}) {
  const tip = useId()
  const described = describeLink(url)
  const Icon = ICONS[described.kind]
  const label = title !== undefined && title !== null && title.trim() !== '' ? title.trim() : described.label

  return (
    <span className={`link-chip link-chip--${described.kind}`}>
      {described.openable ? (
        <a
          className="link-chip__link"
          href={url}
          target="_blank"
          rel="noopener noreferrer"
          title={url}
          aria-describedby={tip}
        >
          <Icon size={15} aria-hidden className="link-chip__icon" />
          <span className="link-chip__label">{label}</span>
        </a>
      ) : (
        // Not a web address, so not something to follow: shown, and focusable
        // so the full text is still one Tab away.
        <span className="link-chip__link" tabIndex={0} title={url} aria-describedby={tip}>
          <Icon size={15} aria-hidden className="link-chip__icon" />
          <span className="link-chip__label">{label}</span>
        </span>
      )}
      {/* The whole address, for focus as well as hover: a `title` alone is
          never shown to somebody moving through the page with a keyboard. */}
      <span id={tip} role="tooltip" className="link-chip__tip">
        {url}
      </span>
      {onEdit !== undefined && (
        <button type="button" className="link-chip__edit" aria-label={editLabel} title={editLabel} onClick={onEdit}>
          <Pencil size={13} aria-hidden />
        </button>
      )}
    </span>
  )
}

/**
 * A link setting: the chip while it is set, the full address while it is edited.
 *
 * Empty, it is simply the input — there is nothing to show as a chip. Once a
 * link is there, the chip is what a person reads, and the pencil brings the
 * address back for editing with the whole of it in view.
 */
export function LinkField({
  id,
  label,
  value,
  onChange,
  title,
  placeholder,
  disabled = false,
  hint,
  editLabel,
}: {
  id: string
  label: ReactNode
  value: string
  onChange: (value: string) => void
  title?: string | null
  placeholder?: string
  disabled?: boolean
  hint?: ReactNode
  editLabel?: string
}) {
  const [editing, setEditing] = useState(false)
  const input = useRef<HTMLInputElement>(null)
  const showChip = value.trim() !== '' && !editing

  return (
    <div className="field link-field">
      {showChip ? (
        <span className="field__label" id={`${id}-label`}>
          {label}
        </span>
      ) : (
        <label className="field__label" htmlFor={id}>
          {label}
        </label>
      )}

      {showChip ? (
        <div className="link-field__chip" role="group" aria-labelledby={`${id}-label`}>
          <LinkChip
            url={value.trim()}
            title={title}
            editLabel={editLabel}
            onEdit={
              disabled
                ? undefined
                : () => {
                    setEditing(true)
                    // After the input exists, so the caret lands in it.
                    requestAnimationFrame(() => input.current?.focus())
                  }
            }
          />
        </div>
      ) : (
        <input
          ref={input}
          id={id}
          type="url"
          placeholder={placeholder}
          value={value}
          disabled={disabled}
          // Typing keeps the address in view; leaving the box turns it back
          // into a chip, which is how a person checks they pasted the right one.
          onFocus={() => setEditing(true)}
          onBlur={() => setEditing(false)}
          onChange={(event) => onChange(event.target.value)}
          onKeyDown={(event) => {
            // Enter would submit the surrounding form; here it means "done".
            if ((event.key === 'Enter' || event.key === 'Escape') && value.trim() !== '') {
              event.preventDefault()
              event.currentTarget.blur()
            }
          }}
        />
      )}

      {hint !== undefined && <p className="field__hint small faint">{hint}</p>}
    </div>
  )
}
