import { useEffect, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import {
  ArrowRight,
  CalendarDays,
  ClipboardList,
  Inbox,
  LogIn,
  LogOut,
  Sparkles,
  Wallet,
  type LucideIcon,
} from 'lucide-react'
import { arrivalsQuery, unpaidQuery } from '@/api/queries'
import { AttentionCard } from '@/components/AttentionCard'
import { Chip } from '@/components/Chip'
import { CountUp } from '@/components/CountUp'
import { QueryState, TableSkeleton, ValueSkeleton } from '@/components/QueryState'
import { useAuth } from '@/lib/auth'
import { addCalendarDays, formatDate, formatMoney } from '@/lib/format'
import { formatClock } from '@/lib/datetime'
import { useToday } from '@/lib/useNow'
import { usePrefetchRoute } from '@/routes/prefetch'
import { usePreloadIntent } from '@/routes/usePreloadIntent'

/**
 * The operational overview: who is arriving, who is leaving, and what is owed.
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

  if (!can('reservations.view')) {
    return (
      <>
        <Hero firstName={session?.user.first_name} timezone={session?.organization?.timezone} today={today} />
        {can('messages.view') && <AttentionCard />}
        <div className="card">
          <div className="empty">
            <div className="empty__title">Welcome, {session?.user.first_name}</div>
            <p>Your role does not include reservations. Use the menu to reach the areas you work in.</p>
          </div>
        </div>
      </>
    )
  }

  return (
    <>
      <Hero firstName={session?.user.first_name} timezone={session?.organization?.timezone} today={today} />

      {can('messages.view') && <AttentionCard />}

      <div className="grid grid--stats" style={{ marginBottom: 18 }}>
        <Kpi
          icon={LogIn}
          label="Arrivals, next 7 days"
          value={arrivals.isLoading ? null : arriving.length}
          series={week.map((day) => day.in)}
        />
        <Kpi
          icon={LogOut}
          label="Departures, next 7 days"
          value={arrivals.isLoading ? null : departing.length}
          series={week.map((day) => day.out)}
        />
        <Kpi
          icon={Wallet}
          label="Outstanding balances"
          value={
            unpaid.isLoading
              ? null
              : owedCurrencies.size > 1 ? 'Multiple currencies' : formatMoney({ amount: 0, currency, formatted: String(totalOwed) })
          }
          meta={unpaid.isLoading ? undefined : `${owed.length} booking(s)`}
        />
      </div>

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

/** The time where the organization is, ticking once a minute. */
function useClock(timezone: string | undefined) {
  const [now, setNow] = useState(() => new Date())

  useEffect(() => {
    const timer = window.setInterval(() => setNow(new Date()), 30_000)
    return () => window.clearInterval(timer)
  }, [])

  let time: string
  let hour: number
  try {
    time = formatClock(now, { timeZone: timezone })
    hour = Number(
      new Intl.DateTimeFormat('en-GB', { hour: 'numeric', hourCycle: 'h23', timeZone: timezone }).format(now),
    )
  } catch {
    time = formatClock(now)
    hour = now.getHours()
  }

  return { time, hour }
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
  const { can, canAny } = useAuth()
  const { time, hour } = useClock(timezone)

  const actions: { to: string; label: string; icon: LucideIcon; allowed: boolean }[] = [
    { to: '/calendar', label: 'Check availability', icon: CalendarDays, allowed: can('calendar.view') },
    { to: '/reservations', label: 'Find a booking', icon: ClipboardList, allowed: can('reservations.view') },
    { to: '/inbox', label: 'Reply to guests', icon: Inbox, allowed: canAny(['messages.view', 'messages.send']) },
    { to: '/operations', label: "Today's tasks", icon: Sparkles, allowed: can('tasks.view') },
  ]

  return (
    <section className="hero">
      <div className="hero__leaves" aria-hidden="true" />
      <div className="hero__text">
        <div className="hero__eyebrow">
          {formatDate(today)} · {timezone}
        </div>
        <h1>
          {greeting(hour)}, {firstName}
        </h1>
        <p className="hero__lede">Here is who is arriving, who is leaving, and what is still owed.</p>

        <nav className="hero__actions" aria-label="Quick links">
          {actions
            .filter((action) => action.allowed)
            .map((action) => (
              <HeroAction key={action.to} to={action.to} label={action.label} icon={action.icon} />
            ))}
        </nav>
      </div>

      <div className="hero__clock" aria-label={`Local time ${time}`}>
        <span className="hero__clock-time">{time}</span>
        <span className="hero__clock-label">local time</span>
      </div>
    </section>
  )
}

/** A quick link that gets its screen ready while the pointer rests on it. */
function HeroAction({ to, label, icon: Icon }: { to: string; label: string; icon: LucideIcon }) {
  const prefetchRoute = usePrefetchRoute()
  const intent = usePreloadIntent((withData) => prefetchRoute(to, withData))

  return (
    <Link to={to} className="hero__action" {...intent}>
      <Icon size={16} aria-hidden />
      {label}
      <ArrowRight size={14} className="hero__action-arrow" aria-hidden />
    </Link>
  )
}

function Kpi({
  icon: Icon,
  label,
  value,
  meta,
  series,
}: {
  icon: LucideIcon
  label: string
  /** Null while it is on its way. */
  value: string | number | null
  meta?: string
  series?: number[]
}) {
  const peak = Math.max(1, ...(series ?? []))

  return (
    <div className="card tilt">
      <div className="card__body">
        <div className="stat__label">
          <span className="stat__icon" aria-hidden="true">
            <Icon size={16} />
          </span>
          {label}
        </div>
        <div className="row row--between" style={{ alignItems: 'flex-end' }}>
          <div>
            <div className="stat__value">
              {value === null ? (
                <>
                  <span className="sr-only">Loading…</span>
                  <ValueSkeleton width="2.5ch" />
                </>
              ) : (
                <CountUp value={value} />
              )}
            </div>
            {meta !== undefined && <div className="stat__meta">{meta}</div>}
          </div>
          {series !== undefined && (
            <div className="sparkbars" aria-hidden="true">
              {series.map((point, index) => (
                <span
                  key={index}
                  className="grow-bar"
                  style={{ transform: `scaleY(${Math.max(0.08, point / peak)})`, animationDelay: `${300 + index * 40}ms` }}
                />
              ))}
            </div>
          )}
        </div>
      </div>
    </div>
  )
}
