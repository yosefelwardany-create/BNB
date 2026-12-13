import { useEffect, useId, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ApiError } from '@/api/client'
import { duplicateChecklist, type DuplicatePlan } from '@/api/checklists'
import type { Option } from '@/lib/options'
import { toast } from '@/lib/toast'

/**
 * Copy a checklist to other listings in two steps: choose the listings, then
 * read what will be replaced and what will be created, and confirm. A
 * listing's own checklist is replaced in place, never doubled.
 */
export function DuplicateDialog({
  templateId,
  templateName,
  properties,
  excludePropertyId,
  onClose,
}: {
  templateId: string
  templateName: string
  properties: Option[]
  excludePropertyId: string | null
  onClose: () => void
}) {
  const id = useId()
  const queryClient = useQueryClient()
  const first = useRef<HTMLButtonElement>(null)
  const [chosen, setChosen] = useState<string[]>([])
  const [plan, setPlan] = useState<DuplicatePlan | null>(null)
  const targets = properties.filter((property) => property.value !== excludePropertyId)

  const step = plan === null ? 'choose' : 'review'

  useEffect(() => {
    first.current?.focus()
  }, [step])

  const review = useMutation({
    mutationFn: () => duplicateChecklist(templateId, chosen, true),
    onSuccess: (result) => setPlan(result.data),
  })

  const copy = useMutation({
    mutationFn: () => duplicateChecklist(templateId, chosen, false),
    onSuccess: (result) => {
      const count = result.data.created.length + result.data.replaced.length
      toast(`Copied to ${count} ${count === 1 ? 'listing' : 'listings'}`, {
        body: 'Cleans already issued keep their checklist until you apply it to upcoming turnovers there.',
      })
      void queryClient.invalidateQueries({ queryKey: ['checklist-templates'] })
      onClose()
    },
  })

  const error = (review.error ?? copy.error) as unknown
  const busy = review.isPending || copy.isPending

  function toggle(propertyId: string) {
    setPlan(null)
    setChosen((all) => (all.includes(propertyId) ? all.filter((each) => each !== propertyId) : [...all, propertyId]))
  }

  return createPortal(
    <div
      className="dialog-backdrop"
      role="presentation"
      onClick={() => {
        if (!busy) onClose()
      }}
      onKeyDown={(event) => {
        if (event.key === 'Escape' && !busy) onClose()
      }}
    >
      <div className="dialog" role="dialog" aria-modal="true" aria-labelledby={`${id}-title`} onClick={(event) => event.stopPropagation()}>
        <header className="dialog__header">
          <h2 id={`${id}-title`}>Duplicate to listings</h2>
          <p className="small muted">Copies “{templateName}” to the listings you choose.</p>
        </header>
        <div className="dialog__body stack">
          {plan === null ? (
            <fieldset className="th-dup__choices">
              <legend className="field__label">Listings</legend>
              {targets.length === 0 && <p className="small muted">There is no other listing to copy to.</p>}
              {targets.length > 1 && (
                <button
                  ref={first}
                  type="button"
                  className="btn btn--ghost btn--sm"
                  onClick={() => setChosen(chosen.length === targets.length ? [] : targets.map((each) => each.value))}
                >
                  {chosen.length === targets.length ? 'Choose none' : 'Choose all'}
                </button>
              )}
              {targets.map((property) => (
                <label key={property.value} className="th-dup__choice">
                  <input type="checkbox" checked={chosen.includes(property.value)} onChange={() => toggle(property.value)} />
                  {property.label}
                </label>
              ))}
            </fieldset>
          ) : (
            <div className="stack th-dup__plan" aria-live="polite">
              {plan.replaced.length > 0 && (
                <div>
                  <p className="field__label">Replaces the checklist at</p>
                  <ul className="th-dup__list">
                    {plan.replaced.map((entry) => (
                      <li key={entry.property_id}>{entry.property_name}</li>
                    ))}
                  </ul>
                </div>
              )}
              {plan.created.length > 0 && (
                <div>
                  <p className="field__label">Creates a checklist at</p>
                  <ul className="th-dup__list">
                    {plan.created.map((entry) => (
                      <li key={entry.property_id}>{entry.property_name}</li>
                    ))}
                  </ul>
                </div>
              )}
              {plan.skipped.length > 0 && (
                <div>
                  <p className="field__label">Left as it is</p>
                  <ul className="th-dup__list">
                    {plan.skipped.map((entry) => (
                      <li key={entry.property_id}>
                        {entry.property_name}
                        {entry.reason !== undefined && <span className="small muted"> · {entry.reason}</span>}
                      </li>
                    ))}
                  </ul>
                </div>
              )}
              <p className="small muted">Cleans already issued are not changed by copying.</p>
            </div>
          )}

          {error !== null && error !== undefined && (
            <p className="notice notice--error small" role="alert">
              {error instanceof ApiError ? error.message : 'The checklist could not be copied.'}
            </p>
          )}

          <div className="row">
            {plan === null ? (
              <button
                type="button"
                className="btn btn--primary"
                disabled={chosen.length === 0 || busy}
                aria-busy={review.isPending}
                onClick={() => review.mutate()}
              >
                {review.isPending ? 'Checking…' : `Review ${chosen.length} ${chosen.length === 1 ? 'listing' : 'listings'}`}
              </button>
            ) : (
              <>
                <button
                  ref={first}
                  type="button"
                  className="btn btn--primary"
                  disabled={busy || plan.created.length + plan.replaced.length === 0}
                  aria-busy={copy.isPending}
                  onClick={() => copy.mutate()}
                >
                  {copy.isPending ? 'Copying…' : `Copy to ${plan.created.length + plan.replaced.length} ${plan.created.length + plan.replaced.length === 1 ? 'listing' : 'listings'}`}
                </button>
                <button type="button" className="btn" onClick={() => setPlan(null)} disabled={busy}>
                  Back
                </button>
              </>
            )}
            <button type="button" className="btn btn--ghost" onClick={onClose} disabled={busy}>
              Cancel
            </button>
          </div>
        </div>
      </div>
    </div>,
    document.body,
  )
}
