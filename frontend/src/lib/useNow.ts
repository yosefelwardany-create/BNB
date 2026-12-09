import { useEffect, useState } from 'react'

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
