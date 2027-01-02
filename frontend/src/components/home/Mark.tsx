import type { HomeLevel } from '@/api/home'

const SAID: Partial<Record<HomeLevel, string>> = { urgent: 'Urgent', note: 'To look at', working: 'At work' }

/** How pressing something is, in words as well as its colour. */
export function Mark({ level }: { level: HomeLevel }) {
  const said = SAID[level]

  return said === undefined ? null : <span className={`home-mark home-mark--${level}`}>{said}</span>
}
