import { useEffect, useId, useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { CalendarClock, KeyRound, PanelRight, StickyNote, X } from 'lucide-react'
import type { ReactNode } from 'react'
import { ApiError } from '@/api/client'
import { NewBadge } from '@/components/NewBadge'
import { guestContextQuery, saveGuestNotes, type ArrivalStatus, type GuestContext } from '@/api/guestContext'
import type { ThreadTranslation } from '@/api/types'
import type { ConversationStay, StayReservation } from '@/api/inboxTools'
import { CancellationDetails, ChatTranslationSwitch, ReservationDetails } from '@/components/inbox/ReservationPanel'
import { formatMoment, zoneLabel } from '@/lib/datetime'
import { formatMoney } from '@/lib/format'
import { stayText } from '@/lib/adjustment'
import { toast } from '@/lib/toast'
import { GUEST_DETAILS_TOGGLE_ID, type GuestSidebarState } from './guestSidebarState'
import { StayOffers } from './StayUpsell'
import { placeName } from './inboxDisplay'

/**
 * The guest beside the conversation: who they are and the team's notes on
 * them, the room and the dates on the property's clock, the nights, what
 * the booking is worth and pays out, a change request waiting, and where
 * the arrival details stand (never the code itself).
 *
 * Since round 9 it is also where the booking's full details are: check-in
 * and check-out times, the party, when it was booked, the channel reference
 * with a copy button, the channel, the status and where the booking stands
 * against its cancellation policy. The thread's header keeps only one line
 * for the booking, which opens this.
 *
 * Since round 10 it reads as a card of labelled groups, each a heading and
 * short label and value rows, in the order somebody looks for them: a change
 * request waiting (to act on), the Stay (room, dates, nights, party), the
 * Booking (status, channel, code, when, what it is worth and pays out), the
 * Cancellation (policy, refund now, when that changes; the fine print folded
 * under "Policy details"), the Arrival details, the Guest (language, country,
 * how to reach them), offers for the stay and the team's notes.
 *
 * On a wide screen (1200px and up) it is a column on the right of the
 * thread: it takes width, never height, so the conversation keeps its full
 * height. Narrower, it opens over the conversation as a drawer, closed with
 * Escape or its close button, and gives the focus back to the toggle.
 *
 * Open or closed is remembered per person in this browser for the wide
 * column (open to begin with from 1440px, closed below). The drawer opens
 * only when asked, so a narrow screen always starts on the conversation.
 */

/** The header's "Guest details" button. */
export function GuestDetailsToggle({ open, onToggle }: { open: boolean; onToggle: () => void }) {
  return (
    <button
      id={GUEST_DETAILS_TOGGLE_ID}
      type="button"
      className={open ? 'btn btn--sm guest-sidebar-toggle' : 'btn btn--ghost btn--sm guest-sidebar-toggle'}
      aria-pressed={open}
      aria-controls={open ? 'guest-sidebar' : undefined}
      aria-label="Guest details"
      title="Guest details"
      onClick={onToggle}
    >
      <PanelRight size={14} aria-hidden />
    </button>
  )
}

export function GuestSidebar({
  conversationId,
  state,
  stay,
  translation,
  onTranslationChanged,
  onReviewChange,
  offerLanguage,
  onInsert,
  contact = null,
}: {
  conversationId: string
  state: GuestSidebarState
  /** The booking's details and cancellation standing (the thread's stay query). */
  stay?: ConversationStay | undefined
  translation: ThreadTranslation | null
  onTranslationChanged: () => void
  /** Brings the change request's card into view. */
  onReviewChange: () => void
  /** The language an offer for the stay is written in. */
  offerLanguage: string
  /** Puts an offer in the reply; null for someone who cannot write to the guest. */
  onInsert: ((text: string) => void) | null
  /** How to reach the guest, as the thread has them; null when it has none. */
  contact?: { email: string | null; phone: string | null } | null
}) {
  const context = useQuery(guestContextQuery(conversationId))
  const data = context.data?.data.conversation_id === conversationId ? context.data.data : undefined
  const closeButton = useRef<HTMLButtonElement>(null)
  const { overlay, close } = state

  // Over the conversation: the focus goes to it, and Escape closes it.
  useEffect(() => {
    if (!overlay) return
    closeButton.current?.focus()
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        event.stopPropagation()
        close()
      }
    }
    document.addEventListener('keydown', onKey)
    return () => document.removeEventListener('keydown', onKey)
  }, [overlay, close])

  return (
    <aside
      id="guest-sidebar"
      className={overlay ? 'guest-sidebar guest-sidebar--overlay' : 'guest-sidebar'}
      aria-label="Guest details"
      role={overlay ? 'dialog' : 'complementary'}
    >
      <div className="guest-sidebar__head">
        <span className="guest-sidebar__avatar" aria-hidden>
          {data?.guest?.initials ?? '·'}
        </span>
        <div className="guest-sidebar__who">
          <div className="strong truncate">{data?.guest?.name ?? (context.isLoading ? 'Loading…' : 'Guest')}</div>
          <NewBadge feature="guest-sidebar" />
        </div>
        <button
          ref={closeButton}
          type="button"
          className="btn btn--ghost btn--sm guest-sidebar__close"
          aria-label="Close guest details"
          title="Close guest details"
          onClick={close}
        >
          <X size={14} aria-hidden />
        </button>
      </div>

      {context.isError && (
        <p className="small faint guest-sidebar__section">The guest's details could not be loaded.</p>
      )}

      {data !== undefined && (
        <>
          <ChangeSection data={data} onReview={onReviewChange} />
          <StaySection data={data} stay={stay} />
          <BookingSection data={data} stay={stay} />
          {stay?.cancellation != null && (
            <Group label="Cancellation">
              <CancellationDetails standing={stay.cancellation} compact />
            </Group>
          )}
          {data.arrival !== null && <ArrivalSection arrival={data.arrival} zone={data.stay?.timezone ?? null} />}
          <GuestSection data={data} contact={contact} />
          {data.stay !== null && <StayOffers conversationId={conversationId} language={offerLanguage} onInsert={onInsert} />}
          <NotesSection data={data} conversationId={conversationId} />
        </>
      )}

      <div className="guest-sidebar__section guest-sidebar__translate">
        <ChatTranslationSwitch conversationId={conversationId} translation={translation} onChanged={onTranslationChanged} />
      </div>
    </aside>
  )
}

/** One labelled group: a short heading, then its rows. */
function Group({ label, children }: { label: string; children: ReactNode }) {
  return (
    <section className="guest-sidebar__section" aria-label={label}>
      <h3 className="guest-sidebar__heading">{label}</h3>
      {children}
    </section>
  )
}

/**
 * The booking as the stay query has it, or, until that arrives, as the guest
 * details have it (without when it was booked).
 */
function reservationOf(data: GuestContext, details: ConversationStay | undefined): StayReservation | null {
  if (details?.reservation != null) return details.reservation
  const stay = data.stay
  if (stay === null) return null

  return {
    id: stay.reservation_id,
    status: stay.status,
    status_label: stay.status_label,
    is_enquiry: false,
    channel: stay.channel ?? '',
    channel_label: stay.channel_label ?? '',
    confirmation_code: stay.confirmation_code,
    reference_label: 'Confirmation code',
    internal_code: stay.internal_code,
    timezone: stay.timezone,
    check_in: stay.check_in,
    check_out: stay.check_out,
    nights: stay.nights,
    guests: stay.guests,
    booked_at: null,
  }
}

function StaySection({ data, stay: details }: { data: GuestContext; stay: ConversationStay | undefined }) {
  const stay = data.stay
  const reservation = reservationOf(data, details)
  if (stay === null || reservation === null) {
    return <p className="small faint guest-sidebar__section">No booking on this conversation.</p>
  }

  const room = stay.listing !== null && stay.listing.name !== stay.property?.name ? stay.listing.name : null

  return (
    <Group label="Stay">
      {(stay.property !== null || room !== null || stay.unit !== null) && (
        <dl className="guest-sidebar__facts">
          {stay.property !== null && (
            <div>
              <dt>Property</dt>
              <dd>{stay.property.name}</dd>
            </div>
          )}
          {room !== null && (
            <div>
              <dt>Room</dt>
              <dd>{room}</dd>
            </div>
          )}
          {stay.unit !== null && (
            <div>
              <dt>Unit</dt>
              <dd>{stay.unit.name}</dd>
            </div>
          )}
        </dl>
      )}
      <ReservationDetails reservation={reservation} part="stay" className="guest-sidebar__facts guest-sidebar__reservation" />
      <p className="small faint guest-sidebar__zone">Times in {zoneLabel(stay.timezone)}</p>
    </Group>
  )
}

/** Status, channel, code and when it was booked, then the money. */
function BookingSection({ data, stay: details }: { data: GuestContext; stay: ConversationStay | undefined }) {
  const reservation = reservationOf(data, details)
  if (reservation === null) return null
  const money = data.money

  return (
    <Group label="Booking">
      <ReservationDetails reservation={reservation} part="booking" className="guest-sidebar__facts guest-sidebar__reservation">
        {money !== null && money.total !== null && (
          <div className="guest-sidebar__money">
            <dt>Total</dt>
            <dd>{formatMoney(money.total)}</dd>
          </div>
        )}
        {money !== null && (money.total !== null || money.payout !== null) && (
          <div>
            <dt>Payout</dt>
            <dd title={money.payout_basis ?? undefined}>{money.payout === null ? 'Not known yet' : formatMoney(money.payout)}</dd>
          </div>
        )}
        {money !== null && money.balance_due !== null && (
          <div>
            <dt>Balance due</dt>
            <dd className="guest-sidebar__due">{formatMoney(money.balance_due)}</dd>
          </div>
        )}
      </ReservationDetails>
    </Group>
  )
}

/** Language, country and how to reach them: only the rows there is something for. */
function GuestSection({
  data,
  contact,
}: {
  data: GuestContext
  contact: { email: string | null; phone: string | null } | null
}) {
  const guest = data.guest
  const language = placeName(guest?.language, 'language')
  const country = placeName(guest?.country_code, 'region')
  const email = contact?.email ?? null
  const phone = contact?.phone ?? null
  if (language === null && country === null && email === null && phone === null) return null

  return (
    <Group label="Guest">
      <dl className="guest-sidebar__facts">
        {language !== null && (
          <div>
            <dt>Language</dt>
            <dd>{language}</dd>
          </div>
        )}
        {country !== null && (
          <div>
            <dt>Country</dt>
            <dd>{country}</dd>
          </div>
        )}
        {email !== null && (
          <div>
            <dt>Email</dt>
            <dd>
              <a href={`mailto:${email}`}>{email}</a>
            </dd>
          </div>
        )}
        {phone !== null && (
          <div>
            <dt>Phone</dt>
            <dd>
              <a href={`tel:${phone.replace(/\s+/g, '')}`}>{phone}</a>
            </dd>
          </div>
        )}
      </dl>
    </Group>
  )
}

function ChangeSection({ data, onReview }: { data: GuestContext; onReview: () => void }) {
  const changes = data.change_requests
  if (changes === null || changes.pending === 0) return null
  const latest = changes.latest

  return (
    <section className="guest-sidebar__section guest-sidebar__change" aria-label="Change requests">
      <div className="row row--between">
        <span className="strong">
          <CalendarClock size={14} aria-hidden /> {changes.pending === 1 ? '1 change request' : `${changes.pending} change requests`}
        </span>
        <button type="button" className="btn btn--sm" onClick={onReview}>
          Review
        </button>
      </div>
      {latest !== null && <div className="small faint guest-sidebar__line">Asks for {stayText(latest.requested)}</div>}
    </section>
  )
}

/** "Code sent Mon 15 Dec 14:02", "Not sent yet — arrives today", "Withheld: balance unpaid". */
function arrivalLine(arrival: ArrivalStatus, zone: string | null): string {
  const at = arrival.at === null ? '' : formatMoment(arrival.at, { timeZone: zone })
  const days = arrival.arrives_in_days

  switch (arrival.state) {
    case 'sent':
      return `Code sent ${at}`
    case 'scheduled':
      return `Scheduled to send ${at}`
    case 'withheld':
      return arrival.withheld === 'balance_unpaid'
        ? 'Withheld: balance unpaid'
        : arrival.withheld === 'payment_unverified'
          ? 'Withheld: payment not verified'
          : 'Withheld: booking not confirmed'
    case 'no_code':
      return 'No code on file'
    case 'not_sent':
      if (days === null || days < 0) return 'Not sent yet'
      if (days === 0) return 'Not sent yet — arrives today'
      if (days === 1) return 'Not sent yet — arrives tomorrow'
      return `Not sent yet — arrives in ${days} days`
    case 'ended':
      return 'Stay has ended'
    default:
      return 'No booking'
  }
}

function ArrivalSection({ arrival, zone }: { arrival: ArrivalStatus; zone: string | null }) {
  const tone =
    arrival.state === 'sent' ? 'ok' : arrival.state === 'withheld' || (arrival.state === 'not_sent' && arrival.arrives_in_days === 0) ? 'warn' : 'plain'

  return (
    <Group label="Arrival details">
      <div className={`guest-sidebar__arrival guest-sidebar__arrival--${tone}`} title={arrival.rule}>
        <KeyRound size={14} aria-hidden /> <span>{arrivalLine(arrival, zone)}</span>
      </div>
      {arrival.state === 'withheld' && arrival.reasons.length > 0 && (
        <div className="small faint guest-sidebar__line">{arrival.reasons.join(' ')}</div>
      )}
    </Group>
  )
}

function NotesSection({ data, conversationId }: { data: GuestContext; conversationId: string }) {
  const guest = data.guest
  if (guest === null) return null

  return (
    <section className="guest-sidebar__section" aria-label="Internal notes">
      <h3 className="guest-sidebar__heading">
        <StickyNote size={12} aria-hidden /> Internal notes
      </h3>
      {!data.can.view_guest ? (
        <p className="small faint">Notes are shown to people who may see guests.</p>
      ) : data.can.edit_notes ? (
        <NotesEditor key={guest.id} guestId={guest.id} notes={guest.notes ?? ''} conversationId={conversationId} />
      ) : (
        <>
          <p className="small guest-sidebar__notes">{guest.notes ?? 'No notes yet.'}</p>
          <Link to="/guests" className="small">
            Open guests
          </Link>
        </>
      )}
    </section>
  )
}

function NotesEditor({ guestId, notes, conversationId }: { guestId: string; notes: string; conversationId: string }) {
  const [value, setValue] = useState(notes)
  const id = useId()
  const queryClient = useQueryClient()
  const save = useMutation({
    mutationFn: () => saveGuestNotes(guestId, value),
    onSuccess: () => {
      toast('Notes saved')
      void queryClient.invalidateQueries({ queryKey: ['guest-context', conversationId] })
    },
  })
  const changed = value !== notes

  return (
    <div className="guest-sidebar__notes-editor">
      <label htmlFor={id} className="sr-only">
        Internal notes about this guest
      </label>
      <textarea
        id={id}
        rows={3}
        maxLength={5000}
        value={value}
        placeholder="Only the team sees these."
        onChange={(event) => setValue(event.target.value)}
      />
      {save.isError && (
        <p className="small guest-sidebar__error" role="alert">
          {save.error instanceof ApiError ? save.error.message : 'The notes could not be saved.'}
        </p>
      )}
      {changed && (
        <div className="row">
          <button type="button" className="btn btn--sm btn--primary" disabled={save.isPending} onClick={() => save.mutate()}>
            {save.isPending ? 'Saving…' : 'Save notes'}
          </button>
          <button type="button" className="btn btn--sm btn--ghost" disabled={save.isPending} onClick={() => setValue(notes)}>
            Cancel
          </button>
        </div>
      )}
    </div>
  )
}
