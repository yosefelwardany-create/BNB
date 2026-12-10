import { useEffect, useState } from 'react'

/**
 * A value that follows another once it has stopped changing for a moment.
 *
 * For search boxes that ask the server: every keystroke used to be a request,
 * and each one takes a second or more to answer, so typing a name sent a
 * queue of searches nobody wanted and the list flickered through each answer.
 */
export function useDebouncedValue<T>(value: T, delayMs = 300): T {
  const [settled, setSettled] = useState(value)

  useEffect(() => {
    const timer = window.setTimeout(() => setSettled(value), delayMs)

    return () => window.clearTimeout(timer)
  }, [value, delayMs])

  return settled
}
