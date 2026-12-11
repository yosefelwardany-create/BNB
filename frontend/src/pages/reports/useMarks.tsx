import { useCallback, useEffect, useRef, useState, type KeyboardEvent, type PointerEvent } from 'react'
import { Tooltip } from '@/pages/reports/Figure'

/**
 * How a chart answers the reader: hover, focus and tap.
 *
 * Every mark (a bar, a column, a slice of a share bar) is one stop in a
 * roving tab order: Tab reaches the chart once, the arrow keys move along it,
 * and focus shows the same tooltip a mouse shows on hover. On a phone the
 * first tap shows the figures and a second tap on the same mark drills in,
 * because a finger has no hover and a chart that navigated on the first touch
 * would never show its numbers.
 *
 * The tooltip only repeats what the table under the chart already says. It
 * is there to save a reader running a finger along a row, never as the only
 * place a figure can be found.
 */

export interface TipRow {
  key: string
  label: string
  value: string
  /** The CSS colour of the series this row belongs to, drawn as a short line. */
  tone?: string
  /** A comparison figure, drawn as the grey tick the chart uses for it. */
  ghost?: boolean
}

export interface Tip {
  title: string
  rows: TipRow[]
}

interface Options {
  count: number
  tip: (index: number) => Tip
  /** Drill into a mark, when marks are something to drill into. */
  onOpen?: (index: number) => void
}

export function useMarks({ count, tip, onOpen }: Options) {
  const [active, setActive] = useState<number | null>(null)
  const [stop, setStop] = useState(0)
  const [anchor, setAnchor] = useState({ x: 0, y: 0, frame: 0 })
  const [touch, setTouch] = useState(false)

  const wrap = useRef<HTMLDivElement>(null)
  const marks = useRef<(Element | null)[]>([])
  const armed = useRef<number | null>(null)
  // What the last press came from: read when the click arrives, which can be
  // before a state update from the press has rendered.
  const pointer = useRef('mouse')

  // A redraw with fewer marks (another period, another report) must not
  // leave the tab stop or the tooltip on a mark that is gone.
  const current = stop < count ? stop : 0
  const shown = active !== null && active < count ? active : null

  const show = useCallback((index: number, event?: PointerEvent) => {
    const frame = wrap.current?.getBoundingClientRect()
    const mark = marks.current[index]?.getBoundingClientRect()

    if (frame !== undefined) {
      if (event !== undefined && event.pointerType === 'mouse') {
        setAnchor({ x: event.clientX - frame.left, y: event.clientY - frame.top, frame: frame.width })
      } else if (mark !== undefined) {
        setAnchor({ x: mark.left + mark.width / 2 - frame.left, y: mark.top - frame.top, frame: frame.width })
      }
    }

    setActive(index)
  }, [])

  const hide = useCallback(() => {
    setActive(null)
    armed.current = null
  }, [])

  function move(from: number, step: number) {
    const next = Math.max(0, Math.min(count - 1, from + step))
    setStop(next)
    ;(marks.current[next] as HTMLElement | SVGElement | null)?.focus()
  }

  function markProps(index: number) {
    return {
      ref: (element: Element | null) => {
        marks.current[index] = element
      },
      tabIndex: index === current ? 0 : -1,
      'data-active': shown === index ? 'true' : undefined,
      onPointerDown: (event: PointerEvent) => {
        pointer.current = event.pointerType
        setTouch(event.pointerType === 'touch')
      },
      onPointerEnter: (event: PointerEvent) => {
        if (event.pointerType === 'mouse') show(index, event)
      },
      onPointerMove: (event: PointerEvent) => {
        if (event.pointerType === 'mouse') show(index, event)
      },
      onPointerLeave: (event: PointerEvent) => {
        if (event.pointerType === 'mouse') hide()
      },
      onFocus: () => {
        setStop(index)
        show(index)
      },
      onBlur: hide,
      onClick: () => {
        if (pointer.current === 'touch' && armed.current !== index) {
          // A finger: the first tap shows the figures.
          armed.current = index
          show(index)
          return
        }

        armed.current = null
        onOpen?.(index)
      },
      onKeyDown: (event: KeyboardEvent) => {
        const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[event.key]

        if (step !== undefined) {
          event.preventDefault()
          move(index, step)
        } else if (event.key === 'Home' || event.key === 'End') {
          event.preventDefault()
          move(event.key === 'Home' ? 0 : count - 1, 0)
        } else if ((event.key === 'Enter' || event.key === ' ') && onOpen) {
          event.preventDefault()
          onOpen(index)
        } else if (event.key === 'Escape') {
          hide()
        }
      },
    }
  }

  const hint = onOpen === undefined ? null : touch ? 'Tap again to drill in' : 'Click or press Enter to drill in'

  const tooltip =
    shown === null ? null : <Tooltip tip={tip(shown)} anchor={anchor} hint={hint} />

  return { wrapRef: wrap, markProps, tooltip, active: shown }
}

/**
 * A chart's width, measured, so it is drawn at the size it is shown rather
 * than scaled — scaled SVG shrinks its own text to nothing on a phone.
 */
export function useWidth(fallback = 640) {
  const ref = useRef<HTMLDivElement>(null)
  const [width, setWidth] = useState(fallback)

  useEffect(() => {
    const element = ref.current
    if (!element || typeof ResizeObserver === 'undefined') return

    const observer = new ResizeObserver(([entry]) => {
      const next = Math.round(entry?.contentRect.width ?? 0)
      if (next > 0) setWidth(next)
    })

    observer.observe(element)

    return () => observer.disconnect()
  }, [])

  return { ref, width }
}
