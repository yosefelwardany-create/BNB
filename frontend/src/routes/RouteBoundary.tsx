import { Component, Fragment, Suspense, type ErrorInfo, type ReactNode } from 'react'
import { useLocation } from 'react-router-dom'
import { PageSkeleton } from '@/components/QueryState'

/**
 * Where a screen waits for its code, and what it shows if that fails.
 *
 * The skeleton is drawn in the page area only, so the sidebar and top bar
 * stay put while a screen downloads.
 *
 * A download can fail. The usual cause is a release: the tab still runs the
 * previous build and asks for a chunk the server no longer has. So a failure
 * offers a reload, which picks up the new build, and a retry for a connection
 * that only dropped. Any other error thrown while drawing a screen is held
 * here too, rather than blanking the whole application.
 */
export function RouteBoundary({ children, fallback }: { children: ReactNode; fallback?: ReactNode }) {
  const location = useLocation()

  return (
    // Keyed by address, so following a link away from a broken screen works.
    <PageErrorBoundary key={location.pathname}>
      <Suspense fallback={fallback ?? <PageSkeleton />}>{children}</Suspense>
    </PageErrorBoundary>
  )
}

/** True for the ways browsers report a dynamic import that did not arrive. */
function isChunkLoadError(error: unknown): boolean {
  if (!(error instanceof Error)) return false

  return /dynamically imported module|Importing a module script failed|error loading dynamically imported module|Loading chunk|Unable to preload CSS/i.test(
    error.message,
  )
}

class PageErrorBoundary extends Component<{ children: ReactNode }, { error: unknown; attempt: number }> {
  state = { error: null as unknown, attempt: 0 }

  static getDerivedStateFromError(error: unknown) {
    return { error }
  }

  componentDidCatch(error: unknown, info: ErrorInfo) {
    // Kept in the console for whoever is debugging; the screen says enough.
    console.error(error, info.componentStack)
  }

  render() {
    const { error, attempt } = this.state

    if (error === null) {
      // Keyed by attempt so "Try again" mounts the screen afresh, which asks
      // the network again instead of replaying the failure.
      return <Fragment key={attempt}>{this.props.children}</Fragment>
    }

    const chunk = isChunkLoadError(error)

    return (
      <div className="card" role="alert">
        <div className="empty">
          <div className="empty__title">
            {chunk ? 'This screen could not be downloaded' : 'This screen ran into a problem'}
          </div>
          <p>
            {chunk
              ? 'The connection dropped, or Habitat was updated since this tab was opened. Reloading picks up the latest version.'
              : 'Nothing was saved or lost by this. Try again, or reload the page.'}
          </p>
          <div className="row" style={{ justifyContent: 'center' }}>
            <button type="button" className="btn btn--primary btn--sm" onClick={() => window.location.reload()}>
              Reload
            </button>
            <button
              type="button"
              className="btn btn--sm"
              onClick={() => this.setState({ error: null, attempt: attempt + 1 })}
            >
              Try again
            </button>
          </div>
        </div>
      </div>
    )
  }
}
