import { Fragment, type ReactNode } from 'react'
import { UnitColorDot } from '@/components/UnitColorDot'
import type { GuestContext } from '@/api/guestContext'
import type { ConversationStay } from '@/api/inboxTools'
import type { Conversation, Money, Reservation } from '@/api/types'
import { Chip } from '@/components/Chip'
import { channelLabel } from '@/lib/channelLabel'
import { formatClock, zoneLabel } from '@/lib/datetime'
import { formatDateRange, formatMoney } from '@/lib/format'
import { useNow } from '@/lib/useNow'
import { inquiryAnsweredLine } from './inquiry'
import { placeName, type HeaderDetail } from './inboxDisplay'
import { channelChipColour, ENQUIRIES } from './topics'
import { AirbnbBadge } from './ChannelChip'

/**
 * The thread header's one line about the booking: the essentials (its
 * status, the dates and the room), then whichever extra details this person
 * chose in Settings > Display to always see, in a fixed order.
 *
 * Read from the thread itself where it can be, so the line is there as soon
 * as the thread is; the stay (and, for the payout, the guest details) fill in
 * when they arrive. Everything here is also in the guest sidebar, labelled,
 * so a detail left out of the header is one click away.
 */

interface Booking {
  status: string
  checkIn: string | null
  checkOut: string | null
  nights: number | null
  guests: number | null
  channel: string | null
  channelName: string | null
  code: string | null
  total: Money | null
}

function bookingOf(conversation: Conversation, stay: ConversationStay | undefined): Booking | null {
  const fromStay = stay?.reservation ?? null
  const fromThread = conversation.reservation ?? null

  if (fromStay !== null) {
    return {
      status: fromStay.status_label,
      checkIn: fromStay.check_in.date,
      checkOut: fromStay.check_out.date,
      nights: fromStay.nights,
      guests: fromStay.guests.total,
      channel: fromStay.channel,
      channelName: fromStay.channel_label,
      code: fromStay.confirmation_code,
      total: (fromThread as Partial<Reservation> | null)?.financials?.grand_total ?? null,
    }
  }

  if (fromThread === null) return null

  // The booking a thread carries can be a short one (an inquiry's status and
  // offer, say), so each part is read as possibly missing.
  const brief = fromThread as Partial<Reservation>
  const channel = brief.booking_channel ?? conversation.source_channel ?? conversation.channel

  return {
    status: brief.status_label ?? '',
    checkIn: brief.stay?.check_in_date ?? null,
    checkOut: brief.stay?.check_out_date ?? null,
    nights: brief.stay?.nights ?? null,
    guests: brief.guests?.total ?? null,
    channel,
    channelName: channel !== null ? channelLabel(channel) : null,
    code: brief.display_reference ?? brief.confirmation_code ?? null,
    total: brief.financials?.grand_total ?? null,
  }
}

/** "Portuguese · Portugal", or the codes when the browser cannot name them. */
function languageAndCountry(language: string | null | undefined, country: string | null | undefined): string | null {
  const parts = [placeName(language, 'language'), placeName(country, 'region')].filter(Boolean)

  return parts.length > 0 ? parts.join(' · ') : null
}

export function ThreadHeaderDetails({
  conversation,
  stay,
  context,
  room,
  details,
}: {
  conversation: Conversation
  /** The thread's stay, once it has arrived. */
  stay: ConversationStay | undefined
  /** The guest details, when they are being read anyway (for the payout). */
  context: GuestContext | undefined
  /** The room the list row names, if any. */
  room: { name: string; kind: 'listing' | 'property' } | null | undefined
  details: HeaderDetail[]
}) {
  const now = useNow(60_000)
  const booking = bookingOf(conversation, stay)
  const zone = conversation.property?.timezone ?? stay?.reservation?.timezone ?? null
  const where =
    stay?.listing?.name ?? context?.stay?.listing?.name ?? (room != null ? room.name : null) ?? conversation.property?.name ?? null
  const wants = (detail: HeaderDetail) => details.includes(detail)

  const parts: { key: string; node: ReactNode; title?: string }[] = []

  if (booking !== null) {
    // An inquiry's status is already the chip beside the guest's name.
    const enquiry = conversation.reservation != null && ENQUIRIES.includes(conversation.reservation.status)
    if (booking.status !== '' && !enquiry) parts.push({ key: 'status', node: booking.status })
    if (booking.checkIn !== null && booking.checkOut !== null) {
      parts.push({ key: 'dates', node: formatDateRange(booking.checkIn, booking.checkOut) })
    }
  } else if (conversation.reservation_id == null) {
    parts.push({ key: 'status', node: 'No booking' })
  }
  if (where !== null) {
    parts.push({
      key: 'where',
      node: (
        <>
          <UnitColorDot
            propertyId={conversation.property_id}
            listingId={stay?.listing?.id ?? conversation.listing_id}
            size={8}
          />{' '}
          {where}
        </>
      ),
      title: conversation.property?.name ?? undefined,
    })
  }

  // Who answered the inquiry, now its card is gone: short, and only on an inquiry.
  const answered =
    conversation.reservation != null
      ? inquiryAnsweredLine(conversation.reservation.inquiry_answer, conversation.reservation.currency ?? '', zone)
      : null
  if (answered !== null) parts.push({ key: 'answered', node: answered })

  if (wants('channel') && booking?.channelName != null) {
    parts.push({
      key: 'channel',
      node:
        booking.channel === 'airbnb' ? (
          <AirbnbBadge />
        ) : (
          <Chip label={booking.channelName} colour={channelChipColour(booking.channel)} />
        ),
    })
  }
  if (wants('code') && booking?.code != null) {
    parts.push({ key: 'code', node: <span className="mono">{booking.code}</span>, title: 'Confirmation code' })
  }
  if (wants('nights') && booking?.nights != null) {
    parts.push({ key: 'nights', node: `${booking.nights} ${booking.nights === 1 ? 'night' : 'nights'}` })
  }
  if (wants('guests') && booking?.guests != null && booking.guests > 0) {
    parts.push({ key: 'guests', node: `${booking.guests} ${booking.guests === 1 ? 'guest' : 'guests'}` })
  }
  if (wants('language')) {
    const guest = conversation.guest ?? null
    const line = languageAndCountry(
      guest?.language ?? context?.guest?.language,
      guest?.country_code ?? context?.guest?.country_code,
    )
    if (line !== null) parts.push({ key: 'language', node: line, title: 'Language and country' })
  }
  if (wants('money')) {
    const total = booking?.total ?? context?.money?.total ?? null
    const payout = context?.money?.payout ?? null
    if (total !== null) parts.push({ key: 'total', node: `${formatMoney(total)} total` })
    if (payout !== null) parts.push({ key: 'payout', node: `${formatMoney(payout)} payout` })
  }
  if (wants('local_time') && zone !== null) {
    parts.push({
      key: 'local_time',
      node: `${formatClock(now, { timeZone: zone })} ${zoneLabel(zone, now)}`,
      title: 'The time at the property now. The thread’s times are on this clock.',
    })
  }

  if (parts.length === 0) return null

  return (
    <span className="thread-details">
      {parts.map((part, index) => (
        <Fragment key={part.key}>
          {index > 0 && <span className="thread-details__sep">{' · '}</span>}
          <span className={`thread-details__item thread-details__item--${part.key}`} title={part.title}>
            {part.node}
          </span>
        </Fragment>
      ))}
    </span>
  )
}
