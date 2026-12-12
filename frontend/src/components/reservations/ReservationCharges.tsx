import { useEffect, useId, useRef, useState, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  Ban,
  CircleCheck,
  Clock3,
  ExternalLink,
  FileText,
  Hammer,
  ImagePlus,
  PawPrint,
  Pencil,
  Plus,
  Receipt,
  RotateCcw,
  UserPlus,
  X,
  type LucideIcon,
} from 'lucide-react'
import { api, ApiError } from '@/api/client'
import { NewBadge } from '@/components/NewBadge'
import type { MessageAttachment, Reservation } from '@/api/types'
import {
  feeClaimsKey,
  type FeeClaim,
  type FeeClaimEvidence,
  type FeeClaimKind,
  type FeeClaimList,
  type FeeClaimStatus,
} from '@/api/feeClaims'
import { Chip } from '@/components/Chip'
import { Lightbox } from '@/components/inbox/MessageAttachments'
import { useAttachmentBlob, useInView } from '@/lib/attachments'
import { useAuth } from '@/lib/auth'
import { formatDay } from '@/lib/datetime'
import { minorDigits, toMinorUnits } from '@/lib/feeClaims'
import { formatMoney } from '@/lib/format'
import { toast } from '@/lib/toast'

/**
 * "Fees & claims" on a booking: a paid late checkout, an extra guest, a pet,
 * a damage claim — each with its amount, its photos, and whether it was
 * paid or waived.
 *
 * Tracking only. Habitat does not charge the guest; an Airbnb damage claim
 * is filed in Airbnb's Resolution Center and recorded here to keep track.
 * Totals are per currency and never added across currencies.
 *
 * Self-contained: give it a booking's id and it reads and changes its own
 * data, so it can sit on the reservations screen or beside a thread.
 */

const KIND_ICONS: Record<FeeClaimKind, LucideIcon> = {
  late_checkout: Clock3,
  extra_guest: UserPlus,
  pet: PawPrint,
  damage: Hammer,
  other: Receipt,
}

const STATUS_COLOURS: Record<FeeClaimStatus, string> = {
  pending: 'amber',
  paid: 'emerald',
  waived: 'zinc',
}

export function ReservationCharges({
  reservationId,
  timeZone,
}: {
  reservationId: string
  /** The property's zone, for the date a fee was paid. */
  timeZone?: string | null
}) {
  const { can } = useAuth()
  const queryClient = useQueryClient()
  const [editing, setEditing] = useState<FeeClaim | 'new' | null>(null)
  const [settling, setSettling] = useState<{ claim: FeeClaim; to: FeeClaimStatus } | null>(null)
  const [viewing, setViewing] = useState<{ pictures: MessageAttachment[]; index: number } | null>(null)
  const mayChange = can('reservations.update')

  const list = useQuery({
    queryKey: feeClaimsKey(reservationId),
    queryFn: () => api.get<FeeClaimList>(`reservations/${reservationId}/fee-claims`),
  })
  const refresh = () => void queryClient.invalidateQueries({ queryKey: feeClaimsKey(reservationId) })

  const claims = list.data?.data ?? []
  const meta = list.data?.meta

  return (
    <section className="fee-claims" aria-labelledby={`fee-claims-${reservationId}`}>
      <header className="fee-claims__header">
        <h3 id={`fee-claims-${reservationId}`}>
          Fees &amp; claims <NewBadge feature="fees-and-claims" />
        </h3>
        {mayChange && meta !== undefined && (
          <button type="button" className="btn btn--sm" onClick={() => setEditing('new')}>
            <Plus size={14} aria-hidden /> Add
          </button>
        )}
      </header>

      <p className="small muted fee-claims__scope">
        Tracking only: Habitat does not charge the guest. Record what was asked for and whether it was paid.
        {meta?.channel.is_airbnb && (
          <>
            {' '}
            An Airbnb damage claim is filed in{' '}
            <a href={meta.channel.resolution_center_url} target="_blank" rel="noreferrer">
              Airbnb&apos;s Resolution Center <ExternalLink size={11} aria-hidden />
            </a>
            ; keep track of it here.
          </>
        )}
      </p>

      {list.isLoading ? (
        <p className="small faint">Loading…</p>
      ) : list.error !== null ? (
        <p className="small fee-claims__error" role="alert">
          {list.error instanceof ApiError ? list.error.message : 'Fees and claims could not be loaded.'}
        </p>
      ) : (
        <>
          {meta?.storage.notice != null && (
            <div className="notice notice--warning small" role="note">
              {meta.storage.notice}
            </div>
          )}

          {claims.length === 0 ? (
            <p className="small faint">Nothing recorded for this booking.</p>
          ) : (
            <>
              <ul className="fee-claims__totals" aria-label="Totals by currency">
                {(meta?.totals ?? []).map((total) => (
                  <li key={total.currency}>
                    <span className="fee-claims__currency">{total.currency}</span>
                    <span>
                      Pending <strong>{formatMoney(total.pending)}</strong>
                    </span>
                    <span>
                      Paid <strong>{formatMoney(total.paid)}</strong>
                    </span>
                    {total.waived.amount > 0 && (
                      <span className="faint">Waived {formatMoney(total.waived)}</span>
                    )}
                  </li>
                ))}
              </ul>

              <ul className="fee-claims__list">
                {claims.map((claim) => (
                  <ClaimRow
                    key={claim.id}
                    claim={claim}
                    reservationId={reservationId}
                    timeZone={timeZone}
                    mayChange={mayChange}
                    canUpload={meta?.storage.problem == null}
                    threadFiles={meta?.thread_files ?? null}
                    onEdit={() => setEditing(claim)}
                    onSettle={(to) => setSettling({ claim, to })}
                    onView={(pictures, index) => setViewing({ pictures, index })}
                    onChanged={refresh}
                  />
                ))}
              </ul>
            </>
          )}
        </>
      )}

      {editing !== null && meta !== undefined && (
        <ClaimDialog
          reservationId={reservationId}
          claim={editing === 'new' ? null : editing}
          kinds={meta.kinds}
          currencies={meta.currencies}
          isAirbnb={meta.channel.is_airbnb}
          resolutionCenter={meta.channel.resolution_center_url}
          onClose={() => setEditing(null)}
          onSaved={refresh}
        />
      )}

      {settling !== null && (
        <SettleDialog
          reservationId={reservationId}
          claim={settling.claim}
          to={settling.to}
          onClose={() => setSettling(null)}
          onSaved={refresh}
        />
      )}

      {viewing !== null && (
        <Lightbox
          pictures={viewing.pictures}
          index={viewing.index}
          onMove={(index) => setViewing({ ...viewing, index })}
          onClose={() => setViewing(null)}
        />
      )}
    </section>
  )
}

function ClaimRow({
  claim,
  reservationId,
  timeZone,
  mayChange,
  canUpload,
  threadFiles,
  onEdit,
  onSettle,
  onView,
  onChanged,
}: {
  claim: FeeClaim
  reservationId: string
  timeZone?: string | null
  mayChange: boolean
  canUpload: boolean
  threadFiles: FeeClaimList['meta']['thread_files']
  onEdit: () => void
  onSettle: (to: FeeClaimStatus) => void
  onView: (pictures: MessageAttachment[], index: number) => void
  onChanged: () => void
}) {
  const Icon = KIND_ICONS[claim.kind] ?? Receipt
  const fileInput = useRef<HTMLInputElement>(null)
  const pickId = useId()
  const base = `reservations/${reservationId}/fee-claims/${claim.id}`

  const upload = useMutation({
    mutationFn: (file: File) => {
      const form = new FormData()
      form.append('file', file)
      return api.post(`${base}/evidence`, form)
    },
    onSuccess: onChanged,
    onError: (error) => toast(error instanceof ApiError ? (error.fieldError('file') ?? error.message) : 'The file could not be added.'),
  })
  const link = useMutation({
    mutationFn: (attachmentId: string) => api.post(`${base}/evidence`, { message_attachment_id: attachmentId }),
    onSuccess: onChanged,
    onError: (error) =>
      toast(error instanceof ApiError ? (error.fieldError('message_attachment_id') ?? error.message) : 'It could not be added.'),
  })
  const remove = useMutation({
    mutationFn: (evidence: FeeClaimEvidence) => api.delete(`${base}/evidence/${evidence.id}`),
    onSuccess: onChanged,
    onError: (error) => toast(error instanceof ApiError ? error.message : 'It could not be removed.'),
  })

  const pictures: MessageAttachment[] = claim.evidence
    .filter((item) => item.kind === 'image')
    .map((item) => ({
      id: item.id,
      message_id: null,
      kind: 'image',
      name: item.name,
      mime_type: item.mime_type,
      size: item.size,
      source: 'upload',
      href: item.href,
      thumbnail_href: item.thumbnail_href,
      failure_reason: null,
    }))
  const linked = new Set(claim.evidence.map((item) => item.id))
  const offered = (threadFiles ?? []).filter((file) => !linked.has(file.id))

  return (
    <li className="fee-claims__item" aria-label={`${claim.kind_label}: ${claim.description}`}>
      <span className={`fee-claims__icon fee-claims__icon--${claim.kind}`} aria-hidden>
        <Icon size={16} />
      </span>
      <div className="fee-claims__main">
        <div className="fee-claims__line">
          <span className="fee-claims__what">
            <strong>{claim.description}</strong>
            <span className="small faint"> · {claim.kind_label}</span>
          </span>
          <span className="fee-claims__amount">{formatMoney(claim.amount)}</span>
          <Chip label={claim.status_label} colour={STATUS_COLOURS[claim.status]} />
        </div>

        {claim.status === 'paid' && claim.paid_at !== null && (
          <div className="small faint">
            Paid {formatDay(claim.paid_at, { timeZone: timeZone ?? undefined })}
            {claim.status_changed_by !== null && `, marked by ${claim.status_changed_by}`}
          </div>
        )}
        {claim.status === 'waived' && (
          <div className="small faint">
            Waived{claim.waived_reason !== null && `: ${claim.waived_reason}`}
            {claim.status_changed_by !== null && ` (${claim.status_changed_by})`}
          </div>
        )}
        {claim.notes !== null && claim.notes !== '' && <div className="small muted fee-claims__notes">{claim.notes}</div>}

        {claim.evidence.length > 0 && (
          <ul className="fee-claims__evidence" aria-label="Evidence">
            {claim.evidence.map((item) => (
              <li key={item.id}>
                {item.kind === 'image' ? (
                  <EvidenceThumb
                    item={item}
                    onOpen={() => onView(pictures, pictures.findIndex((picture) => picture.id === item.id))}
                  />
                ) : (
                  <button
                    type="button"
                    className="fee-claims__file"
                    onClick={() =>
                      void api
                        .download(item.href, item.name, { query: { download: 1 } })
                        .catch((error: unknown) => toast(error instanceof ApiError ? error.message : 'It could not be downloaded.'))
                    }
                  >
                    <FileText size={14} aria-hidden /> <span>{item.name}</span>
                  </button>
                )}
                {mayChange && (
                  <button
                    type="button"
                    className="fee-claims__remove"
                    aria-label={`Remove ${item.name}`}
                    title={item.source === 'thread' ? 'Take it off this claim; it stays in the conversation' : 'Remove'}
                    disabled={remove.isPending}
                    onClick={() => remove.mutate(item)}
                  >
                    <X size={12} aria-hidden />
                  </button>
                )}
              </li>
            ))}
          </ul>
        )}

        {mayChange && (
          <div className="fee-claims__actions">
            {claim.status === 'pending' ? (
              <>
                <button type="button" className="btn btn--sm" onClick={() => onSettle('paid')}>
                  <CircleCheck size={14} aria-hidden /> Mark paid
                </button>
                <button type="button" className="btn btn--sm btn--ghost" onClick={() => onSettle('waived')}>
                  <Ban size={14} aria-hidden /> Waive
                </button>
              </>
            ) : (
              <button type="button" className="btn btn--sm btn--ghost" onClick={() => onSettle('pending')}>
                <RotateCcw size={14} aria-hidden /> Reopen
              </button>
            )}
            <button type="button" className="btn btn--sm btn--ghost" onClick={onEdit} aria-label={`Edit ${claim.description}`}>
              <Pencil size={14} aria-hidden /> Edit
            </button>
            <button
              type="button"
              className="btn btn--sm btn--ghost"
              disabled={!canUpload || upload.isPending}
              title={canUpload ? 'A photo or PDF, up to 10 MB' : 'Files cannot be kept until storage is set up'}
              onClick={() => fileInput.current?.click()}
            >
              <ImagePlus size={14} aria-hidden /> {upload.isPending ? 'Adding…' : 'Add photo'}
            </button>
            <input
              ref={fileInput}
              type="file"
              hidden
              accept="image/jpeg,image/png,image/gif,image/webp,image/heic,image/heif,application/pdf"
              aria-label={`Photo or PDF for ${claim.description}`}
              onChange={(event) => {
                const file = event.target.files?.[0]
                event.target.value = ''
                if (file !== undefined) upload.mutate(file)
              }}
            />
            {offered.length > 0 && (
              <>
                <label className="sr-only" htmlFor={pickId}>
                  Attach a file from the conversation
                </label>
                <select
                  id={pickId}
                  className="fee-claims__pick"
                  value=""
                  disabled={link.isPending}
                  onChange={(event) => {
                    if (event.target.value !== '') link.mutate(event.target.value)
                  }}
                >
                  <option value="">From the conversation…</option>
                  {offered.map((file) => (
                    <option key={file.id} value={file.id}>
                      {file.name}
                    </option>
                  ))}
                </select>
              </>
            )}
          </div>
        )}
      </div>
    </li>
  )
}

function EvidenceThumb({ item, onOpen }: { item: FeeClaimEvidence; onOpen: () => void }) {
  const [ref, inView] = useInView<HTMLButtonElement>()
  const picture = useAttachmentBlob(item.thumbnail_href ?? item.href, inView)

  return (
    <button
      ref={ref}
      type="button"
      className="fee-claims__thumb"
      aria-label={`Open ${item.name}`}
      title={picture.status === 'failed' ? picture.message : item.name}
      onClick={onOpen}
    >
      {picture.status === 'ready' ? (
        <img src={picture.url} alt={item.name} loading="lazy" decoding="async" />
      ) : (
        <span className="fee-claims__thumb-placeholder" aria-hidden />
      )}
    </button>
  )
}

// --- Dialogs ---------------------------------------------------------------

/** A small dialog; Escape closes this one only, not the screen it is opened from. */
function SmallDialog({
  title,
  description,
  onClose,
  children,
}: {
  title: string
  description?: ReactNode
  onClose: () => void
  children: ReactNode
}) {
  const box = useRef<HTMLDivElement>(null)

  useEffect(() => {
    box.current?.querySelector<HTMLElement>('input, select, textarea, button[type="submit"]')?.focus()
  }, [])

  return createPortal(
    <div className="dialog-backdrop" role="presentation" onClick={onClose}>
      <div
        ref={box}
        className="dialog fee-claims__dialog"
        role="dialog"
        aria-modal="true"
        aria-label={title}
        onClick={(event) => event.stopPropagation()}
        onKeyDown={(event) => {
          if (event.key !== 'Escape') return
          event.stopPropagation()
          onClose()
        }}
      >
        <header className="dialog__header row row--between">
          <div>
            <h2>{title}</h2>
            {description !== undefined && <p className="small muted">{description}</p>}
          </div>
          <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close">
            <X size={16} aria-hidden />
          </button>
        </header>
        {children}
      </div>
    </div>,
    document.body,
  )
}

function ClaimDialog({
  reservationId,
  claim,
  kinds,
  currencies,
  isAirbnb,
  resolutionCenter,
  onClose,
  onSaved,
}: {
  reservationId: string
  claim: FeeClaim | null
  kinds: Record<FeeClaimKind, string>
  currencies: string[]
  isAirbnb: boolean
  resolutionCenter: string
  onClose: () => void
  onSaved: () => void
}) {
  const uid = useId()
  const [kind, setKind] = useState<FeeClaimKind>(claim?.kind ?? 'late_checkout')
  const [description, setDescription] = useState(claim?.description ?? '')
  const [amount, setAmount] = useState(claim?.amount.formatted ?? '')
  const [currency, setCurrency] = useState(claim?.amount.currency ?? currencies[0] ?? 'CAD')
  const [notes, setNotes] = useState(claim?.notes ?? '')
  const [problem, setProblem] = useState<string | null>(null)
  const locked = claim !== null && claim.status !== 'pending'

  const save = useMutation({
    mutationFn: (payload: Record<string, unknown>) =>
      claim === null
        ? api.post(`reservations/${reservationId}/fee-claims`, payload)
        : api.patch(`reservations/${reservationId}/fee-claims/${claim.id}`, payload),
    onSuccess: () => {
      onSaved()
      toast(claim === null ? 'Recorded.' : 'Saved.')
      onClose()
    },
  })
  const error = save.error instanceof ApiError ? save.error : null

  function submit() {
    const minor = toMinorUnits(amount, currency)
    if (!locked && minor === null) {
      setProblem('Enter an amount above zero.')
      return
    }
    setProblem(null)
    const payload: Record<string, unknown> = { description, notes: notes.trim() === '' ? null : notes }
    if (!locked) Object.assign(payload, { kind, amount: minor, currency })
    save.mutate(payload)
  }

  return (
    <SmallDialog
      title={claim === null ? 'Add a fee or claim' : 'Edit fee or claim'}
      description="Tracking only: nothing here charges the guest."
      onClose={onClose}
    >
      <form
        className="dialog__body stack"
        onSubmit={(event) => {
          event.preventDefault()
          submit()
        }}
      >
        {error !== null && Object.keys(error.errors).length === 0 && (
          <div className="notice notice--error" role="alert">
            {error.message}
          </div>
        )}

        <div className="field">
          <label className="field__label" htmlFor={`${uid}-kind`}>
            Kind
          </label>
          <select
            id={`${uid}-kind`}
            value={kind}
            disabled={locked}
            onChange={(event) => setKind(event.target.value as FeeClaimKind)}
          >
            {(Object.entries(kinds) as [FeeClaimKind, string][]).map(([value, label]) => (
              <option key={value} value={value}>
                {label}
              </option>
            ))}
          </select>
          <FieldError error={error} name="kind" />
        </div>

        {kind === 'damage' && isAirbnb && (
          <div className="notice small" role="note">
            For an Airbnb booking, the claim itself is filed in{' '}
            <a href={resolutionCenter} target="_blank" rel="noreferrer">
              Airbnb&apos;s Resolution Center
            </a>
            . Record it here to keep track of it.
          </div>
        )}

        <div className="field">
          <label className="field__label" htmlFor={`${uid}-description`}>
            What for
          </label>
          <input
            id={`${uid}-description`}
            value={description}
            required
            maxLength={255}
            placeholder="Checkout at 14:00 instead of 11:00"
            onChange={(event) => setDescription(event.target.value)}
          />
          <FieldError error={error} name="description" />
        </div>

        <div className="fee-claims__money">
          <div className="field">
            <label className="field__label" htmlFor={`${uid}-amount`}>
              Amount
            </label>
            <input
              id={`${uid}-amount`}
              type="number"
              inputMode="decimal"
              min="0"
              step={10 ** -minorDigits(currency)}
              value={amount}
              disabled={locked}
              required={!locked}
              onChange={(event) => setAmount(event.target.value)}
            />
            {problem !== null && (
              <p className="field__error small" role="alert">
                {problem}
              </p>
            )}
            <FieldError error={error} name="amount" />
          </div>
          <div className="field">
            <label className="field__label" htmlFor={`${uid}-currency`}>
              Currency
            </label>
            <select
              id={`${uid}-currency`}
              value={currency}
              disabled={locked}
              onChange={(event) => setCurrency(event.target.value)}
            >
              {(currencies.includes(currency) ? currencies : [currency, ...currencies]).map((code) => (
                <option key={code} value={code}>
                  {code}
                </option>
              ))}
            </select>
            <FieldError error={error} name="currency" />
          </div>
        </div>
        {locked && (
          <p className="small faint">
            It is {claim.status_label.toLowerCase()}, so its kind, amount and currency stay as recorded. Reopen it to
            change them.
          </p>
        )}

        <div className="field">
          <label className="field__label" htmlFor={`${uid}-notes`}>
            Notes
          </label>
          <textarea id={`${uid}-notes`} rows={3} value={notes} onChange={(event) => setNotes(event.target.value)} />
        </div>

        <div className="row row--between">
          <button type="button" className="btn" onClick={onClose}>
            Cancel
          </button>
          <button type="submit" className="btn btn--primary" disabled={save.isPending || description.trim() === ''}>
            {save.isPending ? 'Saving…' : claim === null ? 'Record' : 'Save'}
          </button>
        </div>
      </form>
    </SmallDialog>
  )
}

/** Mark paid, waive with why, or reopen: each confirmed here first. */
function SettleDialog({
  reservationId,
  claim,
  to,
  onClose,
  onSaved,
}: {
  reservationId: string
  claim: FeeClaim
  to: FeeClaimStatus
  onClose: () => void
  onSaved: () => void
}) {
  const uid = useId()
  const [reason, setReason] = useState('')
  const [paidOn, setPaidOn] = useState('')

  const settle = useMutation({
    mutationFn: () =>
      api.post(`reservations/${reservationId}/fee-claims/${claim.id}/status`, {
        status: to,
        confirm: true,
        ...(to === 'waived' ? { waived_reason: reason } : {}),
        ...(to === 'paid' && paidOn !== '' ? { paid_at: paidOn } : {}),
      }),
    onSuccess: () => {
      onSaved()
      toast(to === 'paid' ? 'Marked paid.' : to === 'waived' ? 'Waived.' : 'Reopened.')
      onClose()
    },
  })
  const error = settle.error instanceof ApiError ? settle.error : null
  const money = formatMoney(claim.amount)
  const title = to === 'paid' ? 'Mark as paid?' : to === 'waived' ? 'Waive this?' : 'Reopen this?'

  return (
    <SmallDialog
      title={title}
      description={
        to === 'paid'
          ? `${claim.description}: ${money}. This records that the guest paid it; Habitat takes no payment.`
          : to === 'waived'
            ? `${claim.description}: ${money}. It stays on the booking, marked waived, with why.`
            : `${claim.description}: ${money} goes back to pending.`
      }
      onClose={onClose}
    >
      <form
        className="dialog__body stack"
        onSubmit={(event) => {
          event.preventDefault()
          settle.mutate()
        }}
      >
        {error !== null && (error.fieldError('status') ?? (Object.keys(error.errors).length === 0 ? error.message : null)) && (
          <div className="notice notice--error" role="alert">
            {error.fieldError('status') ?? error.message}
          </div>
        )}

        {to === 'paid' && (
          <div className="field">
            <label className="field__label" htmlFor={`${uid}-paid`}>
              Paid on
            </label>
            <input id={`${uid}-paid`} type="date" value={paidOn} onChange={(event) => setPaidOn(event.target.value)} />
            <p className="field__hint">Leave empty for today.</p>
          </div>
        )}

        {to === 'waived' && (
          <div className="field">
            <label className="field__label" htmlFor={`${uid}-reason`}>
              Why it is waived
            </label>
            <textarea
              id={`${uid}-reason`}
              rows={2}
              required
              maxLength={500}
              value={reason}
              onChange={(event) => setReason(event.target.value)}
            />
            <FieldError error={error} name="waived_reason" />
          </div>
        )}

        <div className="row row--between">
          <button type="button" className="btn" onClick={onClose}>
            Cancel
          </button>
          <button
            type="submit"
            className="btn btn--primary"
            disabled={settle.isPending || (to === 'waived' && reason.trim() === '')}
          >
            {settle.isPending ? 'Saving…' : to === 'paid' ? 'Mark paid' : to === 'waived' ? 'Waive' : 'Reopen'}
          </button>
        </div>
      </form>
    </SmallDialog>
  )
}

function FieldError({ error, name }: { error: ApiError | null; name: string }) {
  const message = error?.fieldError(name)
  if (message == null) return null
  return (
    <p className="field__error small" role="alert">
      {message}
    </p>
  )
}

// --- On the reservations screen ---------------------------------------------

/** The name a booking is called by in a button's label. */
function who(reservation: Reservation): string {
  return reservation.guest?.display_name ?? reservation.confirmation_code
}

/**
 * "Fees & claims" beside a booking on the reservations screen: a button that
 * opens the booking's tracker.
 */
export function FeesAndClaimsButton({ reservation }: { reservation: Reservation }) {
  const [open, setOpen] = useState(false)
  const button = useRef<HTMLButtonElement>(null)

  function close() {
    setOpen(false)
    button.current?.focus()
  }

  return (
    <>
      <button
        ref={button}
        type="button"
        className="btn btn--ghost btn--sm"
        aria-label={`Fees and claims for ${who(reservation)}`}
        onClick={() => setOpen(true)}
      >
        Fees &amp; claims
      </button>
      {open &&
        createPortal(
          <div className="dialog-backdrop" role="presentation" onClick={close}>
            <div
              className="dialog fee-claims__sheet"
              role="dialog"
              aria-modal="true"
              aria-label={`Fees and claims for ${who(reservation)}`}
              onClick={(event) => event.stopPropagation()}
              onKeyDown={(event) => {
                if (event.key === 'Escape') close()
              }}
            >
              <header className="dialog__header row row--between">
                <div>
                  <h2>{who(reservation)}</h2>
                  <p className="small muted mono">{reservation.display_reference ?? reservation.confirmation_code}</p>
                </div>
                <button type="button" className="btn btn--ghost btn--sm" onClick={close} aria-label="Close" autoFocus>
                  <X size={16} aria-hidden />
                </button>
              </header>
              <div className="dialog__body">
                <ReservationCharges reservationId={reservation.id} />
              </div>
            </div>
          </div>,
          document.body,
        )}
    </>
  )
}
