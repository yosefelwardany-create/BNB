import { useState } from 'react'
import { OrbitCore } from '@/components/OrbitCore'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { dashboardSummaryQuery } from '@/api/dashboard'
import { arrivalsQuery, inboxSummaryQuery, unpaidQuery } from '@/api/queries'
import { AttentionCard } from '@/components/AttentionCard'
import { Chip } from '@/components/Chip'
import { QueryState, TableSkeleton } from '@/components/QueryState'
import { LocationStrip } from '@/components/dashboard/LocationStrip'
import { QuickActions } from '@/components/dashboard/QuickActions'
import { StatusCards } from '@/components/dashboard/StatusCards'
import { useAuth } from '@/lib/auth'
import { addCalendarDays, formatDate, formatMoney } from '@/lib/format'
import { useMinute, useToday } from '@/lib/useNow'

/**
 * The operational overview, action first.
 *
 * At the top, what to start (quick actions) and where the properties are
 * (each place's local time and weather). Then the status cards, each a count
 * somebody acts on that links to the list behind it, beside the bots'
 * hand-overs that need a person now. Below the fold, the week ahead, who is
 * arriving and what is owed.
 *
 * Every figure here is a live query against the API. Nothing on this screen is
 * illustrative — the week strip and the small bar charts are drawn from the
 * same reservations the tables below list.
 */
export function DashboardPage() {
  const { session, can } = useAuth()
  const today = useToday(session?.organization?.timezone ?? 'UTC')
  const horizon = addCalendarDays(today, 6)
  const [selectedDay, setSelectedDay] = useState<string | null>(null)

  const arrivals = useQuery({ ...arrivalsQuery(today), enabled: can('reservations.view') })
  const unpaid = useQuery({ ...unpaidQuery(), enabled: can('reservations.view') })

  const arriving = (arrivals.data?.data ?? []).filter((r) => r.stay.check_in_date >= today && r.stay.check_in_date <= horizon)
  const departing = (arrivals.data?.data ?? []).filter((r) => r.stay.check_out_date >= today && r.stay.check_out_date <= horizon)
  const owed = (unpaid.data?.data ?? []).filter((r) => r.financials.balance_due !== null)

  const owedCurrencies = new Set(owed.map((r) => r.financials.balance_due?.currency))
  const totalOwed = owed.reduce((sum, r) => sum + Number(r.financials.balance_due?.formatted ?? 0), 0)
  const currency = owed[0]?.financials.balance_due?.currency ?? session?.organization?.base_currency ?? 'CAD'
  const owedTotal =
    owed.length === 0
      ? null
      : owedCurrencies.size > 1
        ? `${owed.length} bookings, in several currencies`
        : `${formatMoney({ amount: 0, currency, formatted: String(totalOwed) })} across ${owed.length} booking${owed.length === 1 ? '' : 's'}`
  const largestOwed = Math.max(1, ...owed.map((r) => r.financials.balance_due?.amount ?? 0))

  // The next seven days, each with how many arrive and how many leave.
  const week = Array.from({ length: 7 }, (_, offset) => {
    const date = addCalendarDays(today, offset)
    return {
      date,
      in: arriving.filter((r) => r.stay.check_in_date === date).length,
      out: departing.filter((r) => r.stay.check_out_date === date).length,
    }
  })
  const busiest = Math.max(1, ...week.map((day) => Math.max(day.in, day.out)))

  const shownArrivals =
    selectedDay === null ? arriving : arriving.filter((r) => r.stay.check_in_date === selectedDay)

  const top = (
    <>
      <Hero firstName={session?.user.first_name} timezone={session?.organization?.timezone} today={today} />
      <LocationStrip />
      <div className={can('messages.view') ? 'dash-grid' : 'dash-grid dash-grid--single'}>
        <StatusCards />
        {can('messages.view') && <AttentionCard />}
      </div>
    </>
  )

  // The same tree shape either way, so the top is never drawn afresh when
  // the permissions arrive.
  if (!can('reservations.view')) return <>{top}</>

  return (
    <>
      {top}

      <section className="card" style={{ marginBottom: 18 }}>
        <div className="card__header">
          <h2>The week ahead</h2>
          <div className="row small muted">
            <span className="legend legend--in">Arriving</span>
            <span className="legend legend--out">Leaving</span>
            {selectedDay !== null && (
              <button type="button" className="btn btn--ghost btn--sm" onClick={() => setSelectedDay(null)}>
                Show every day
              </button>
            )}
          </div>
        </div>
        <div className="week" role="group" aria-label="Filter arrivals by day">
          {week.map((day, index) => {
            const selected = selectedDay === day.date
            const date = new Date(`${day.date}T12:00:00`)

            return (
              <button
                key={day.date}
                type="button"
                className={`week__day${selected ? ' week__day--selected' : ''}${index === 0 ? ' week__day--today' : ''}`}
                aria-pressed={selected}
                onClick={() => setSelectedDay(selected ? null : day.date)}
                title={`${day.in} arriving, ${day.out} leaving`}
              >
                <span className="week__name">
                  {index === 0 ? 'Today' : date.toLocaleDateString('en-GB', { weekday: 'short' })}
                </span>
                <span className="week__date">{date.getDate()}</span>
                <span className="week__bars" aria-hidden="true">
                  <span
                    className="week__bar week__bar--in grow-bar"
                    style={{ transform: `scaleY(${day.in / busiest})`, animationDelay: `${200 + index * 50}ms` }}
                  />
                  <span
                    className="week__bar week__bar--out grow-bar"
                    style={{ transform: `scaleY(${day.out / busiest})`, animationDelay: `${250 + index * 50}ms` }}
                  />
                </span>
                <span className="week__counts">
                  <span>{day.in}</span>
                  <span>{day.out}</span>
                </span>
              </button>
            )
          })}
        </div>
      </section>

      <div className="grid grid--two">
        <section className="card">
          <div className="card__header">
            <h2>
              {selectedDay === null ? 'Upcoming arrivals' : `Arriving ${formatDate(selectedDay)}`}
            </h2>
            <Link to="/reservations" className="small">
              All reservations
            </Link>
          </div>

          <QueryState
            isLoading={arrivals.isLoading}
            skeleton={<TableSkeleton rows={4} columns={4} />}
            error={arrivals.error}
            isEmpty={shownArrivals.length === 0}
            emptyTitle={selectedDay === null ? 'No arrivals in the next week' : 'Nobody arrives that day'}
          >
            <div className="table-wrap">
              <table className="data">
                <thead>
                  <tr>
                    <th>Guest</th>
                    <th>Arrives</th>
                    <th className="numeric">Nights</th>
                    <th>Status</th>
                  </tr>
                </thead>
                <tbody>
                  {shownArrivals.slice(0, 10).map((reservation) => (
                    <tr key={reservation.id}>
                      <td>
                        <div className="row">
                          <span className="avatar avatar--sm" aria-hidden="true">
                            {(reservation.guest?.display_name ?? '?').slice(0, 1).toUpperCase()}
                          </span>
                          <div style={{ minWidth: 0 }}>
                            <div className="strong">{reservation.guest?.display_name ?? 'Unnamed guest'}</div>
                            <div className="mono faint">{reservation.display_reference ?? reservation.confirmation_code}</div>
                          </div>
                        </div>
                      </td>
                      <td className="nowrap">
                        {formatDate(reservation.stay.check_in_date)}
                        <div className="small faint">
                          {reservation.stay.days_until_arrival === 0
                            ? 'Today'
                            : reservation.stay.days_until_arrival === 1
                              ? 'Tomorrow'
                              : `In ${reservation.stay.days_until_arrival} days`}
                        </div>
                      </td>
                      <td className="numeric">{reservation.stay.nights}</td>
                      <td>
                        <Chip label={reservation.status_label} colour={reservation.status_colour} />
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </QueryState>
        </section>

        <section className="card">
          <div className="card__header">
            <h2>Awaiting payment</h2>
            {owedTotal !== null && <span className="small muted">{owedTotal}</span>}
          </div>

          <QueryState
            isLoading={unpaid.isLoading}
            skeleton={<TableSkeleton rows={4} columns={3} />}
            error={unpaid.error}
            isEmpty={owed.length === 0}
            emptyTitle="Nothing outstanding"
            emptyBody="No outstanding balances are recorded. Imported bookings with unavailable payment details still need review."
          >
            <div className="table-wrap">
              <table className="data">
                <thead>
                  <tr>
                    <th>Guest</th>
                    <th>Arrives</th>
                    <th className="numeric">Owed</th>
                  </tr>
                </thead>
                <tbody>
                  {owed.slice(0, 10).map((reservation) => (
                    <tr key={reservation.id}>
                      <td>
                        <div className="strong">{reservation.guest?.display_name ?? 'Unnamed guest'}</div>
                        <div className="mono faint">{reservation.display_reference ?? reservation.confirmation_code}</div>
                      </td>
                      <td className="nowrap">{formatDate(reservation.stay.check_in_date)}</td>
                      <td className="numeric strong">
                        {formatMoney(reservation.financials.balance_due)}
                        <div className="owed-bar" aria-hidden="true">
                          <span
                            style={{
                              transform: `scaleX(${(reservation.financials.balance_due?.amount ?? 0) / largestOwed})`,
                            }}
                          />
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </QueryState>
        </section>
      </div>
    </>
  )
}

function greeting(hour: number): string {
  if (hour < 5) return 'Good evening'
  if (hour < 12) return 'Good morning'
  if (hour < 18) return 'Good afternoon'
  return 'Good evening'
}

/** The hour where the organization is, for the greeting. */
function hourIn(now: Date, timezone: string | undefined): number {
  try {
    return Number(new Intl.DateTimeFormat('en-GB', { hour: 'numeric', hourCycle: 'h23', timeZone: timezone }).format(now))
  } catch {
    return now.getHours()
  }
}

function plural(count: number, one: string, many: string): string {
  return `${count} ${count === 1 ? one : many}`
}

function Hero({
  firstName,
  timezone,
  today,
}: {
  firstName: string | undefined
  timezone: string | undefined
  today: string
}) {
  const { can } = useAuth()
  const now = useMinute()
  // Both read from the cache the cards fill; neither is asked for twice.
  const summary = useQuery(dashboardSummaryQuery())
  const inbox = useQuery({ ...inboxSummaryQuery(), enabled: can('messages.view') })
  const stays = summary.data?.data.stays ?? null
  const waiting = inbox.data?.data.awaiting_reply

  // One line that says what today holds, from figures the cards below show.
  const parts: string[] = []
  if (stays !== null) {
    parts.push(`${plural(stays.arrivals_today, 'arrival', 'arrivals')} and ${plural(stays.departures_today, 'departure', 'departures')} today`)
  }
  if (waiting !== undefined) {
    parts.push(waiting === 0 ? 'no guest waiting for a reply' : `${plural(waiting, 'guest', 'guests')} waiting for a reply`)
  }

  return (
    <section className="hero hero--compact">
      <OrbitCore className="hero__orbit" />
      <div className="hero__text">
        <div className="hero__eyebrow">
          {formatDate(today)} · {timezone}
        </div>
        <h1>
          {greeting(hourIn(now, timezone))}, {firstName}
        </h1>
        <p className="hero__lede">
          {parts.length > 0 ? `${parts.join(' · ')}.` : 'Here is what needs you today.'}
        </p>

        <QuickActions />
      </div>
    </section>
  )
}
