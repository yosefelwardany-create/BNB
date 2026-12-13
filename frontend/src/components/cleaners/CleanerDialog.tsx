import { useEffect, useId, useState, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { Eye, EyeOff, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import {
  PAY_UNIT_LABELS,
  type Cleaner,
  type CleanerAccess,
  type CleanerInput,
  type CleanerRank,
  type PayRateUnit,
} from '@/api/cleaners'
import { Segmented } from '@/components/Segmented'

type Coverage = Record<string, CleanerRank | ''>

/**
 * Adding a cleaner, or changing one.
 *
 * Adding offers the two ways a cleaner gets in: an invitation link (the
 * default), or a password the host sets now and tells them in person. The
 * password is sent once and never shown again. Pay rate is the host's note:
 * nothing a cleaner reads carries it.
 *
 * Editing sends only what changed, so a colleague's change to another field
 * made while this was open is not overwritten.
 */
export function CleanerDialog({
  cleaner,
  properties,
  currencies,
  defaultCurrency,
  units,
  pending,
  error,
  onSubmit,
  onClose,
}: {
  /** Present when editing. */
  cleaner?: Cleaner
  /** The properties this host can give them, or null when they cannot assign. */
  properties: { id: string; name: string }[] | null
  currencies: string[]
  defaultCurrency: string
  units: PayRateUnit[]
  pending: boolean
  error: unknown
  onSubmit: (input: CleanerInput) => void
  onClose: () => void
}) {
  const editing = cleaner !== undefined
  const uid = useId()
  const id = (name: string) => `${uid}-${name}`

  const [firstName, setFirstName] = useState(cleaner?.first_name ?? '')
  const [lastName, setLastName] = useState(cleaner?.last_name ?? '')
  const [email, setEmail] = useState(cleaner?.email ?? '')
  const [phone, setPhone] = useState(cleaner?.phone ?? '')
  const [notes, setNotes] = useState(cleaner?.notes ?? '')
  const [access, setAccess] = useState<CleanerAccess>('invite')
  const [password, setPassword] = useState('')
  const [showPassword, setShowPassword] = useState(false)
  const [rate, setRate] = useState(cleaner?.pay_rate?.formatted ?? '')
  const [currency, setCurrency] = useState(cleaner?.pay_rate?.currency ?? defaultCurrency)
  const [unit, setUnit] = useState<PayRateUnit>(cleaner?.pay_rate?.unit ?? 'per_turnover')
  const initialCoverage: Coverage = Object.fromEntries((cleaner?.properties ?? []).map((item) => [item.id, item.rank]))
  const [coverage, setCoverage] = useState<Coverage>(initialCoverage)

  useEffect(() => {
    function onKey(event: KeyboardEvent) {
      if (event.key === 'Escape') onClose()
    }

    window.addEventListener('keydown', onKey)

    return () => window.removeEventListener('keydown', onKey)
  }, [onClose])

  const apiError = error instanceof ApiError ? error : null
  const fieldError = (name: string) => apiError?.fieldError(name)
  const shortPassword = access === 'password' && password.length > 0 && password.length < 10
  const currencyChoices = currencies.includes(currency) ? currencies : [currency, ...currencies]

  function chosenCoverage(): { property_id: string; rank: CleanerRank }[] {
    return Object.entries(coverage)
      .filter((entry): entry is [string, CleanerRank] => entry[1] !== '')
      .map(([property_id, rank]) => ({ property_id, rank }))
  }

  function submit() {
    const trimmed = (value: string) => (value.trim() === '' ? null : value.trim())
    const payRate = rate.trim() === '' ? null : { amount: rate.trim(), currency, unit }

    if (!editing) {
      onSubmit({
        first_name: firstName.trim(),
        last_name: trimmed(lastName),
        email: email.trim(),
        phone: trimmed(phone),
        notes: trimmed(notes),
        pay_rate: payRate,
        ...(properties !== null ? { properties: chosenCoverage() } : {}),
        access,
        ...(access === 'password' ? { password } : {}),
      })
      return
    }

    const changes: CleanerInput = {}
    if (firstName.trim() !== (cleaner.first_name ?? '')) changes.first_name = firstName.trim()
    if (trimmed(lastName) !== (cleaner.last_name ?? null)) changes.last_name = trimmed(lastName)
    if (trimmed(phone) !== (cleaner.phone ?? null)) changes.phone = trimmed(phone)
    if (trimmed(notes) !== (cleaner.notes ?? null)) changes.notes = trimmed(notes)

    const before = cleaner.pay_rate
    const rateChanged =
      payRate === null
        ? before !== null
        : before === null || before.formatted !== payRate.amount || before.currency !== payRate.currency || before.unit !== payRate.unit
    if (rateChanged) changes.pay_rate = payRate

    const now = chosenCoverage()
    const was = Object.entries(initialCoverage).map(([property_id, rank]) => ({ property_id, rank }))
    const key = (list: { property_id: string; rank: string }[]) =>
      list.map((item) => `${item.property_id}:${item.rank}`).sort().join(',')
    if (properties !== null && key(now) !== key(was)) changes.properties = now

    onSubmit(changes)
  }

  const title = editing ? `Edit ${cleaner.name}` : 'Add cleaner'

  return createPortal(
    <div className="dialog-backdrop" role="presentation" onClick={onClose}>
      <div
        className="dialog cleaner-dialog"
        role="dialog"
        aria-modal="true"
        aria-label={title}
        onClick={(event) => event.stopPropagation()}
      >
        <header className="dialog__header row row--between">
          <div>
            <h2>{title}</h2>
            <p className="small muted">
              {editing
                ? 'Their email is how they sign in, so they change it themselves.'
                : 'A cleaner login sees only the turnovers given to them: no bookings, prices, guest contacts, inbox or settings.'}
            </p>
          </div>
          <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close">
            <X size={16} aria-hidden />
          </button>
        </header>

        <form
          className="dialog__body stack"
          onSubmit={(event) => {
            event.preventDefault()
            submit()
          }}
        >
          {apiError !== null && Object.keys(apiError.errors).length === 0 && (
            <div className="notice notice--error" role="alert">
              {apiError.message}
            </div>
          )}

          <div className="cleaner-dialog__pair">
            <Field id={id('first_name')} label="First name" required error={fieldError('first_name')}>
              <input id={id('first_name')} value={firstName} onChange={(e) => setFirstName(e.target.value)} required autoComplete="off" />
            </Field>
            <Field id={id('last_name')} label="Last name" error={fieldError('last_name')}>
              <input id={id('last_name')} value={lastName} onChange={(e) => setLastName(e.target.value)} autoComplete="off" />
            </Field>
          </div>

          {!editing && (
            <Field id={id('email')} label="Email" required hint="What they sign in with." error={fieldError('email')}>
              <input id={id('email')} type="email" value={email} onChange={(e) => setEmail(e.target.value)} required autoComplete="off" />
            </Field>
          )}

          <Field id={id('phone')} label="Phone" error={fieldError('phone')}>
            <input id={id('phone')} type="tel" value={phone} onChange={(e) => setPhone(e.target.value)} autoComplete="off" />
          </Field>

          {!editing && (
            <div className="field">
              <span className="field__label" id={id('access-label')}>
                How they get in
              </span>
              <Segmented
                label="How they get in"
                value={access}
                options={[
                  { value: 'invite', label: 'Invitation link' },
                  { value: 'password', label: 'Set a password now' },
                ]}
                onChange={setAccess}
              />
              {access === 'invite' ? (
                <p className="field__hint">
                  You get a link to send them, shown once. They choose their own password when they open it.
                </p>
              ) : (
                <>
                  <label className="field__label mt-2" htmlFor={id('password')}>
                    Password<span className="field__required" aria-hidden> *</span>
                  </label>
                  <div className="cleaner-dialog__password">
                    <input
                      id={id('password')}
                      type={showPassword ? 'text' : 'password'}
                      value={password}
                      minLength={10}
                      required
                      autoComplete="new-password"
                      aria-describedby={id('password-hint')}
                      onChange={(e) => setPassword(e.target.value)}
                    />
                    <button
                      type="button"
                      className="btn btn--ghost btn--sm"
                      aria-label={showPassword ? 'Hide password' : 'Show password'}
                      aria-pressed={showPassword}
                      onClick={() => setShowPassword((shown) => !shown)}
                    >
                      {showPassword ? <EyeOff size={16} aria-hidden /> : <Eye size={16} aria-hidden />}
                    </button>
                  </div>
                  <p className="field__hint" id={id('password-hint')}>
                    At least 10 characters. Tell them yourself: it is not emailed and not shown again. Their login works
                    straight away, and the activity log records that you set it.
                  </p>
                  {(shortPassword || fieldError('password') !== undefined) && (
                    <p className="field__error" role="alert">
                      {fieldError('password') ?? 'At least 10 characters.'}
                    </p>
                  )}
                </>
              )}
            </div>
          )}

          <fieldset className="cleaner-dialog__rate">
            <legend className="field__label">Pay rate (optional)</legend>
            <div className="cleaner-dialog__rate-row">
              <input
                id={id('rate')}
                type="number"
                inputMode="decimal"
                min="0"
                step="0.01"
                value={rate}
                placeholder="e.g. 25"
                aria-label="Amount"
                onChange={(e) => setRate(e.target.value)}
              />
              <select aria-label="Currency" value={currency} onChange={(e) => setCurrency(e.target.value)}>
                {currencyChoices.map((code) => (
                  <option key={code} value={code}>
                    {code}
                  </option>
                ))}
              </select>
              <select aria-label="Per" value={unit} onChange={(e) => setUnit(e.target.value as PayRateUnit)}>
                {units.map((each) => (
                  <option key={each} value={each}>
                    {PAY_UNIT_LABELS[each]}
                  </option>
                ))}
              </select>
            </div>
            <p className="field__hint">For you and other hosts. Never shown to the cleaner.</p>
            {(fieldError('pay_rate.amount') ?? fieldError('pay_rate.currency') ?? fieldError('pay_rate.unit')) !== undefined && (
              <p className="field__error" role="alert">
                {fieldError('pay_rate.amount') ?? fieldError('pay_rate.currency') ?? fieldError('pay_rate.unit')}
              </p>
            )}
          </fieldset>

          {properties !== null && properties.length > 0 && (
            <fieldset className="cleaner-dialog__coverage">
              <legend className="field__label">Properties they clean</legend>
              <p className="field__hint">
                The primary gets each new turnover there; a backup gets it when the primary cannot.
              </p>
              <ul className="cleaner-dialog__properties">
                {properties.map((property) => (
                  <li key={property.id}>
                    <label htmlFor={id(`cover-${property.id}`)} className="truncate">
                      {property.name}
                    </label>
                    <select
                      id={id(`cover-${property.id}`)}
                      value={coverage[property.id] ?? ''}
                      onChange={(e) => setCoverage((all) => ({ ...all, [property.id]: e.target.value as CleanerRank | '' }))}
                    >
                      <option value="">Not theirs</option>
                      <option value="primary">Primary</option>
                      <option value="backup">Backup</option>
                    </select>
                  </li>
                ))}
              </ul>
              {fieldError('properties') !== undefined && (
                <p className="field__error" role="alert">
                  {fieldError('properties')}
                </p>
              )}
            </fieldset>
          )}

          <Field id={id('notes')} label="Notes" hint="For hosts only." error={fieldError('notes')}>
            <textarea id={id('notes')} rows={2} value={notes} onChange={(e) => setNotes(e.target.value)} />
          </Field>

          <div className="row row--between">
            <button type="button" className="btn" onClick={onClose}>
              Cancel
            </button>
            <button type="submit" className="btn btn--primary" disabled={pending || shortPassword}>
              {pending ? 'Saving…' : editing ? 'Save' : access === 'invite' ? 'Add and get link' : 'Add cleaner'}
            </button>
          </div>
        </form>
      </div>
    </div>,
    document.body,
  )
}

function Field({
  id,
  label,
  required = false,
  hint,
  error,
  children,
}: {
  id: string
  label: string
  required?: boolean
  hint?: string
  error?: string
  children: ReactNode
}) {
  return (
    <div className="field">
      <label className="field__label" htmlFor={id}>
        {label}
        {required && (
          <span className="field__required" aria-hidden>
            {' '}
            *
          </span>
        )}
      </label>
      {children}
      {hint !== undefined && <p className="field__hint">{hint}</p>}
      {error !== undefined && (
        <p className="field__error" role="alert">
          {error}
        </p>
      )}
    </div>
  )
}
