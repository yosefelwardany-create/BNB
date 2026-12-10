import { lazy, useState, type ComponentType, type FunctionComponent } from 'react'

/**
 * A screen whose code is downloaded the first time it is needed.
 *
 * Every page used to ship in one bundle, so opening the dashboard meant
 * downloading the calendar, the agents' bench and the site editor first. Each
 * page is its own chunk now, fetched when its route renders or earlier, when
 * `preload` is called: on a nav link's hover or focus, or at start-up for the
 * address being opened.
 *
 * Two details matter:
 *
 *  - A page whose chunk is already here renders straight away rather than
 *    through `React.lazy`. Lazy always suspends at least once, even for a
 *    module already in memory, and that flashes the skeleton for a frame on
 *    every preloaded navigation. The choice is fixed per mount, so a page
 *    that started lazily is not remounted (and its state lost) when the chunk
 *    lands.
 *  - A failed download is forgotten, not cached. A dropped connection must not
 *    leave a screen broken until the tab is reloaded: the next attempt, from
 *    the error boundary's "Try again", asks the network again.
 */
export type LazyPage<P extends object> = FunctionComponent<P> & {
  /** Start downloading the page's code. Safe to call any number of times. */
  preload: () => Promise<ComponentType<P>>
}

export function lazyPage<P extends object>(load: () => Promise<ComponentType<P>>): LazyPage<P> {
  let loaded: ComponentType<P> | null = null
  let pending: Promise<ComponentType<P>> | null = null

  function preload(): Promise<ComponentType<P>> {
    pending ??= load().then(
      (component) => {
        loaded = component
        return component
      },
      (error: unknown) => {
        pending = null
        throw error
      },
    )

    return pending
  }

  function Page(props: P) {
    // A fresh lazy wrapper per mount, because React.lazy remembers a failure
    // for good; a remount after "Try again" has to be able to ask again.
    const [Component] = useState<ComponentType<P>>(
      () => loaded ?? lazy(() => preload().then((component) => ({ default: component }))),
    )

    return <Component {...props} />
  }

  return Object.assign(Page, { preload })
}
