import { useState } from 'react'
import { Check } from 'lucide-react'
import type { CleanerSupplyFlag, PortalMeta } from '@/api/cleaner'

/**
 * Low supplies: one tap per thing running out. A tap on a flagged chip takes
 * a mistaken flag back; "Other" asks what it is.
 */
export function SuppliesPanel({
  catalogue,
  flags,
  disabled,
  disabledReason,
  pending,
  onFlag,
  onWithdraw,
}: {
  catalogue: PortalMeta['supplies']
  flags: CleanerSupplyFlag[]
  disabled: boolean
  disabledReason: string | null
  pending: string | null
  onFlag: (item: string, note: string | null) => void
  onWithdraw: (flag: CleanerSupplyFlag) => void
}) {
  const [other, setOther] = useState<string | null>(null)
  const open = flags.filter((flag) => flag.resolved_at === null)

  return (
    <div className="cleaner-supplies">
      {disabled && disabledReason !== null && <p className="cleaner-note small">{disabledReason}</p>}
      <div className="cleaner-chips" role="group" aria-label="Running low">
        {catalogue.map((supply) => {
          const flag = open.find((each) => each.item === supply.key && supply.key !== 'other')
          const pressed = flag !== undefined

          return (
            <button
              key={supply.key}
              type="button"
              className={`cleaner-chip${pressed ? ' cleaner-chip--on' : ''}`}
              aria-pressed={supply.key === 'other' ? other !== null : pressed}
              disabled={disabled || pending === supply.key || (pressed && !flag.mine)}
              onClick={() => {
                if (supply.key === 'other') setOther((current) => (current === null ? '' : null))
                else if (flag !== undefined) onWithdraw(flag)
                else onFlag(supply.key, null)
              }}
            >
              {pressed && <Check size={14} aria-hidden />}
              {supply.label}
            </button>
          )
        })}
      </div>

      {other !== null && !disabled && (
        <form
          className="cleaner-supplies__other"
          onSubmit={(event) => {
            event.preventDefault()
            if (other.trim() === '') return
            onFlag('other', other.trim())
            setOther(null)
          }}
        >
          <label className="field__label" htmlFor="cleaner-supply-other">
            What is running low?
          </label>
          <div className="cleaner-supplies__other-row">
            <input id="cleaner-supply-other" maxLength={500} value={other} onChange={(event) => setOther(event.target.value)} />
            <button type="submit" className="btn btn--secondary" disabled={other.trim() === ''}>
              Flag it
            </button>
          </div>
        </form>
      )}

      {open.some((flag) => flag.item === 'other') && (
        <ul className="cleaner-supplies__others small">
          {open
            .filter((flag) => flag.item === 'other')
            .map((flag) => (
              <li key={flag.id}>
                {flag.note ?? 'Other'}
                {flag.mine && !disabled && (
                  <button type="button" className="btn btn--ghost btn--sm" onClick={() => onWithdraw(flag)}>
                    Take back
                  </button>
                )}
              </li>
            ))}
        </ul>
      )}
    </div>
  )
}
