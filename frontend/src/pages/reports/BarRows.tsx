import { useMarks, type Tip } from '@/pages/reports/useMarks'

/**
 * Horizontal bars, one row per thing being compared.
 *
 * The same shape draws three charts: a plain bar (occupancy per property), a
 * bar split into parts (tax by who collected it, tasks by how they ended),
 * and a floating bar (each step of an owner's walk from gross to net). Rows
 * are laid out as text and boxes rather than one drawing, so a long property
 * name wraps instead of being cut off, and on a phone the name sits over its
 * bar rather than squeezing it.
 *
 * The comparison period is a grey tick across each bar at its own figure,
 * and a reference — the portfolio's own occupancy, say — a dashed line
 * through every row.
 */

export interface BarPart {
  key: string
  from: number
  to: number
  tone: string
}

export interface BarRow {
  id: string
  label: string
  parts: BarPart[]
  /** The one figure printed at the end of the bar. */
  value: string
  /** The comparison period's figure, drawn as a tick. */
  ghost?: number | null
  tip: Tip
  /** Everything the tooltip says, for a screen reader. */
  description: string
  /** A total row, such as an owner's net due, drawn in the accent of the walk. */
  emphasis?: boolean
}

export function BarRows({
  rows,
  label,
  reference,
  onOpen,
  openLabel,
}: {
  rows: BarRow[]
  label: string
  reference?: { value: number; label: string } | null
  onOpen?: (index: number) => void
  /** "Open Casa das Flores", for the row's accessible name. */
  openLabel?: (row: BarRow) => string
}) {
  const { wrapRef, markProps, tooltip } = useMarks({
    count: rows.length,
    tip: (index) => rows[index]?.tip ?? { title: '', rows: [] },
    onOpen,
  })

  const values = rows.flatMap((row) => [
    ...row.parts.flatMap((part) => [part.from, part.to]),
    row.ghost ?? 0,
  ])
  if (reference) values.push(reference.value)

  // Zero is always on the scale: a bar that starts anywhere else draws a
  // difference as if it were the whole.
  const low = Math.min(0, ...values)
  const high = Math.max(0, ...values)
  const span = high - low || 1
  const at = (value: number) => `${((value - low) / span) * 100}%`

  return (
    <div className="viz-bars" ref={wrapRef} role="group" aria-label={label}>
      {reference && (
        <div className="viz-bars__reference-row" aria-hidden="true">
          <span />
          <span className="viz-bars__reference-name" style={{ left: at(reference.value) }}>
            {reference.label}
          </span>
        </div>
      )}

      {rows.map((row, index) => (
        <div
          key={row.id}
          className={`viz-bars__row${onOpen ? ' viz-bars__row--open' : ''}${row.emphasis ? ' viz-bars__row--emphasis' : ''}`}
          role={onOpen ? 'button' : 'img'}
          aria-label={onOpen && openLabel ? `${row.description}. ${openLabel(row)}` : row.description}
          {...markProps(index)}
        >
          <span className="viz-bars__label">{row.label}</span>
          <span className="viz-bars__track">
            {low < 0 && <span className="viz-bars__zero" style={{ left: at(0) }} />}
            {row.parts.map((part, partIndex) => {
              const start = Math.min(part.from, part.to)
              const end = Math.max(part.from, part.to)

              return end - start > 0 ? (
                <span
                  key={part.key}
                  className={`viz-bars__bar${partIndex === row.parts.length - 1 ? ' viz-bars__bar--end' : ''}`}
                  style={{ left: at(start), width: `${((end - start) / span) * 100}%`, background: part.tone }}
                />
              ) : null
            })}
            {reference && <span className="viz-bars__reference" style={{ left: at(reference.value) }} />}
            {row.ghost !== undefined && row.ghost !== null && (
              <span className="viz-bars__ghost" style={{ left: at(row.ghost) }} />
            )}
          </span>
          <span className="viz-bars__value">{row.value}</span>
        </div>
      ))}

      {tooltip}
    </div>
  )
}
