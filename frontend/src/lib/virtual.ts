import { useLayoutEffect, useState, type RefObject } from 'react'
import { observeElementRect, useWindowVirtualizer, type Virtualizer } from '@tanstack/react-virtual'

/**
 * Drawing only the rows on screen.
 *
 * A list of a few hundred threads, or a calendar of a hundred listings by sixty
 * nights, is thousands of elements the browser lays out and React compares on
 * every refetch, though a screen shows a dozen rows of it. These helpers keep
 * what is drawn to what can be seen, plus a margin either side so a quick
 * scroll does not show blank space.
 */

/**
 * How tall a list is taken to be while it has no size of its own: before the
 * browser has laid it out, or where it never does (a test's document). Without
 * this a list with no height draws no rows at all, which in a browser is a
 * blank first frame and in a test is an empty inbox.
 */
const UNMEASURED_HEIGHT = 900

/** Watches a scrolling element's size, assuming one before it has any. */
export function observeRectOrAssume<T extends Element>(
  instance: Virtualizer<T, Element>,
  callback: (rect: { width: number; height: number }) => void,
) {
  return observeElementRect(instance, (rect) =>
    callback(rect.height === 0 && rect.width === 0 ? { width: 0, height: UNMEASURED_HEIGHT } : rect),
  )
}

interface WindowRowsOptions {
  count: number
  /** A row's height before it has been measured. */
  estimate: number
  /** Keeps a measured height with its row when the list above it changes. */
  getKey: (index: number) => string | number
  overscan?: number
}

/**
 * Table rows scrolled by the page itself, with spacer rows standing in for the
 * ones off screen.
 *
 * Spacers rather than positioned rows so the table stays a table: columns keep
 * sizing to their content, the sticky first column still sticks, and the
 * header stays the header. Each drawn row is measured, so rows of different
 * heights are fine.
 *
 * `anchor` is the table's `<tbody>`, or the element holding rows of cards.
 * Where it starts on the page is read when the rows change and whenever the
 * page changes size, since filters and notes above it come and go.
 */
export function useWindowRows(
  anchor: RefObject<HTMLElement | null>,
  { count, estimate, getKey, overscan = 8 }: WindowRowsOptions,
) {
  const [offset, setOffset] = useState(0)

  useLayoutEffect(() => {
    const element = anchor.current
    if (element === null) return

    const place = () => {
      const top = Math.round(element.getBoundingClientRect().top + window.scrollY)
      setOffset((current) => (current === top ? current : top))
    }

    place()
    if (typeof ResizeObserver === 'undefined') return

    const observer = new ResizeObserver(place)
    observer.observe(document.body)

    return () => observer.disconnect()
  }, [anchor, count])

  const virtualizer = useWindowVirtualizer({
    count,
    estimateSize: () => estimate,
    getItemKey: getKey,
    overscan,
    scrollMargin: offset,
  })

  const rows = virtualizer.getVirtualItems()
  const first = rows[0]
  const last = rows[rows.length - 1]

  return {
    rows,
    /** Height of the rows above the drawn ones. */
    before: first === undefined ? 0 : first.start - offset,
    /** Height of the rows below the drawn ones. */
    after: last === undefined ? 0 : Math.max(0, virtualizer.getTotalSize() - (last.end - offset)),
    measure: virtualizer.measureElement,
  }
}
