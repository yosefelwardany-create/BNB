import type { ReactNode } from 'react'
import { useMutation } from '@tanstack/react-query'
import { Copy, PanelRight } from 'lucide-react'
import { ApiError } from '@/api/client'
import type { ThreadTranslation } from '@/api/types'
import { setChatTranslation, type CancellationStanding, type ConversationStay, type StayReservation } from '@/api/inboxTools'
import { copyText } from '@/lib/clipboard'
import { formatClock, formatDay, formatMoment, zoneLabel } from '@/lib/datetime'
import { formatMoney } from '@/lib/format'
import { toast } from '@/lib/toast'
import { NewBadge } from '@/components/NewBadge'
import { Chip } from '@/components/Chip'
import { channelChipColour } from './topics'

/**
 * The booking in one line at the foot of the thread's header: its status,
 * the dates, the nights, the refund standing and which clock the times are
 * on, beside "Translate this chat".
 *
 * It never opens downwards. A panel that unfolded here pushed the
 * conversation down until only a few lines of it were left (round 9), so the
 * details — check-in and check-out times, the party, when it was booked, the
 * channel reference to copy, the channel, the status and the cancellation
 * standing — live in the guest sidebar, and pressing the line opens it. On a
 * narrow screen the sidebar is a drawer over the conversation; on a wide one
 * a column beside it. Either way the conversation keeps its height.
 *
 * In the inbox the line is the header's own (round 10): the thread passes
 * what its header shows — the essentials and the details this person chose
 * to always see — as `summary`, so the booking is said once, not twice, and
 * the word "Reservation" is left to screen readers.
 */
export function ReservationPanel({
  conversationId,
  stay,
  loading,
  translation,
  onOpenDetails,
  onTranslationChanged,
  summary: line,
  hasBooking = false,
}: {
  conversationId: string
  stay: ConversationStay | undefined
  loading: boolean
  translation: ThreadTranslation | null
  /** Opens the guest sidebar, where the booking's details are. */
  onOpenDetails: () => void
  onTranslationChanged: () => void
  /** What the line says, in place of its own summary. */
  summary?: ReactNode
  /** The thread has a booking, even before the stay has arrived. */
  hasBooking?: boolean
}) {
  const reservation = stay?.reservation ?? null
  const own = line === undefined

  return (
    <section className="reservation-panel" aria-label="Reservation">
      <div className="reservation-panel__bar">
        {reservation !== null || (!own && hasBooking) ? (
          <button
            type="button"
            className={own ? 'reservation-panel__toggle' : 'reservation-panel__toggle reservation-panel__toggle--line'}
            aria-controls="guest-sidebar"
            aria-haspopup="dialog"
            title="Show the booking’s details beside the conversation"
            onClick={onOpenDetails}
          >
            <span className={own ? 'strong' : 'sr-only'}>Reservation</span>
            <span className="small faint truncate">
              {own && reservation !== null ? summary(reservation, stay?.cancellation ?? null) : line}
            </span>
            <PanelRight size={14} aria-hidden className="reservation-panel__open" />
          </button>
        ) : (
          <span className="small faint reservation-panel__none truncate">
            {!own ? line : loading ? 'Loading the booking…' : 'No booking on this conversation'}
          </span>
        )}
        <ChatTranslationSwitch conversationId={conversationId} translation={translation} onChanged={onTranslationChanged} />
      </div>
    </section>
  )
}

function summary(reservation: StayReservation, cancellation: CancellationStanding | null): string {
  const zone = reservation.timezone
  const parts = [
    reservation.status_label,
    `${formatDay(reservation.check_in.date)} → ${formatDay(reservation.check_out.date)}`,
    `${reservation.nights} ${reservation.nights === 1 ? 'night' : 'nights'}`,
  ]

  if (cancellation?.status === 'known') {
    parts.push(
      cancellation.stage === 'full'
        ? 'Full refund now'
        : cancellation.stage === 'partial'
          ? `Partial refund now${cancellation.refund_percent !== null ? ` (${cancellation.refund_percent}%)` : ''}`
          : 'No refund of the nights now',
    )
  }

  return `${parts.join(' · ')} · Times in ${zoneLabel(zone)}`
}

/**
 * Every detail of the booking: check-in and check-out on the property's
 * clock, nights, the party, when it was booked, the channel's reference (with
 * a copy button), the channel and the status.
 *
 * The guest sidebar draws it in two groups (round 10): `stay` (the dates,
 * nights and party) and `booking` (status, channel, code and when it was
 * booked, the channel as its coloured chip), each with short labels, and adds
 * its own rows to the second through `children`. A row with nothing to say
 * is left out there rather than drawn as a dash.
 */
export function ReservationDetails({
  reservation,
  className = 'reservation-panel__grid',
  part = 'all',
  children,
}: {
  reservation: StayReservation
  className?: string
  part?: 'all' | 'stay' | 'booking'
  /** More rows, after the booking's own. */
  children?: ReactNode
}) {
  const zone = reservation.timezone
  const guests = reservation.guests
  const party = [
    guests.adults !== null ? `${guests.adults} ${guests.adults === 1 ? 'adult' : 'adults'}` : null,
    guests.children ? `${guests.children} ${guests.children === 1 ? 'child' : 'children'}` : null,
    guests.infants ? `${guests.infants} ${guests.infants === 1 ? 'infant' : 'infants'}` : null,
    guests.pets ? `${guests.pets} ${guests.pets === 1 ? 'pet' : 'pets'}` : null,
  ]
    .filter(Boolean)
    .join(', ')

  const grouped = part !== 'all'
  const code = reservation.confirmation_code
  const copy = code !== null && (
    <button
      type="button"
      className="btn btn--ghost btn--sm"
      aria-label={`Copy ${reservation.reference_label.toLowerCase()}`}
      title="Copy"
      onClick={() => {
        void copyText(code).then((copied) =>
          copied ? toast('Copied', { body: code }) : toast('Could not copy', { body: 'Select the code and copy it by hand.', tone: 'error' }),
        )
      }}
    >
      <Copy size={13} aria-hidden />
    </button>
  )

  const stay: Row[] = [
    { label: 'Check-in', value: `${formatDay(reservation.check_in.date)} · ${formatClock(reservation.check_in.at, { timeZone: zone })}` },
    { label: 'Check-out', value: `${formatDay(reservation.check_out.date)} · ${formatClock(reservation.check_out.at, { timeZone: zone })}` },
    { label: 'Nights', value: reservation.nights },
    { label: 'Guests', value: party !== '' ? party : (guests.total ?? '—') },
  ]
  const booked: Row = {
    label: 'Booked',
    value: reservation.booked_at !== null ? formatMoment(reservation.booked_at, { timeZone: zone }) : '—',
  }
  const reference: Row = {
    // Grouped, the label is short; the channel's own name for it is on hover.
    label: grouped ? 'Code' : reservation.reference_label,
    title: grouped ? reservation.reference_label : undefined,
    value: (
      <>
        <span className="mono">{code ?? '—'}</span>
        {copy}
      </>
    ),
    className: 'row reservation-panel__code',
  }
  const booking: Row[] = grouped
    ? [
        { label: 'Status', value: reservation.status_label },
        ...(reservation.channel_label !== ''
          ? [{ label: 'Channel', value: <Chip label={reservation.channel_label} colour={channelChipColour(reservation.channel)} /> }]
          : []),
        ...(code !== null ? [reference] : []),
        ...(reservation.booked_at !== null ? [booked] : []),
      ]
    : [
        booked,
        reference,
        { label: 'Channel', value: reservation.channel_label },
        { label: 'Status', value: reservation.status_label },
      ]
  const rows = part === 'stay' ? stay : part === 'booking' ? booking : [...stay, ...booking]

  return (
    <dl className={className}>
      {rows.map((row) => (
        <div key={row.label}>
          <dt title={row.title}>{row.label}</dt>
          <dd className={row.className}>{row.value}</dd>
        </div>
      ))}
      {part !== 'stay' && children}
    </dl>
  )
}

interface Row {
  label: string
  value: ReactNode
  title?: string
  className?: string
}

/**
 * Where the booking stands against its policy now: the policy, whether a
 * free or partial refund still applies, what the guest would get back if
 * they cancelled now and under which tier, and when that next changes. An
 * Airbnb policy is worked out from Airbnb's published rules and labelled an
 * estimate; with no policy known, it says so and shows nothing made up.
 */
export function CancellationDetails({
  standing,
  compact = false,
}: {
  standing: CancellationStanding
  /**
   * The guest sidebar's version (round 10): the policy, the refund now and
   * when it next changes as labelled rows, and the rest of what is known
   * folded under "Policy details", so nothing is lost and little is read.
   */
  compact?: boolean
}) {
  const zone = standing.timezone

  if (compact) return <CompactCancellation standing={standing} />

  return (
    <div className="reservation-panel__cancellation">
      <div className="row wrap">
        <span className="strong">Cancellation</span>
        {standing.policy?.name != null && <span>{standing.policy.name}</span>}
        {standing.estimate_note !== null && <span className="chip chip--amber">{standing.estimate_note}</span>}
      </div>

      {standing.status === 'known' ? (
        <>
          <p className="small">
            <span className={`reservation-panel__stage reservation-panel__stage--${standing.stage ?? 'none'}`}>
              {standing.stage === 'full'
                ? 'A full refund applies now.'
                : standing.stage === 'partial'
                  ? 'A partial refund applies now.'
                  : 'No refund of the nights applies now.'}
            </span>{' '}
            {standing.refund !== null && (
              <>
                If the guest cancelled now: <strong>{formatMoney(standing.refund)}</strong>
                {standing.refund_percent !== null && ` (${standing.refund_percent}% of ${formatMoney(standing.base)})`}.
              </>
            )}
          </p>
          {standing.tier !== null && <p className="small muted">{standing.tier.label}.</p>}
          {standing.next_change !== null && (
            <p className="small faint">
              Changes {formatMoment(standing.next_change.at, { timeZone: zone })}
              {standing.next_change.refund !== null
                ? ` to ${formatMoney(standing.next_change.refund)}${standing.next_change.refund_percent !== null ? ` (${standing.next_change.refund_percent}%)` : ''}`
                : ''}
              .
            </p>
          )}
          {standing.message !== null && <p className="small faint">{standing.message}</p>}
          {standing.paid_note !== null && <p className="small faint">{standing.paid_note}</p>}
          {standing.policy?.source_label != null && <p className="small faint">{standing.policy.source_label}.</p>}
        </>
      ) : (
        <p className="small muted">{standing.message}</p>
      )}
    </div>
  )
}

function CompactCancellation({ standing }: { standing: CancellationStanding }) {
  const zone = standing.timezone
  const known = standing.status === 'known'
  const notes = [
    standing.tier !== null ? `${standing.tier.label}.` : null,
    standing.message,
    standing.paid_note,
    standing.estimate_note !== null ? `${standing.estimate_note}.` : null,
    standing.policy?.source_label != null ? `${standing.policy.source_label}.` : null,
  ].filter((note): note is string => note !== null && note !== '')
  const percent = (value: number | null) => (value !== null ? ` (${value}%)` : '')

  return (
    <div className="cancellation-compact">
      <dl className="guest-sidebar__facts">
        <div>
          <dt>Policy</dt>
          <dd>
            {standing.policy?.name ?? (known ? 'Unnamed' : 'Not known')}
            {standing.estimate && (
              <span className="chip chip--amber cancellation-compact__estimate" title={standing.estimate_note ?? undefined}>
                Estimate
              </span>
            )}
          </dd>
        </div>
        {known && (
          <div>
            <dt>Refund now</dt>
            <dd className={`reservation-panel__stage reservation-panel__stage--${standing.stage ?? 'none'}`}>
              {standing.stage === 'full' ? 'Full' : standing.stage === 'partial' ? 'Partial' : 'None'}
              {standing.refund !== null && ` · ${formatMoney(standing.refund)}${percent(standing.refund_percent)}`}
            </dd>
          </div>
        )}
        {known && standing.next_change !== null && (
          <div>
            <dt>Changes</dt>
            <dd>
              {formatMoment(standing.next_change.at, { timeZone: zone })}
              {standing.next_change.refund !== null &&
                ` → ${formatMoney(standing.next_change.refund)}${percent(standing.next_change.refund_percent)}`}
            </dd>
          </div>
        )}
      </dl>
      {!known && standing.message !== null && <p className="small faint cancellation-compact__line">{standing.message}</p>}
      {known && notes.length > 0 && (
        <details className="cancellation-compact__more">
          <summary className="small">Policy details</summary>
          {notes.map((note) => (
            <p key={note} className="small faint">
              {note}
            </p>
          ))}
        </details>
      )}
    </div>
  )
}

/**
 * "Translate this chat": this conversation's guest messages in the account's
 * language, or as written, whatever the account does. Changes how the
 * thread reads for everyone who reads it, and queues its translation; it
 * never sends anything.
 */
export function ChatTranslationSwitch({
  conversationId,
  translation,
  onChanged,
}: {
  conversationId: string
  translation: ThreadTranslation | null
  onChanged: () => void
}) {
  const enabled = translation?.enabled ?? translation?.target_language != null
  const modelAvailable = translation?.model_available ?? translation?.available ?? false
  const change = useMutation({
    mutationFn: (on: boolean) => setChatTranslation(conversationId, on),
    onSuccess: (response) => {
      toast(response.message)
      onChanged()
    },
  })

  if (translation === null) return null

  const hint = !modelAvailable
    ? (translation.model_reason ?? translation.reason ?? 'No language model is configured, so messages are shown as written.')
    : translation.chat_mode === 'on'
      ? 'On for this chat; the account does not translate.'
      : translation.chat_mode === 'off'
        ? 'Off for this chat; the account translates others.'
        : null

  return (
    <div className="reservation-panel__translate">
      <label className="row small" title={hint ?? undefined}>
        <input
          type="checkbox"
          role="switch"
          className="switch switch--sm"
          checked={change.isPending ? (change.variables ?? enabled) : enabled}
          disabled={change.isPending || (!modelAvailable && !enabled)}
          onChange={(event) => change.mutate(event.target.checked)}
        />
        Translate this chat
        <NewBadge feature="inbox-reservation-panel" />
      </label>
      {change.error !== null && (
        <span className="small reservation-panel__error" role="alert">
          {change.error instanceof ApiError ? change.error.message : 'It could not be changed.'}
        </span>
      )}
    </div>
  )
}
