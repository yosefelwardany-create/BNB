import { useEffect, useId, useState, type FormEvent } from 'react'
import { createPortal } from 'react-dom'
import { X } from 'lucide-react'
import { ApiError } from '@/api/client'
import { columnLabel, COLUMNS, isColumnKey, PRIORITIES, useCardMutations, type BoardCard, type ColumnKey } from '@/api/operationsBoard'
import { deadlineFrom } from '@/components/operations/cardFacts'
import { DeadlineFields } from '@/components/operations/DeadlineEditor'
import { LabelEditor } from '@/components/operations/LabelEditor'
import type { Option } from '@/lib/options'
import { toast } from '@/lib/toast'

/** A person adds a card. It lands in the column chosen, To do unless they say. */
export function AddCardDialog({
  column,
  properties,
  defaultPropertyId,
  zoneFor,
  labelsInUse,
  onClose,
  onAdded,
}: {
  column: ColumnKey
  properties: Option[]
  /** The property the board is filtered to, if any. */
  defaultPropertyId?: string
  /** A property's time zone, which its deadlines are set on. */
  zoneFor: (propertyId: string) => string | null
  labelsInUse: string[]
  onClose: () => void
  onAdded: (card: BoardCard) => void
}) {
  const { create } = useCardMutations()
  const uid = useId()
  const [title, setTitle] = useState('')
  const [where, setWhere] = useState<ColumnKey>(column === 'done' ? 'todo' : column)
  const [propertyId, setPropertyId] = useState(defaultPropertyId ?? (properties.length === 1 ? (properties[0]?.value ?? '') : ''))
  const [priority, setPriority] = useState('normal')
  const [deadline, setDeadline] = useState({ date: '', time: '' })
  const [labels, setLabels] = useState<string[]>([])
  const [description, setDescription] = useState('')

  const zone = propertyId === '' ? null : zoneFor(propertyId)
  const error = create.error instanceof ApiError ? create.error : null
  const general = create.error !== null && (error === null || Object.keys(error.errors).length === 0)

  useEffect(() => {
    function onKey(event: KeyboardEvent) {
      if (event.key === 'Escape') onClose()
    }

    window.addEventListener('keydown', onKey)

    return () => window.removeEventListener('keydown', onKey)
  }, [onClose])

  function submit(event: FormEvent) {
    event.preventDefault()
    if (title.trim() === '' || create.isPending) return

    create.mutate(
      {
        title: title.trim(),
        column: where,
        priority,
        labels,
        due_at: deadlineFrom(deadline.date, deadline.time, zone),
        description: description.trim() === '' ? null : description.trim(),
        ...(propertyId === '' ? {} : { property_id: propertyId }),
      },
      {
        onSuccess: (response) => {
          toast('Card added', { body: `${response.data.title} in ${columnLabel(response.data.column)}` })
          onAdded(response.data)
        },
      },
    )
  }

  const fieldError = (name: string) => error?.fieldError(name)

  return createPortal(
    <div className="dialog-backdrop" role="presentation" onClick={onClose}>
      <div className="dialog ops-add" role="dialog" aria-modal="true" aria-labelledby={`${uid}-title`} onClick={(event) => event.stopPropagation()}>
        <header className="dialog__header row row--between">
          <div>
            <h2 id={`${uid}-title`}>Add a card</h2>
            <p className="small muted">Something that needs doing at a property. The bots can look after it too.</p>
          </div>
          <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close">
            <X size={16} aria-hidden />
          </button>
        </header>

        <form className="dialog__body stack" onSubmit={submit}>
          {general && (
            <div className="notice notice--error" role="alert">
              {create.error instanceof ApiError ? create.error.message : 'The card could not be added.'}
            </div>
          )}

          <div className="field">
            <label className="field__label" htmlFor={`${uid}-name`}>
              What needs doing <span className="field__required" aria-hidden>*</span>
            </label>
            <input
              id={`${uid}-name`}
              type="text"
              value={title}
              maxLength={255}
              required
              autoFocus
              aria-invalid={fieldError('title') !== undefined || undefined}
              onChange={(event) => setTitle(event.target.value)}
            />
            {fieldError('title') !== undefined && <p className="field__error">{fieldError('title')}</p>}
          </div>

          <div className="ops-add__grid">
            <div className="field">
              <label className="field__label" htmlFor={`${uid}-column`}>
                Column
              </label>
              <select
                id={`${uid}-column`}
                value={where}
                onChange={(event) => {
                  if (isColumnKey(event.target.value)) setWhere(event.target.value)
                }}
              >
                {COLUMNS.filter((option) => option.key !== 'done').map((option) => (
                  <option key={option.key} value={option.key}>
                    {option.label}
                  </option>
                ))}
              </select>
            </div>

            <div className="field">
              <label className="field__label" htmlFor={`${uid}-property`}>
                Property
              </label>
              <select
                id={`${uid}-property`}
                value={propertyId}
                aria-invalid={fieldError('property_id') !== undefined || undefined}
                onChange={(event) => setPropertyId(event.target.value)}
              >
                <option value="">Choose a property</option>
                {properties.map((option) => (
                  <option key={option.value} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </select>
              {fieldError('property_id') !== undefined && <p className="field__error">{fieldError('property_id')}</p>}
            </div>

            <div className="field">
              <label className="field__label" htmlFor={`${uid}-priority`}>
                Priority
              </label>
              <select id={`${uid}-priority`} value={priority} onChange={(event) => setPriority(event.target.value)}>
                {PRIORITIES.map((option) => (
                  <option key={option.value} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </select>
            </div>
          </div>

          <DeadlineFields date={deadline.date} time={deadline.time} timeZone={zone} onChange={setDeadline} />
          {fieldError('due_at') !== undefined && <p className="field__error">{fieldError('due_at')}</p>}

          <div className="field">
            <span className="field__label">Labels</span>
            <LabelEditor labels={labels} suggestions={labelsInUse} onChange={setLabels} />
            {fieldError('labels') !== undefined && <p className="field__error">{fieldError('labels')}</p>}
          </div>

          <div className="field">
            <label className="field__label" htmlFor={`${uid}-notes`}>
              Notes
            </label>
            <textarea id={`${uid}-notes`} rows={3} value={description} onChange={(event) => setDescription(event.target.value)} />
          </div>

          <div className="row row--between">
            <button type="button" className="btn" onClick={onClose}>
              Cancel
            </button>
            <button type="submit" className="btn btn--primary" disabled={create.isPending || title.trim() === ''}>
              {create.isPending ? 'Adding' : 'Add card'}
            </button>
          </div>
        </form>
      </div>
    </div>,
    document.body,
  )
}
