import { afterEach, describe, expect, it, vi } from 'vitest'
import { setMotionLevel } from '@/lib/motionLevel'
import { setThemePreference } from '@/lib/theme'
import { switchTheme } from '@/lib/themeSwitch'
import { systemMotion } from '@/test/motion'

/**
 * The theme switch: where the browser can, the new theme is revealed through
 * a circle of light from the switch; otherwise it simply changes. Either way
 * the theme does change.
 */

/** The document, loosely: jsdom has no view transitions, and a test adds one. */
const doc = document as unknown as { startViewTransition?: unknown }

afterEach(() => {
  delete doc.startViewTransition
  setMotionLevel('full')
  setThemePreference('system')
  vi.unstubAllGlobals()
})

function withViewTransitions() {
  let finish = () => {}
  const finished = new Promise<void>((resolve) => {
    finish = resolve
  })
  const start = vi.fn((update: () => void) => {
    update()
    return { finished }
  })
  doc.startViewTransition = start

  return { start, finish, finished }
}

describe('switching the theme', () => {
  it('simply changes it where the browser has no view transitions', () => {
    systemMotion()
    setThemePreference('light')

    switchTheme()

    expect(document.documentElement.dataset.theme).toBe('dark')
  })

  it('reveals the new theme from a circle centred where it was started', async () => {
    systemMotion()
    setThemePreference('light')
    const transition = withViewTransitions()

    switchTheme()

    expect(transition.start).toHaveBeenCalledOnce()
    expect(document.documentElement.dataset.theme).toBe('dark')
    const root = document.documentElement
    expect(root.dataset.themeSwitching).toBe('true')
    expect(root.style.getPropertyValue('--reveal-x')).toMatch(/px$/)
    expect(root.style.getPropertyValue('--reveal-r')).toMatch(/^\d+px$/)

    transition.finish()
    await transition.finished
    await Promise.resolve()
    expect(root.dataset.themeSwitching).toBeUndefined()
  })

  it('skips the reveal on Calm motion and when the system asks for less', () => {
    setThemePreference('light')
    const transition = withViewTransitions()

    systemMotion({ reduce: false })
    setMotionLevel('calm')
    switchTheme()
    expect(document.documentElement.dataset.theme).toBe('dark')

    setMotionLevel('full')
    systemMotion({ reduce: true })
    switchTheme()
    expect(document.documentElement.dataset.theme).toBe('light')

    expect(transition.start).not.toHaveBeenCalled()
  })
})
