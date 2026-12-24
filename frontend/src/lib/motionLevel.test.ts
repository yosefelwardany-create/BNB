import { afterEach, describe, expect, it, vi } from 'vitest'
import { act, renderHook } from '@testing-library/react'
import { initMotionLevel, setMotionLevel, useLively, useMotionLevel } from '@/lib/motionLevel'
import { systemMotion } from '@/test/motion'

/**
 * How much the interface moves on this device: Full by default, Calm when
 * chosen, kept in this browser, and never more than the system allows.
 */

afterEach(() => {
  setMotionLevel('full')
  vi.unstubAllGlobals()
})

describe('motion level', () => {
  it('starts at Full and says so on the root', () => {
    initMotionLevel()

    expect(document.documentElement.dataset.motion).toBe('full')
  })

  it('remembers Calm in this browser and reads it back at start-up', () => {
    setMotionLevel('calm')
    expect(localStorage.getItem('habitat.motion')).toBe('calm')
    expect(document.documentElement.dataset.motion).toBe('calm')

    document.documentElement.dataset.motion = 'full'
    initMotionLevel()
    expect(document.documentElement.dataset.motion).toBe('calm')
  })

  it('forgets the choice when it goes back to Full, the default', () => {
    setMotionLevel('calm')
    setMotionLevel('full')

    expect(localStorage.getItem('habitat.motion')).toBeNull()
  })

  it('ignores anything in storage it does not recognise', () => {
    localStorage.setItem('habitat.motion', 'wild')
    initMotionLevel()

    expect(document.documentElement.dataset.motion).toBe('full')
  })

  it('lets atmosphere move only on Full, with the system allowing it', () => {
    const system = systemMotion({ reduce: false })
    const { result } = renderHook(() => ({ level: useMotionLevel(), lively: useLively() }))
    expect(result.current).toEqual({ level: 'full', lively: true })

    act(() => setMotionLevel('calm'))
    expect(result.current).toEqual({ level: 'calm', lively: false })

    act(() => setMotionLevel('full'))
    act(() => system.reduce(true))
    expect(result.current.lively).toBe(false)
  })
})
