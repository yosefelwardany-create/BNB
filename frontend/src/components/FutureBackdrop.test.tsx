import { afterEach, describe, expect, it, vi } from 'vitest'
import { act, render, screen } from '@testing-library/react'
import { FutureBackdrop } from '@/components/FutureBackdrop'
import { setMotionLevel } from '@/lib/motionLevel'
import { systemMotion } from '@/test/motion'

/**
 * The backdrop behind the workspace: an aurora and a grid of light that move
 * only when the person, the device and the tab all allow it, and a light that
 * follows a mouse, never a finger.
 */

afterEach(() => {
  setMotionLevel('full')
  vi.unstubAllGlobals()
})

const backdrop = () => screen.getByTestId('backdrop')

describe('the backdrop', () => {
  it('moves, with a light following the mouse, when everything allows it', () => {
    systemMotion({ finePointer: true })
    render(<FutureBackdrop />)

    expect(backdrop()).not.toHaveAttribute('data-still')
    expect(screen.getByTestId('backdrop-light')).toBeInTheDocument()
    expect(backdrop()).toHaveAttribute('aria-hidden', 'true')
  })

  it('has no light to follow a finger', () => {
    systemMotion({ finePointer: false })
    render(<FutureBackdrop />)

    expect(backdrop()).not.toHaveAttribute('data-still')
    expect(screen.queryByTestId('backdrop-light')).toBeNull()
  })

  it('holds still when the background animation is off', () => {
    systemMotion()
    render(<FutureBackdrop animated={false} />)

    expect(backdrop()).toHaveAttribute('data-still', 'true')
    expect(screen.queryByTestId('backdrop-light')).toBeNull()
  })

  it('holds still on Calm motion, and when the system asks for less', () => {
    const system = systemMotion()
    render(<FutureBackdrop />)

    act(() => setMotionLevel('calm'))
    expect(backdrop()).toHaveAttribute('data-still', 'true')

    act(() => setMotionLevel('full'))
    expect(backdrop()).not.toHaveAttribute('data-still')

    act(() => system.reduce(true))
    expect(backdrop()).toHaveAttribute('data-still', 'true')
  })
})
