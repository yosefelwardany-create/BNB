import { afterEach, describe, expect, it } from 'vitest'
import { APP_HEIGHT, APP_OFFSET, TOUCH_QUERY, installViewport } from '@/lib/viewport'

/**
 * The visible part of the screen, copied into --app-height and --app-offset
 * for the layouts that fill it.
 *
 * jsdom has no visual viewport and no media queries, so both are stood in
 * for: an iPhone's 390 by 844 screen, a keyboard that takes 336px of it, and
 * Safari panning the page to the focused field.
 */

class FakeViewport extends EventTarget {
  width = 390
  height = 844
  offsetLeft = 0
  offsetTop = 0
  scale = 1

  /** The keyboard opens (or closes, with 0), and Safari pans by `top`. */
  keyboard(height: number, top = 0) {
    this.height = 844 - height
    this.offsetTop = top
    this.dispatchEvent(new Event('resize'))
    this.dispatchEvent(new Event('scroll'))
  }
}

function touchWindow(viewport: FakeViewport | null, touch = true): Window {
  return {
    visualViewport: viewport,
    document,
    matchMedia: (query: string) => ({ matches: touch && query === TOUCH_QUERY }),
  } as unknown as Window
}

const read = (name: string) => document.documentElement.style.getPropertyValue(name)

let uninstall: () => void = () => {}

afterEach(() => {
  uninstall()
  document.documentElement.style.removeProperty(APP_HEIGHT)
  document.documentElement.style.removeProperty(APP_OFFSET)
})

describe('installViewport', () => {
  it('starts from the visible part of the screen', () => {
    uninstall = installViewport(touchWindow(new FakeViewport()))

    expect(read(APP_HEIGHT)).toBe('844px')
    expect(read(APP_OFFSET)).toBe('0px')
  })

  it('fits the app above the keyboard, and follows where Safari pans to', () => {
    const viewport = new FakeViewport()
    uninstall = installViewport(touchWindow(viewport))

    viewport.keyboard(336)
    expect(read(APP_HEIGHT)).toBe('508px')
    expect(read(APP_OFFSET)).toBe('0px')

    viewport.keyboard(336, 120)
    expect(read(APP_OFFSET)).toBe('120px')

    // Closed again: the whole screen, from the top.
    viewport.keyboard(0)
    expect(read(APP_HEIGHT)).toBe('844px')
    expect(read(APP_OFFSET)).toBe('0px')
  })

  it('keeps fractions of a pixel to two places, and never a negative offset', () => {
    const viewport = new FakeViewport()
    uninstall = installViewport(touchWindow(viewport))

    viewport.height = 507.66666
    viewport.offsetTop = -14
    viewport.dispatchEvent(new Event('resize'))

    expect(read(APP_HEIGHT)).toBe('507.67px')
    expect(read(APP_OFFSET)).toBe('0px')
  })

  it('leaves a pinch zoom alone, and picks up again at normal size', () => {
    const viewport = new FakeViewport()
    uninstall = installViewport(touchWindow(viewport))

    // Zoomed in to twice the size and panned: the person is looking closer.
    viewport.scale = 2
    viewport.height = 422
    viewport.offsetTop = 300
    viewport.dispatchEvent(new Event('resize'))
    viewport.dispatchEvent(new Event('scroll'))

    expect(read(APP_HEIGHT)).toBe('844px')
    expect(read(APP_OFFSET)).toBe('0px')

    viewport.scale = 1
    viewport.keyboard(336)

    expect(read(APP_HEIGHT)).toBe('508px')
  })

  it('stops listening and hands back to the stylesheet when cleaned up', () => {
    const viewport = new FakeViewport()
    const cleanup = installViewport(touchWindow(viewport))

    viewport.keyboard(336, 40)
    cleanup()

    expect(read(APP_HEIGHT)).toBe('')
    expect(read(APP_OFFSET)).toBe('')

    viewport.keyboard(200)
    expect(read(APP_HEIGHT)).toBe('')
  })

  it('does nothing without a touch screen', () => {
    const viewport = new FakeViewport()
    uninstall = installViewport(touchWindow(viewport, false))

    viewport.keyboard(336)

    expect(read(APP_HEIGHT)).toBe('')
    expect(read(APP_OFFSET)).toBe('')
  })

  it('does nothing where there is no visual viewport', () => {
    uninstall = installViewport(touchWindow(null))

    expect(read(APP_HEIGHT)).toBe('')
    expect(() => uninstall()).not.toThrow()
  })

  it('reads the real window when given none', () => {
    // jsdom has neither, so this is the no-op path main.tsx takes in tests.
    uninstall = installViewport()

    expect(read(APP_HEIGHT)).toBe('')
  })
})
