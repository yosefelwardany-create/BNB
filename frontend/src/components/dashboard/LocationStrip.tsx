import { createElement, useEffect, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { MapPin } from 'lucide-react'
import { dashboardLocationsQuery, type DashboardLocation } from '@/api/dashboard'
import { useAuth } from '@/lib/auth'
import { formatClock, formatDayShort, formatMoment } from '@/lib/datetime'
import { useMinute } from '@/lib/useNow'
import { formatTemperature, isTemperatureUnit, weatherIcon } from '@/lib/weather'

/**
 * Where the properties are, at a glance: one chip per city and timezone with
 * the time there now (moving on as each minute turns, in this person's clock
 * and date style) and the weather.
 *
 * Asked for once the rest of the dashboard has started its requests: the
 * weather comes from outside, through the server, and is never allowed to
 * hold the page up. When it cannot be had the chip still tells the time and
 * says so plainly.
 */
export function LocationStrip() {
  const { session, canAny } = useAuth()
  const stored = session?.user.display?.temperature_unit
  const unitChoice = isTemperatureUnit(stored) ? stored : 'auto'
  const allowed = canAny(['properties.view', 'reservations.view', 'calendar.view'])

  // One tick after the page has drawn, so the cards' requests go first.
  const [ready, setReady] = useState(false)
  useEffect(() => {
    const timer = window.setTimeout(() => setReady(true), 0)
    return () => window.clearTimeout(timer)
  }, [])

  const query = useQuery({ ...dashboardLocationsQuery(unitChoice), enabled: allowed && ready })
  const now = useMinute()

  if (!allowed) return null

  const data = query.data?.data
  const source = query.data?.meta.weather_source

  if (query.isError) {
    return (
      <p className="places places--quiet small faint" role="status">
        Local times and weather could not be loaded just now.
      </p>
    )
  }

  if (data === undefined) {
    return (
      <section className="places" aria-label="Local time and weather" aria-busy="true">
        <span className="sr-only">Loading…</span>
        <ul className="places__list" aria-hidden="true">
          {[0, 1, 2].map((index) => (
            <li key={index} className="place place--skeleton">
              <span className="skeleton" style={{ width: '60%', height: 12 }} />
              <span className="skeleton" style={{ width: '40%', height: 18 }} />
            </li>
          ))}
        </ul>
      </section>
    )
  }

  if (data.locations.length === 0) {
    return (
      <p className="places places--quiet small faint">
        Add a city to a property and its local time and weather will show here.
      </p>
    )
  }

  const anyWeather = data.locations.some((location) => location.weather !== null)

  return (
    <section className="places" aria-label="Local time and weather where your properties are">
      <ul className="places__list">
        {data.locations.map((location) => (
          <Place key={location.key} location={location} now={now} unit={data.temperature_unit} />
        ))}
      </ul>
      <div className="places__foot small faint">
        {data.more > 0 && <span>and {data.more} more place(s)</span>}
        {anyWeather && source !== undefined && (
          <span>
            Weather:{' '}
            <a href={source.url} target="_blank" rel="noreferrer">
              {source.name}
            </a>
          </span>
        )}
      </div>
    </section>
  )
}

function Place({ location, now, unit }: { location: DashboardLocation; now: Date; unit: 'c' | 'f' }) {
  const weather = location.weather
  const time = formatClock(now, { timeZone: location.timezone })
  const day = formatDayShort(now, { timeZone: location.timezone })
  const count = `${location.properties} ${location.properties === 1 ? 'property' : 'properties'}`

  return (
    <li className="place" title={`${location.timezone} · ${count}`}>
      <span className="place__where">
        <MapPin size={13} aria-hidden />
        <span className="place__city">{location.city}</span>
        <span className="sr-only">, {count}</span>
      </span>
      <span className="place__now">
        <time className="place__time" dateTime={now.toISOString()} aria-label={`Local time ${time}, ${day}`}>
          {time}
        </time>
        <span className="place__day" aria-hidden="true">
          {day}
        </span>
      </span>
      {weather !== null ? (
        <span
          className="place__weather"
          title={weather.observed_at === null ? undefined : `Observed ${formatMoment(weather.observed_at, { timeZone: location.timezone })}`}
        >
          {/* The icon for this sky, picked from the lucide set by code. */}
          {createElement(weatherIcon(weather.weather_code, weather.is_day), {
            size: 16,
            'aria-hidden': true,
            className: 'place__icon',
          })}
          <span className="place__temp">{formatTemperature(weather.temperature_c, unit)}</span>
          <span className="place__condition">{weather.condition}</span>
        </span>
      ) : (
        <span className="place__weather place__weather--none">
          {location.weather_status === 'no_location' ? 'Time only: no location saved' : 'Weather unavailable'}
        </span>
      )}
    </li>
  )
}
