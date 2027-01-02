import { formatDay } from '@/lib/datetime'

const weekday = (date: string) =>
  new Intl.DateTimeFormat('en-GB', { weekday: 'long', timeZone: 'UTC' }).format(new Date(`${date}T12:00:00Z`))

/** "Saturday 2 Jan 2027", without saying the weekday twice for those whose dates already do. */
export function dayName(date: string): string {
  const day = formatDay(date)

  return day.includes(weekday(date)) ? day : `${weekday(date)} ${day}`
}
