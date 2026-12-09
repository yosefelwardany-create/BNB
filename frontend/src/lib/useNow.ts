import { useEffect, useState } from 'react'
import { dateInTimezone } from '@/lib/format'

/**
 * The current time, refreshed on an interval, for countdowns that must stay
 * true while somebody reads the screen ("sends in 2 h 4 min").
 */
export function useNow(intervalMs = 30_000): Date {
  const [now, setNow] = useState(() => new Date())

  useEffect(() => {
    const timer = window.setInterval(() => setNow(new Date()), intervalMs)
    return () => window.clearInterval(timer)
  }, [intervalMs])

  return now
}

/**
 * Today's date where the organization is, as "YYYY-MM-DD".
 *
 * Checked once a minute, but it only changes, and only redraws whoever asked,
 * when the date does: a screen built on "today" used to redraw in full every
 * minute to arrive at the same date.
 */
export function useToday(timezone: string): string {
  const [day, setDay] = useState(() => ({ timezone, date: dateInTimezone(new Date(), timezone) }))

  useEffect(() => {
    const timer = window.setInterval(() => {
      const date = dateInTimezone(new Date(), timezone)
      setDay((current) => (current.timezone === timezone && current.date === date ? current : { timezone, date }))
    }, 60_000)

    return () => window.clearInterval(timer)
  }, [timezone])

  // A different organization's timezone counts from the moment it is asked for.
  return day.timezone === timezone ? day.date : dateInTimezone(new Date(), timezone)
}
