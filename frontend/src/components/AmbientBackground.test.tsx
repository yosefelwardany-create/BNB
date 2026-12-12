import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, render, screen } from '@testing-library/react'
import { App } from '@/App'
import { AmbientBackground } from '@/components/AmbientBackground'
import { setThemePreference } from '@/lib/theme'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { page, stubApi } from '@/test/server'

/**
 * The ambient background: a faint, living backdrop that follows the theme,
 * holds still for anybody who asked their system for less motion, stops
 * while the tab is hidden, and is not drawn at all when switched off.
 */

/** A stand-in for the system's "reduce motion" switch, flippable mid-test. */
function systemMotion(reduce: boolean) {
  let matches = reduce
  const listeners = new Set<() => void>()

  vi.stubGlobal(
    'matchMedia',
    vi.fn((query: string) => ({
      media: query,
      get matches() {
        return query.includes('prefers-reduced-motion') ? matches : false
      },
      addEventListener: (_type: string, listener: () => void) => listeners.add(listener),
      removeEventListener: (_type: string, listener: () => void) => listeners.delete(listener),
    })),
  )

  return {
    set(next: boolean) {
      matches = next
      listeners.forEach((listener) => listener())
    },
  }
}

function tabHidden(hidden: boolean) {
  Object.defineProperty(document, 'hidden', { configurable: true, get: () => hidden })
  document.dispatchEvent(new Event('visibilitychange'))
}

// Read from disk: imported into a test, a stylesheet arrives empty.
const AMBIENT_CSS = readFileSync(join(process.cwd(), 'src/styles/ambient.css'), 'utf8')

const layer = () => document.querySelector<HTMLElement>('.ambient')

beforeEach(() => setThemePreference('light'))

afterEach(() => {
  vi.unstubAllGlobals()
  tabHidden(false)
  setThemePreference('system')
})

describe('the ambient background', () => {
  it('drifts leaves and motes of light by day, out of the way of everything', () => {
    systemMotion(false)
    const { unmount } = render(<AmbientBackground />)

    expect(layer()).toHaveClass('ambient', 'ambient--light')
    expect(layer()).not.toHaveClass('ambient--still')
    expect(layer()).toHaveAttribute('aria-hidden', 'true')
    expect(document.querySelectorAll('.ambient__leaf')).toHaveLength(7)
    expect(document.querySelectorAll('.ambient__mote')).toHaveLength(6)
    expect(document.querySelectorAll('.ambient__firefly')).toHaveLength(0)
    // The page's own background gives way to it while it is drawn.
    expect(document.documentElement).toHaveClass('ambient-on')

    unmount()

    expect(document.documentElement).not.toHaveClass('ambient-on')
  })

  it('turns to fireflies over a line of trees at night, as the theme changes', () => {
    systemMotion(false)
    render(<AmbientBackground />)

    act(() => setThemePreference('dark'))

    expect(layer()).toHaveClass('ambient--dark')
    expect(document.querySelectorAll('.ambient__firefly')).toHaveLength(12)
    expect(document.querySelector('.ambient__trees')).not.toBeNull()
    expect(document.querySelectorAll('.ambient__leaf')).toHaveLength(0)

    act(() => setThemePreference('light'))

    expect(layer()).toHaveClass('ambient--light')
    expect(document.querySelectorAll('.ambient__firefly')).toHaveLength(0)
  })

  it('holds perfectly still for somebody who asked for less motion, and follows a change', () => {
    const motion = systemMotion(true)
    render(<AmbientBackground />)

    expect(layer()).toHaveClass('ambient--still')

    act(() => motion.set(false))
    expect(layer()).not.toHaveClass('ambient--still')

    act(() => motion.set(true))
    expect(layer()).toHaveClass('ambient--still')
  })

  it('stops while the tab is hidden', () => {
    systemMotion(false)
    render(<AmbientBackground />)

    expect(layer()).not.toHaveAttribute('data-paused')

    act(() => tabHidden(true))
    expect(layer()).toHaveAttribute('data-paused', 'true')

    act(() => tabHidden(false))
    expect(layer()).not.toHaveAttribute('data-paused')
  })
})

describe('its stylesheet', () => {
  it('stays behind everything and out of the pointer’s way', () => {
    const rule = AMBIENT_CSS.match(/\.ambient \{[^}]*\}/)?.[0] ?? ''

    expect(rule).toMatch(/position: fixed/)
    expect(rule).toMatch(/z-index: -1/)
    expect(rule).toMatch(/pointer-events: none/)
  })

  it('animates only what the compositor moves on its own: transform and opacity', () => {
    const keyframes = [...AMBIENT_CSS.matchAll(/@keyframes [\w-]+ \{([\s\S]*?)\n\}/g)].map((match) => match[1] ?? '')
    expect(keyframes.length).toBeGreaterThan(0)

    for (const body of keyframes) {
      const properties = [...body.matchAll(/([a-z-]+):/g)].map((match) => match[1])
      expect(properties.every((property) => property === 'transform' || property === 'opacity')).toBe(true)
    }
    // And never a filter or a blur, which would be repainted.
    expect(AMBIENT_CSS).not.toMatch(/filter:|blur\(/)
  })

  it('has a still version for less motion that needs no script', () => {
    expect(AMBIENT_CSS).toMatch(/@media \(prefers-reduced-motion: reduce\) \{\s*\.ambient \* \{ animation: none !important; \}/)
  })
})

describe('the Background animation setting', () => {
  function renderWorkspace(display: Record<string, unknown> | undefined) {
    const base = session({ permissions: ['reservations.view'] })
    stubApi({
      'GET auth/me': { body: { ...base, user: { ...base.user, display } } },
      'GET platform/organizations': { body: page([]) },
    })
    renderWithProviders(<App />, { route: '/' })
  }

  it('is on unless the person turned it off', async () => {
    systemMotion(false)
    renderWorkspace({ date_style: 'medium', clock: '24h' })

    expect(await screen.findByRole('link', { name: 'Reservations' })).toBeInTheDocument()
    expect(layer()).not.toBeNull()
  })

  it('draws nothing when turned off, leaving the plain background', async () => {
    systemMotion(false)
    renderWorkspace({ date_style: 'medium', clock: '24h', background_animation: false })

    expect(await screen.findByRole('link', { name: 'Reservations' })).toBeInTheDocument()
    expect(layer()).toBeNull()
    expect(document.documentElement).not.toHaveClass('ambient-on')
  })

  it('still holds still when on, if the system asks for less motion', async () => {
    systemMotion(true)
    renderWorkspace({ date_style: 'medium', clock: '24h', background_animation: true })

    expect(await screen.findByRole('link', { name: 'Reservations' })).toBeInTheDocument()
    expect(layer()).toHaveClass('ambient--still')
  })
})
