import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { ChevronRight } from 'lucide-react'
import { moneyFromMinor } from '@/api/currencies'
import { formatMoney } from '@/lib/format'
import { useAuth } from '@/lib/auth'
import { calendarSummaryQuery, type CalendarListingSummary, type CalendarRailListing, type SummaryDiscount } from './api'
import { wholePrice } from './stays'

/** The lowest and highest nightly price over the months on screen, in the currency shown. */
export interface NightlyRange {
  min: number
  max: number
  currency: string
  /** "Dec 2026 – Jan 2027": the months the range was read from. */
  months: string
}

/**
 * The month view's sidebar: Pricing, Discounts, Availability and
 * Cancellations for the listing shown, each a link to the screen where it is
 * changed (for somebody who may open that screen).
 *
 * Only what Habitat holds. Where nothing is set it says so; where the facts
 * are the channel's own (an Airbnb listing imported through the channel
 * manager) they are named as the channel's, because they are changed there.
 */
export function ListingSummary({ listing, range }: { listing: CalendarRailListing; range: NightlyRange | null }) {
  const { can } = useAuth()
  const query = useQuery(calendarSummaryQuery(listing.listing_id))
  const summary = query.data?.data
  const pricingLink = can('revenue.view') ? `/pricing?property=${encodeURIComponent(listing.property_id)}` : null
  const propertiesLink = can('properties.view') ? '/properties' : null

  return (
    <aside className="cal-summary" aria-label="About this listing">
      <SummaryRow title="Pricing" to={pricingLink} linkLabel="Change pricing on the Pricing page">
        {range === null ? (
          <p>No prices for sale in the months on screen.</p>
        ) : (
          <>
            <p>
              {range.min === range.max
                ? wholePrice(range.min, range.currency)
                : `${wholePrice(range.min, range.currency)} – ${wholePrice(range.max, range.currency)}`}{' '}
              per night
            </p>
            <p className="cal-summary__note">Nights still for sale, {range.months}</p>
          </>
        )}
      </SummaryRow>

      {query.isLoading ? (
        <div className="cal-summary__loading" aria-busy="true">
          <span className="skeleton" style={{ height: 14, width: '60%' }} />
          <span className="skeleton" style={{ height: 14, width: '80%' }} />
          <span className="skeleton" style={{ height: 14, width: '50%' }} />
        </div>
      ) : query.error !== null || summary === undefined ? (
        <p className="cal-summary__note" role="alert">
          The rest of this listing’s settings could not be loaded{query.error !== null ? `: ${query.error.message}` : '.'}
        </p>
      ) : (
        <>
          <SummaryRow title="Discounts" to={pricingLink} linkLabel="Pricing, where discounts are managed">
            <Discounts summary={summary} />
          </SummaryRow>
          <SummaryRow title="Availability" to={propertiesLink} linkLabel="Change stay rules on the Properties page">
            <Availability summary={summary} />
          </SummaryRow>
          <SummaryRow title="Cancellations" to={propertiesLink} linkLabel="Cancellation policy on the Properties page">
            <Cancellations summary={summary} />
          </SummaryRow>
        </>
      )}
    </aside>
  )
}

function SummaryRow({ title, to, linkLabel, children }: { title: string; to: string | null; linkLabel: string; children: ReactNode }) {
  const body = (
    <>
      <div className="cal-summary__text">
        <h3 className="cal-summary__title">{title}</h3>
        {children}
      </div>
      {to !== null && (
        <>
          <span className="sr-only">{linkLabel}</span>
          <span className="cal-summary__chevron" aria-hidden="true">
            <ChevronRight size={16} />
          </span>
        </>
      )}
    </>
  )

  return to === null ? (
    <section className="cal-summary__row">{body}</section>
  ) : (
    <Link to={to} className="cal-summary__row cal-summary__row--link">
      {body}
    </Link>
  )
}

function Discounts({ summary }: { summary: CalendarListingSummary }) {
  const own = summary.discounts
  const channel = summary.channel?.discounts ?? []

  if (own.length === 0 && channel.length === 0) return <p>None set</p>

  return (
    <ul className="cal-summary__list">
      {own.map((discount, index) => (
        <li key={`own-${index}`}>{discountLine(discount, summary.currency)}</li>
      ))}
      {channel.map((discount, index) => (
        <li key={`channel-${index}`}>
          {summary.channel?.name}:{' '}
          {discount.kind === 'length_of_stay'
            ? `${discount.threshold}+ nights, ${discount.percent}% off`
            : discount.kind === 'early_booking'
              ? `booked ${discount.threshold}+ days ahead, ${discount.percent}% off`
              : `booked within ${discount.threshold} days, ${discount.percent}% off`}
        </li>
      ))}
    </ul>
  )
}

function discountLine(discount: SummaryDiscount, currency: string): string {
  const off =
    discount.percent !== null
      ? `${discount.percent}% off`
      : discount.amount !== null
        ? `${formatMoney(moneyFromMinor(discount.amount, discount.amount_currency ?? currency))} off${discount.source === 'rule' ? ' a night' : ''}`
        : discount.free_nights !== null && discount.free_nights !== undefined
          ? `${discount.free_nights} free night${discount.free_nights === 1 ? '' : 's'}`
          : 'a discount'
  const length = discount.minimum_nights !== null ? `${discount.minimum_nights}+ nights, ` : ''

  return `${discount.name}: ${length}${off}`
}

function Availability({ summary }: { summary: CalendarListingSummary }) {
  const { minimum_nights: min, maximum_nights: max, advance_notice_hours: notice, booking_window_days: window } = summary.availability
  const channel = summary.channel
  const lines: string[] = [stayLength(min, max)]

  if (notice !== null) lines.push(noticeLine(notice))
  if (window !== null && window > 0) lines.push(`Bookable up to ${window} days ahead`)

  // The channel's own, only where Habitat holds nothing of the kind.
  if (channel !== null) {
    if (notice === null && channel.advance_notice_hours !== null) lines.push(`${channel.name}: ${noticeLine(channel.advance_notice_hours).toLowerCase()}`)
    if (window === null && channel.booking_window_days !== null && channel.booking_window_days > 0) {
      lines.push(`${channel.name}: bookable up to ${channel.booking_window_days} days ahead`)
    }
  }

  return (
    <ul className="cal-summary__list">
      {lines.map((line) => (
        <li key={line}>{line}</li>
      ))}
    </ul>
  )
}

function stayLength(min: number | null, max: number | null): string {
  if (min === null && max === null) return 'No minimum or maximum stay set'
  if (max === null) return `${min}+ night stays`
  if (min === null) return `Up to ${max} night stays`

  return min === max ? `${min}-night stays` : `${min} – ${max} night stays`
}

function noticeLine(hours: number): string {
  if (hours <= 0) return 'Same-day advance notice'
  if (hours % 24 === 0) return `${hours / 24} day${hours === 24 ? '' : 's'}’ advance notice`

  return `${hours} hour${hours === 1 ? '' : 's'}’ advance notice`
}

function Cancellations({ summary }: { summary: CalendarListingSummary }) {
  const policy = summary.cancellation
  const channel = summary.channel
  const lines: string[] = []

  if (policy !== null) {
    lines.push(policy.name)
    if (policy.free_cancellation_days !== null && policy.free_cancellation_days > 0) {
      lines.push(`Free cancellation up to ${policy.free_cancellation_days} days before arrival`)
    }
  }

  if (channel?.cancellation_policy) lines.push(`${channel.name}: ${channel.cancellation_policy} for short stays`)
  if (channel?.long_term_cancellation_policy) lines.push(`${channel.name}: ${channel.long_term_cancellation_policy} for long stays`)

  if (lines.length === 0) return <p>None set</p>

  return (
    <ul className="cal-summary__list">
      {lines.map((line) => (
        <li key={line}>{line}</li>
      ))}
    </ul>
  )
}
