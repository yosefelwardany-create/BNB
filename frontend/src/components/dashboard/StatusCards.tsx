import type { ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import {
  BadgePercent,
  BedDouble,
  FilePen,
  GraduationCap,
  LogIn,
  LogOut,
  MessageSquareReply,
  Network,
  Star,
  type LucideIcon,
} from 'lucide-react'
import { dashboardSummaryQuery, type DashboardSummary } from '@/api/dashboard'
import { inboxSummaryQuery } from '@/api/queries'
import { ValueSkeleton } from '@/components/QueryState'
import { useAuth } from '@/lib/auth'

/**
 * The status cards: each a count somebody acts on, each linking to the very
 * list behind it, filtered. A card this person may not see is not drawn, and
 * neither is one about something the account does not use (no channel
 * connected, no property on Suggest-only pricing).
 *
 * Counts come from the dashboard summary, except the inbox's, which come from
 * the inbox summary the layout already polls, so the badge on the Inbox link
 * and the card can never disagree.
 */
export function StatusCards() {
  const { can } = useAuth()
  const summary = useQuery(dashboardSummaryQuery())
  const readsInbox = can('messages.view')
  // Read, not polled: the layout polls the inbox counts for every screen.
  const inbox = useQuery({ ...inboxSummaryQuery(), enabled: readsInbox })

  const data = summary.data?.data
  // Still on its way: draw each card's shape. Failed: draw only what the
  // inbox summary can tell, and say the rest could not be had.
  const pending = data === undefined && !summary.isError
  const inboxCounts = readsInbox && !inbox.isError ? (inbox.data?.data ?? null) : undefined
  const cards = buildCards(data, pending, inboxCounts, inbox.isLoading)
  const failed = summary.isError && data === undefined

  return (
    <div className="dash-status">
      {failed && (
        <p className="notice notice--error small" role="alert">
          Some status cards could not be loaded. They will try again in a moment.
        </p>
      )}
      {cards.length === 0 && !failed && (
        <div className="card">
          <div className="empty">
            <div className="empty__title">Nothing here for your role</div>
            <p className="small">Use the menu to reach the areas you work in.</p>
          </div>
        </div>
      )}
      {cards.length > 0 && (
        <section className="tiles stagger" aria-label="Status">
          {cards.map(({ key, ...card }) => (
            <Tile key={key} {...card} />
          ))}
        </section>
      )}
    </div>
  )
}

interface CardSpec {
  key: string
  icon: LucideIcon
  title: string
  /** Null while it is on its way. */
  value: number | string | null
  unit?: string
  to: string
  /** Read as a sentence by a screen reader: "3 arrivals today". */
  label: string
  /** What zero means, in words, instead of the meta line. */
  empty?: string
  meta?: ReactNode
  /** A problem worth noticing when there is one. */
  urgent?: boolean
}

type InboxCounts = { awaiting_reply: number; unread: number } | null | undefined

/** Each card from the summary, in the order a morning goes. */
function buildCards(data: DashboardSummary | undefined, pending: boolean, inbox: InboxCounts, inboxLoading: boolean): CardSpec[] {
  const cards: CardSpec[] = []
  const count = (value: number | undefined) => (pending || value === undefined ? null : value)
  // A card is drawn while the summary is on its way, and after only when the
  // server sent it (null: this person may not see it).
  const shows = (card: 'stays' | 'held_drafts' | 'learning' | 'reviews') => pending || (data !== undefined && data[card] !== null)
  const today = data?.today ?? ''
  const tomorrow = data?.tomorrow ?? ''

  if (shows('stays')) {
    const stays = data?.stays ?? null

    cards.push({
      key: 'arrivals',
      icon: LogIn,
      title: 'Arrivals',
      value: count(stays?.arrivals_today),
      unit: 'today',
      to: `/reservations?arriving=${today}`,
      label: `${stays?.arrivals_today ?? 0} arriving today`,
      empty: stays?.arrivals_tomorrow === 0 ? 'Nobody arrives today or tomorrow' : undefined,
      meta: stays !== null && (
        <Link to={`/reservations?arriving=${tomorrow}`}>{stays.arrivals_tomorrow} tomorrow</Link>
      ),
    })

    cards.push({
      key: 'departures',
      icon: LogOut,
      title: 'Departures',
      value: count(stays?.departures_today),
      unit: 'today',
      to: `/reservations?departing=${today}`,
      label: `${stays?.departures_today ?? 0} leaving today`,
      empty: stays?.departures_tomorrow === 0 ? 'Nobody leaves today or tomorrow' : undefined,
      meta: stays !== null && (
        <>
          <Link to={`/reservations?departing=${tomorrow}`}>{stays.departures_tomorrow} tomorrow</Link>
          <span aria-hidden="true"> · </span>
          <span className="tile__note">
            <BedDouble size={12} aria-hidden /> {stays.in_house} staying tonight
          </span>
        </>
      ),
    })
  }

  if (inbox !== undefined) {
    const waiting = inboxLoading || inbox === null ? null : inbox.awaiting_reply

    cards.push({
      key: 'awaiting-reply',
      icon: MessageSquareReply,
      title: 'Waiting for a reply',
      value: waiting,
      unit: waiting === 1 ? 'guest' : 'guests',
      to: '/inbox?filter=awaiting_reply',
      label: `${waiting ?? 0} guests waiting for a reply`,
      empty: 'Every guest has an answer',
      urgent: (waiting ?? 0) > 0,
      meta: inbox !== null && <Link to="/inbox?filter=unread">{inbox.unread} unread</Link>,
    })
  }

  if (shows('held_drafts')) {
    const held = data?.held_drafts?.waiting

    cards.push({
      key: 'held-drafts',
      icon: FilePen,
      title: 'Held drafts',
      value: count(held),
      unit: 'to check',
      to: '/inbox?filter=needs_help',
      label: `${held ?? 0} replies the agent held for a person to check`,
      empty: 'No draft is waiting',
      urgent: (held ?? 0) > 0,
      meta: 'Held for a person to send or put away',
    })
  }

  if (shows('learning')) {
    const learning = data?.learning ?? null
    const first = learning?.properties[0]

    cards.push({
      key: 'learning',
      icon: GraduationCap,
      title: 'Learning to approve',
      value: count(learning?.waiting),
      unit: learning?.waiting === 1 ? 'proposal' : 'proposals',
      to: first === undefined ? '/agent?section=approvals' : `/agent?property=${first.id}&section=approvals`,
      label: `${learning?.waiting ?? 0} things the agents propose to learn`,
      empty: 'Nothing waiting for approval',
      meta: learning !== null && learning.properties.length > 0 && (
        <>
          {learning.properties.map((property, index) => (
            <span key={property.id}>
              {index > 0 && <span aria-hidden="true"> · </span>}
              <Link to={`/agent?property=${property.id}&section=approvals`}>
                {property.name} {property.waiting}
              </Link>
            </span>
          ))}
          {!learning.may_decide && <span className="tile__note"> · an administrator approves</span>}
        </>
      ),
    })
  }

  if (shows('reviews')) {
    const reviews = data?.reviews?.awaiting_response

    cards.push({
      key: 'reviews',
      icon: Star,
      title: 'Reviews to answer',
      value: count(reviews),
      unit: reviews === 1 ? 'review' : 'reviews',
      to: '/reviews',
      label: `${reviews ?? 0} reviews waiting for a reply`,
      empty: 'Every review has a reply',
      meta: 'Guest reviews not answered yet',
    })
  }

  const channels = data?.channels ?? null
  const usesChannels =
    channels !== null &&
    (channels.connections > 0 || channels.listings_failing > 0 || channels.listings_behind > 0)

  if (pending || usesChannels) {
    const problems = channels === null ? undefined : channels.accounts_in_error + channels.listings_failing

    cards.push({
      key: 'channels',
      icon: Network,
      title: 'Channel sync',
      value: count(problems),
      unit: problems === 1 ? 'problem' : 'problems',
      to: '/channels',
      label: `${problems ?? 0} channel sync problems`,
      empty: channels !== null && channels.listings_behind === 0 ? 'Every channel is in sync' : undefined,
      urgent: (problems ?? 0) > 0,
      meta: channels !== null && (
        <span>
          {channels.accounts_in_error > 0 && `${channels.accounts_in_error} connection(s) in error · `}
          {channels.listings_failing > 0 && `${channels.listings_failing} listing(s) failing · `}
          {channels.listings_behind} waiting to sync
        </span>
      ),
    })
  }

  const occupancy = data?.occupancy ?? null

  if (pending || (occupancy !== null && occupancy.next_30.nights_available > 0)) {
    cards.push({
      key: 'occupancy',
      icon: BedDouble,
      title: 'Occupancy',
      value: pending || occupancy === null ? null : `${Math.round(occupancy.next_7.occupancy_rate)}%`,
      unit: 'next 7 nights',
      to: '/revenue',
      label: `${Math.round(occupancy?.next_7.occupancy_rate ?? 0)}% booked over the next 7 nights`,
      meta: occupancy !== null && (
        <span>
          {Math.round(occupancy.next_30.occupancy_rate)}% next 30 nights · {occupancy.next_30.nights_sold} of{' '}
          {occupancy.next_30.nights_available} nights
        </span>
      ),
    })
  }

  const pricing = data?.pricing ?? null

  if (pricing !== null && pricing.suggest_only > 0) {
    cards.push({
      key: 'pricing',
      icon: BadgePercent,
      title: 'Pricing suggestions',
      value: pricing.suggest_only,
      unit: pricing.suggest_only === 1 ? 'property' : 'properties',
      to: '/pricing',
      label: `${pricing.suggest_only} properties on Suggest only, with prices to review`,
      meta: `On Suggest only: ${pricing.properties.map((property) => property.name).join(', ')}${
        pricing.suggest_only > pricing.properties.length ? '…' : ''
      }`,
    })
  }

  return cards
}

function Tile({ icon: Icon, title, value, unit, to, label, empty, meta, urgent }: Omit<CardSpec, 'key'>) {
  const isZero = value === 0
  const titleId = `tile-${title.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`

  return (
    <article
      className={`tile${urgent === true && !isZero ? ' tile--urgent' : ''}${isZero ? ' tile--calm' : ''}`}
      aria-labelledby={titleId}
    >
      <h3 className="tile__title" id={titleId}>
        <span className="tile__icon" aria-hidden="true">
          <Icon size={15} />
        </span>
        {title}
      </h3>

      <Link to={to} className="tile__main" aria-label={value === null ? `${title}, loading` : label}>
        {value === null ? (
          <>
            <span className="sr-only">Loading…</span>
            <ValueSkeleton width="2.5ch" />
          </>
        ) : (
          <>
            <span className="tile__value">{value}</span>
            {unit !== undefined && <span className="tile__unit">{unit}</span>}
          </>
        )}
      </Link>

      {value !== null && (
        <div className="tile__meta small">{isZero && empty !== undefined ? <span>{empty}</span> : meta}</div>
      )}
    </article>
  )
}
