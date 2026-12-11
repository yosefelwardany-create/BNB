import { useId, type ReactNode } from 'react'
import type { Tip } from '@/pages/reports/useMarks'

/**
 * The frame every report chart sits in: a title, a legend, and what the chart
 * is compared with.
 */

export interface LegendItem {
  key: string
  label: string
  tone?: string
  /** The comparison's grey tick, rather than a series swatch. */
  ghost?: boolean
  /** A dashed reference line, such as the portfolio's figure. */
  reference?: boolean
}

/** Which colour is which. Text in text colours; the swatch beside it carries the identity. */
export function Legend({ items }: { items: LegendItem[] }) {
  if (items.length === 0) return null

  return (
    <ul className="viz-legend">
      {items.map((item) => (
        <li key={item.key} className="viz-legend__item">
          <span
            aria-hidden="true"
            className={
              item.ghost
                ? 'viz-legend__key viz-legend__key--ghost'
                : item.reference
                  ? 'viz-legend__key viz-legend__key--reference'
                  : 'viz-legend__key'
            }
            style={item.tone !== undefined ? { background: item.tone } : undefined}
          />
          {item.label}
        </li>
      ))}
    </ul>
  )
}

/** The figure a chart sits in: a title, the legend, and what it is compared with. */
export function Figure({
  title,
  legend,
  caption,
  children,
  aside,
}: {
  title: string
  legend?: LegendItem[]
  caption?: ReactNode
  children: ReactNode
  aside?: ReactNode
}) {
  // Named by its title alone: the controls beside the title are not part of
  // the chart's name, and the caption under it is its caption.
  const id = useId()

  return (
    <figure className="viz-figure" aria-labelledby={id}>
      <div className="viz-figure__head">
        <div id={id} className="viz-figure__title">
          {title}
        </div>
        {aside}
      </div>
      {legend !== undefined && <Legend items={legend} />}
      {children}
      {caption !== undefined && <figcaption className="viz-figure__caption">{caption}</figcaption>}
    </figure>
  )
}

/**
 * The tooltip itself. Values lead and are strong; labels follow. Hidden from
 * assistive technology, which already heard the same figures as the mark's
 * name when focus reached it.
 */
export function Tooltip({
  tip,
  anchor,
  hint,
}: {
  tip: Tip
  anchor: { x: number; y: number; frame: number }
  hint: string | null
}) {
  // Kept inside the chart: a tooltip that runs off the side of a phone is
  // a tooltip nobody can read.
  const half = 110
  const x =
    anchor.frame > half * 2 ? Math.max(half, Math.min(anchor.frame - half, anchor.x)) : anchor.frame / 2

  return (
    <div className="viz-tip" style={{ left: x, top: anchor.y }} aria-hidden="true" data-testid="chart-tooltip">
      <div className="viz-tip__title">{tip.title}</div>
      {tip.rows.map((row) => (
        <div key={row.key} className={row.ghost ? 'viz-tip__row viz-tip__row--ghost' : 'viz-tip__row'}>
          <span
            className={row.ghost ? 'viz-tip__key viz-tip__key--ghost' : 'viz-tip__key'}
            style={row.tone !== undefined ? { background: row.tone } : undefined}
          />
          <strong className="viz-tip__value">{row.value}</strong>
          <span className="viz-tip__label">{row.label}</span>
        </div>
      ))}
      {hint !== null && <div className="viz-tip__hint">{hint}</div>}
    </div>
  )
}
