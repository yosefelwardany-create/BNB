/**
 * The part of the screen that can be seen, for the layouts that fill it.
 *
 * On a phone the on-screen keyboard covers the bottom of the page. Android
 * shrinks the page above it (index.html asks for that with
 * interactive-widget=resizes-content), but iOS Safari does not: the page keeps
 * the whole screen's height, the keyboard is drawn over the bottom of it, and
 * Safari pans the page up to bring the focused field into view. A layout that
 * fills the screen, like the inbox with its composer at the bottom, loses its
 * header off the top and the end of the conversation behind the keyboard.
 *
 * The visual viewport is the part that can be seen, and it says when that
 * changes. Installed once at start-up on touch devices, this copies it into
 * two custom properties on the document root:
 *
 *   --app-height  how tall the visible part is, in pixels
 *   --app-offset  how far Safari has panned it down the page, in pixels
 *
 * and the full-height layouts (styles/mobile.css) use them in place of 100dvh
 * and a top of 0, so the composer sits right above the keyboard and the
 * header stays where it was. Nothing else reads them.
 *
 * A pinch zoom shrinks and pans the visual viewport too. That is somebody
 * looking closer, not the room the app has, so while the page is zoomed in
 * nothing is changed: their zoom is never fought.
 */

export const APP_HEIGHT = '--app-height'
export const APP_OFFSET = '--app-offset'

/** Any touch screen, including a laptop's beside its trackpad. */
export const TOUCH_QUERY = '(pointer: coarse), (any-pointer: coarse)'

/** Above this the page is pinch-zoomed (a little slack for rounding). */
const ZOOMED = 1.01

/**
 * Follows the visual viewport into --app-height and --app-offset.
 *
 * Does nothing, and returns a no-op, where there is no visual viewport or no
 * touch screen. Returns the clean-up, which stops listening and removes both
 * properties so the stylesheet's fallbacks apply again.
 */
export function installViewport(target: Window = window): () => void {
  const viewport = target.visualViewport
  if (viewport == null) return () => {}
  if (typeof target.matchMedia !== 'function' || !target.matchMedia(TOUCH_QUERY).matches) return () => {}

  const root = target.document.documentElement
  let height = ''
  let offset = ''

  function update() {
    if (viewport == null || viewport.scale > ZOOMED) return

    const nextHeight = `${round(viewport.height)}px`
    // Above the top only while Safari bounces back: count that as none.
    const nextOffset = `${round(Math.max(0, viewport.offsetTop))}px`

    // The events come once per frame at most; writing only what changed
    // keeps an unchanged value from restyling the page.
    if (nextHeight !== height) root.style.setProperty(APP_HEIGHT, (height = nextHeight))
    if (nextOffset !== offset) root.style.setProperty(APP_OFFSET, (offset = nextOffset))
  }

  update()
  viewport.addEventListener('resize', update)
  viewport.addEventListener('scroll', update)

  return () => {
    viewport.removeEventListener('resize', update)
    viewport.removeEventListener('scroll', update)
    root.style.removeProperty(APP_HEIGHT)
    root.style.removeProperty(APP_OFFSET)
  }
}

/** Two decimals: enough for a device pixel, and stable from one event to the next. */
function round(value: number): number {
  return Math.round(value * 100) / 100
}
