import type { CSSProperties, ReactNode } from 'react'
import { ApiError } from '@/api/client'

/**
 * Renders the loading, error and empty states of a query so every list screen
 * handles them the same way — including saying plainly when a refusal was a
 * permissions problem rather than a fault.
 *
 * While loading it draws the shape of what is coming. A screen can pass its
 * own `skeleton` (a table's columns, the calendar's grid) so the layout does
 * not jump when the rows arrive; the default is a short list.
 */
export function QueryState({
  isLoading,
  error,
  isEmpty,
  emptyTitle = 'Nothing here yet',
  emptyBody,
  skeleton,
  children,
}: {
  isLoading: boolean
  error: unknown
  isEmpty?: boolean
  emptyTitle?: string
  emptyBody?: string
  /** What to draw while loading, in place of the default list. */
  skeleton?: ReactNode
  children: ReactNode
}) {
  if (isLoading) {
    return skeleton ?? <ListSkeleton />
  }

  if (error) {
    const apiError = error instanceof ApiError ? error : null

    return (
      <div className="notice notice--error" role="alert">
        {apiError?.isForbidden
          ? 'You do not have permission to view this.'
          : (apiError?.message ?? 'Something went wrong loading this.')}
      </div>
    )
  }

  if (isEmpty === true) {
    return (
      <div className="empty">
        <div className="empty__title">{emptyTitle}</div>
        {emptyBody !== undefined && <p>{emptyBody}</p>}
      </div>
    )
  }

  return <>{children}</>
}

/*
 * The skeletons.
 *
 * Shimmering shapes rather than a spinner: a spinner says "wait" and nothing
 * else, a skeleton says what is coming and where. Every one carries a single
 * "Loading…" for screen readers and hides its shapes from them.
 */

const WIDTHS = [0.92, 0.78, 0.86, 0.64, 0.82, 0.7, 0.9, 0.74]

function width(index: number): number {
  return WIDTHS[index % WIDTHS.length] ?? 0.8
}

function Bar({ style }: { style?: CSSProperties }) {
  return <span className="skeleton" style={style} />
}

/** A list of rows with an avatar each: threads, people, notifications. */
export function ListSkeleton({ rows = 4 }: { rows?: number }) {
  return (
    <div className="skeleton-block" aria-busy="true">
      <span className="sr-only">Loading…</span>
      {Array.from({ length: rows }, (_, index) => (
        <div key={index} className="skeleton--row" aria-hidden="true">
          <span className="skeleton skeleton--circle" />
          <span className="stack" style={{ flex: 1, gap: 8 }}>
            <Bar style={{ width: `${width(index) * 60}%` }} />
            <Bar style={{ width: `${width(index) * 100}%`, height: 10, opacity: 0.7 }} />
          </span>
        </div>
      ))}
    </div>
  )
}

/** A data table: a header line and rows of cells, column for column. */
export function TableSkeleton({
  rows = 8,
  columns = 6,
  announce = true,
}: {
  rows?: number
  columns?: number
  /** Off when something around it already says "Loading…". */
  announce?: boolean
}) {
  return (
    <div className="skeleton-block skeleton-table" aria-busy={announce ? true : undefined}>
      {announce && <span className="sr-only">Loading…</span>}
      <div className="skeleton-table__row skeleton-table__row--head" aria-hidden="true">
        {Array.from({ length: columns }, (_, column) => (
          <Bar key={column} style={{ width: `${40 + width(column) * 40}%`, height: 10 }} />
        ))}
      </div>
      {Array.from({ length: rows }, (_, row) => (
        <div key={row} className="skeleton-table__row" aria-hidden="true">
          {Array.from({ length: columns }, (_, column) => (
            <Bar key={column} style={{ width: `${width(row + column) * 90}%` }} />
          ))}
        </div>
      ))}
    </div>
  )
}

/** The calendar: a column of listing names beside a grid of nights. */
export function GridSkeleton({ rows = 6, columns = 21 }: { rows?: number; columns?: number }) {
  return (
    <div className="skeleton-block skeleton-grid" aria-busy="true">
      <span className="sr-only">Loading…</span>
      {Array.from({ length: rows }, (_, row) => (
        <div key={row} className="skeleton-grid__row" aria-hidden="true">
          <span className="stack skeleton-grid__label">
            <Bar style={{ width: `${width(row) * 100}%` }} />
            <Bar style={{ width: `${width(row + 3) * 70}%`, height: 10, opacity: 0.7 }} />
          </span>
          {Array.from({ length: columns }, (_, column) => (
            <span key={column} className="skeleton skeleton-grid__cell" />
          ))}
        </div>
      ))}
    </div>
  )
}

/** A figure still on its way, sized like the number that replaces it. */
export function ValueSkeleton({ width: size = '3ch' }: { width?: string }) {
  return (
    <span className="skeleton skeleton--value" style={{ width: size }} aria-hidden="true" />
  )
}

/**
 * A whole screen on its way: what a route shows while its code downloads.
 *
 * Drawn inside the shell, so the sidebar and the top bar stay where they are
 * and only the page area waits.
 */
export function PageSkeleton() {
  return (
    <div className="page-skeleton" aria-busy="true">
      <span className="sr-only">Loading…</span>
      <div className="page-header" aria-hidden="true">
        <div className="stack" style={{ gap: 10, width: 'min(320px, 60%)' }}>
          <Bar style={{ height: 26, width: '70%' }} />
          <Bar style={{ height: 12, width: '45%', opacity: 0.7 }} />
        </div>
      </div>
      <div className="card" aria-hidden="true">
        <TableSkeleton rows={6} columns={5} announce={false} />
      </div>
    </div>
  )
}
