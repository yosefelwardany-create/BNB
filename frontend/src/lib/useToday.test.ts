import { afterEach, describe, expect, it, vi } from 'vitest'
import { act, renderHook } from '@testing-library/react'
import { useToday } from '@/lib/useNow'

describe('today’s date', () => {
  afterEach(() => {
    vi.useRealTimers()
  })

  it('redraws when the date changes, not every minute', () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-12-09T10:00:00Z'))
    let renders = 0

    const { result } = renderHook(() => {
      renders++
      return useToday('UTC')
    })

    expect(result.current).toBe('2026-12-09')

    // Hours of ticking, all on the same day: not one redraw.
    act(() => {
      vi.advanceTimersByTime(10 * 60 * 60_000)
    })
    expect(renders).toBe(1)

    // Past midnight: one.
    act(() => {
      vi.advanceTimersByTime(4 * 60 * 60_000 + 60_000)
    })
    expect(result.current).toBe('2026-12-10')
    expect(renders).toBe(2)
  })

  it('counts in the organization’s timezone', () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-12-09T23:30:00Z'))

    const { result, rerender } = renderHook(({ zone }) => useToday(zone), { initialProps: { zone: 'UTC' } })
    expect(result.current).toBe('2026-12-09')

    rerender({ zone: 'Asia/Tokyo' })
    expect(result.current).toBe('2026-12-10')
  })
})
