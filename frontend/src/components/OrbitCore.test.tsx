import { afterEach, describe, expect, it, vi } from 'vitest'
import { act, render, screen } from '@testing-library/react'
import { OrbitCore } from '@/components/OrbitCore'
import { setMotionLevel } from '@/lib/motionLevel'
import { systemMotion } from '@/test/motion'

/**
 * The 3D bot in its rings: the blinking clip where it is asked for and motion
 * is allowed, the still render everywhere else.
 */

afterEach(() => {
  setMotionLevel('full')
  vi.unstubAllGlobals()
})

describe('the bot in orbit', () => {
  it('shows the still render unless asked to be live', () => {
    systemMotion()
    render(<OrbitCore />)

    expect(screen.getByTestId('orbit-bot').tagName).toBe('IMG')
    expect(screen.queryByTestId('orbit-bot-live')).toBeNull()
  })

  it('plays the clip, silent and looping, where it is live', () => {
    systemMotion()
    render(<OrbitCore live />)

    const clip = screen.getByTestId<HTMLVideoElement>('orbit-bot-live')
    expect(clip.tagName).toBe('VIDEO')
    expect(clip.muted).toBe(true)
    expect(clip.loop).toBe(true)
    expect(clip.autoplay).toBe(true)
    expect(clip).toHaveAttribute('playsinline')
    expect(clip).toHaveAttribute('poster')
  })

  it('falls back to the still on Calm motion and when the system asks for less', () => {
    const system = systemMotion()
    render(<OrbitCore live />)

    act(() => setMotionLevel('calm'))
    expect(screen.getByTestId('orbit-bot').tagName).toBe('IMG')

    act(() => setMotionLevel('full'))
    expect(screen.getByTestId('orbit-bot-live')).toBeInTheDocument()

    act(() => system.reduce(true))
    expect(screen.queryByTestId('orbit-bot-live')).toBeNull()
  })

  it('is decoration only', () => {
    systemMotion()
    const { container } = render(<OrbitCore live />)

    expect(container.firstElementChild).toHaveAttribute('aria-hidden', 'true')
  })
})
