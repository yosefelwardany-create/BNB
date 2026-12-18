import { useId, useState } from 'react'
import { Plus, X } from 'lucide-react'
import { labelTone, LABEL_MAX, LABELS_PER_CARD, withLabel, withoutLabel } from '@/components/operations/cardFacts'

/** A card's labels as chips, for reading. */
export function LabelChips({ labels }: { labels: string[] }) {
  return (
    <>
      {labels.map((label) => (
        <li key={label} className={`ops-label ops-label--${labelTone(label)}`}>
          {label}
        </li>
      ))}
    </>
  )
}

/**
 * A card's labels, with a cross on each to take it off and a box to add one
 * (Enter or Add). The labels already used on the board are offered as you
 * type. Each change is passed up as the whole new list.
 */
export function LabelEditor({
  labels,
  suggestions,
  onChange,
  disabled = false,
}: {
  labels: string[]
  suggestions: string[]
  onChange: (labels: string[]) => void
  disabled?: boolean
}) {
  const [draft, setDraft] = useState('')
  const inputId = useId()
  const listId = useId()
  const full = labels.length >= LABELS_PER_CARD

  function add() {
    const next = withLabel(labels, draft)
    setDraft('')
    if (next !== labels) onChange(next)
  }

  return (
    <div className="ops-labels">
      {labels.length > 0 ? (
        <ul className="ops-labels__list" aria-label="Labels">
          {labels.map((label) => (
            <li key={label} className={`ops-label ops-label--${labelTone(label)} ops-label--removable`}>
              <span>{label}</span>
              <button
                type="button"
                className="ops-label__remove"
                aria-label={`Remove label ${label}`}
                disabled={disabled}
                onClick={() => onChange(withoutLabel(labels, label))}
              >
                <X size={12} aria-hidden />
              </button>
            </li>
          ))}
        </ul>
      ) : (
        <p className="small faint">No labels yet.</p>
      )}

      <div className="ops-labels__add">
        <label className="sr-only" htmlFor={inputId}>
          Add a label
        </label>
        <input
          id={inputId}
          type="text"
          list={listId}
          value={draft}
          maxLength={LABEL_MAX}
          placeholder={full ? 'This card has all its labels' : 'Add a label'}
          disabled={disabled || full}
          autoComplete="off"
          onChange={(event) => setDraft(event.target.value)}
          onKeyDown={(event) => {
            if (event.key === 'Enter') {
              event.preventDefault()
              add()
            }
          }}
        />
        <datalist id={listId}>
          {suggestions
            .filter((suggestion) => !labels.includes(suggestion))
            .map((suggestion) => (
              <option key={suggestion} value={suggestion} />
            ))}
        </datalist>
        <button type="button" className="btn btn--sm" onClick={add} disabled={disabled || full || draft.trim() === ''}>
          <Plus size={14} aria-hidden /> Add
        </button>
      </div>
      {full && <p className="small faint">A card holds up to {LABELS_PER_CARD} labels.</p>}
    </div>
  )
}
