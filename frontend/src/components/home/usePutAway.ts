import { useState } from 'react'
import type { HomeAttention } from '@/api/home'

/**
 * Notices somebody put away for now, in this browser.
 *
 * Putting one away only folds it into the "Needs you" list. Once the matter
 * clears it is forgotten here, so if the same thing needs a person again it
 * comes forward again.
 */
export function usePutAway(scope: string, attention: HomeAttention[] | undefined) {
  const key = `habitat.home-put-away:${scope}`
  const [away, setAway] = useState<string[]>(() => read(key))

  const still = attention === undefined ? away : away.filter((one) => attention.some((item) => item.key === one))
  if (still.length !== away.length) {
    setAway(still)
    write(key, still)
  }

  return {
    isAway: (one: string) => still.includes(one),
    putAway: (one: string) => {
      const next = [...still, one]
      setAway(next)
      write(key, next)
    },
  }
}

function read(key: string): string[] {
  try {
    const stored = JSON.parse(localStorage.getItem(key) ?? '[]') as unknown

    return Array.isArray(stored) ? stored.filter((one): one is string => typeof one === 'string') : []
  } catch {
    return []
  }
}

function write(key: string, keys: string[]): void {
  try {
    if (keys.length === 0) localStorage.removeItem(key)
    else localStorage.setItem(key, JSON.stringify(keys))
  } catch {
    // Not remembered past this visit.
  }
}
