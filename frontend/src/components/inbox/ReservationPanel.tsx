import { useCallback, useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { ChevronDown, ChevronRight, Copy } from 'lucide-react'
import { ApiError } from '@/api/client'
import type { ThreadTranslation } from '@/api/types'
import { setChatTranslation, type CancellationStanding, type ConversationStay, type StayReservation } from '@/api/inboxTools'
import { copyText } from '@/lib/clipboard'
import { formatClock, formatDay, formatMoment, zoneLabel } from '@/lib/datetime'
import { formatMoney } from '@/lib/format'
import { toast } from '@/lib/toast'
import { NewBadge } from '@/components/NewBadge'

/**
 * The booking beside the thread, compact and foldable: when the guest
 * arrives and leaves on the property's clock (and which clock that is), the
 * nights and the party, when it was booked, its confirmation code to copy,
 * the channel and its status, and where it stands against its cancellation
 * policy right now. Its bar also holds "Translate this chat".
 *
 * Folded or open is remembered per person in this browser (folded to begin
 * with on a phone). It is the last line of the thread's header, above the
 * conversation, and never scrolls on its own: the conversation stays the
 * one part of the thread that does.
 */
export function ReservationPanel({
  conversationId,
  stay,
  loading,
  translation,
  userId,
  onTranslationChanged,
}: {
  conversationId: string
  stay: ConversationStay | undefined
  loading: boolean
  translation: ThreadTranslation | null
  userId: string | undefined
  onTranslationChanged: () => void
}) {
  const [open, setOpen] = usePanelOpen(userId)
  const reservation = stay?.reservation ?? null

  return (
    <section className="reservation-panel" aria-label="Reservation">
      <div className="reservation-panel__bar">
        {reservation !== null ? (
          <button
            type="button"
            className="reservation-panel__toggle"
            aria-expanded={open}
            aria-controls={`reservation-panel-${conversationId}`}
            onClick={() => setOpen(!open)}
          >
            {open ? <ChevronDown size={14} aria-hidden /> : <ChevronRight size={14} aria-hidden />}
            <span className="strong">Reservation</span>
            <span className="small faint truncate">{summary(reservation, stay?.cancellation ?? null)}</span>
          </button>
        ) : (
          <span className="small faint reservation-panel__none">{loading ? 'Loading the booking…' : 'No booking on this conversation'}</span>
        )}
        <ChatTranslationSwitch conversationId={conversationId} translation={translation} onChanged={onTranslationChanged} />
      </div>

      {reservation !== null && open && (
        <div className="reservation-panel__body" id={`reservation-panel-${conversationId}`}>
          <ReservationDetails reservation={reservation} />
          {stay?.cancellation != null && <CancellationDetails standing={stay.cancellation} />}
        </div>
      )}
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

function ReservationDetails({ reservation }: { reservation: StayReservation }) {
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

  return (
    <dl className="reservation-panel__grid">
      <div>
        <dt>Check-in</dt>
        <dd>
          {formatDay(reservation.check_in.date)} · {formatClock(reservation.check_in.at, { timeZone: zone })}
        </dd>
      </div>
      <div>
        <dt>Check-out</dt>
        <dd>
          {formatDay(reservation.check_out.date)} · {formatClock(reservation.check_out.at, { timeZone: zone })}
        </dd>
      </div>
      <div>
        <dt>Nights</dt>
        <dd>{reservation.nights}</dd>
      </div>
      <div>
        <dt>Guests</dt>
        <dd>{party !== '' ? party : guests.total ?? '—'}</dd>
      </div>
      <div>
        <dt>Booked</dt>
        <dd>{reservation.booked_at !== null ? formatMoment(reservation.booked_at, { timeZone: zone }) : '—'}</dd>
      </div>
      <div>
        <dt>{reservation.reference_label}</dt>
        <dd className="row reservation-panel__code">
          <span className="mono">{reservation.confirmation_code ?? '—'}</span>
          {reservation.confirmation_code !== null && (
            <button
              type="button"
              className="btn btn--ghost btn--sm"
              aria-label={`Copy ${reservation.reference_label.toLowerCase()}`}
              title="Copy"
              onClick={() => {
                const code = reservation.confirmation_code ?? ''
                void copyText(code).then((copied) =>
                  copied ? toast('Copied', { body: code }) : toast('Could not copy', { body: 'Select the code and copy it by hand.', tone: 'error' }),
                )
              }}
            >
              <Copy size={13} aria-hidden />
            </button>
          )}
        </dd>
      </div>
      <div>
        <dt>Channel</dt>
        <dd>{reservation.channel_label}</dd>
      </div>
      <div>
        <dt>Status</dt>
        <dd>{reservation.status_label}</dd>
      </div>
    </dl>
  )
}

/**
 * Where the booking stands against its policy now: the policy, whether a
 * free or partial refund still applies, what the guest would get back if
 * they cancelled now and under which tier, and when that next changes. An
 * Airbnb policy is worked out from Airbnb's published rules and labelled an
 * estimate; with no policy known, it says so and shows nothing made up.
 */
export function CancellationDetails({ standing }: { standing: CancellationStanding }) {
  const zone = standing.timezone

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

const PANEL_KEY = 'habitat.inbox.reservation-panel'

/**
 * Open or folded, remembered per person in this browser. Open to begin with,
 * except on a phone, where the conversation needs the room.
 */
function usePanelOpen(userId: string | undefined): [boolean, (open: boolean) => void] {
  const key = `${PANEL_KEY}:${userId ?? 'signed-out'}`
  const [stored, setStored] = useState<{ key: string; open: boolean }>(() => ({ key, open: readOpen(key) }))
  const open = stored.key === key ? stored.open : readOpen(key)

  const choose = useCallback(
    (next: boolean) => {
      try {
        localStorage.setItem(key, next ? 'open' : 'folded')
      } catch {
        // Private mode: the choice lasts as long as the page does.
      }
      setStored({ key, open: next })
    },
    [key],
  )

  return [open, choose]
}

function readOpen(key: string): boolean {
  let stored: string | null = null
  try {
    stored = localStorage.getItem(key)
  } catch {
    // Private mode: nothing remembered.
  }
  if (stored !== null) return stored !== 'folded'

  // Folded to begin with on a phone and on a laptop-height screen, where the
  // open details would take the room the conversation needs; the one line
  // still says the status, the dates, the nights and the refund standing.
  if (typeof window.matchMedia !== 'function') return true

  return !window.matchMedia('(max-width: 640px)').matches && !window.matchMedia('(max-height: 999px)').matches
}
