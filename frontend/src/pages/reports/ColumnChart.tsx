import type { Money } from '@/api/types'
import { useMarks, useWidth, type Tip } from '@/pages/reports/useMarks'
import { formatAxis, niceScale } from '@/pages/reports/values'
import type { Segment } from '@/pages/reports/viz'

/**
 * Columns over time: one per day, week or month.
 *
 * Stacked when the parts make a whole (net, fees and refunds make what was
 * captured), side by side when they are two figures to set against each other
 * (arrivals and departures). The comparison period is a grey tick at its own
 * figure on each column, lined up bucket for bucket: the third week of this
 * period over the third week of the last.
 *
 * Drawn at its measured width rather than scaled, so the axis text stays
 * readable on a phone, with a 2px gap of card colour between touching parts
 * and rounded ends only where a column ends.
 */

export interface ColumnBucket {
  id: string
  /** The axis label: "3 Dec", "Dec". */
  short: string
  /** One value per segment, in segment order. */
  values: number[]
  /** The comparison: one tick per segment when side by side, one at the whole when stacked. */
  ghost: (number | null)[] | null
  tip: Tip
  description: string
}

const HEIGHT = 200
const TOP = 10
const BOTTOM = 24
const RIGHT = 6

export function ColumnChart({
  buckets,
  segments,
  stacked,
  type,
  like,
  label,
}: {
  buckets: ColumnBucket[]
  segments: Segment[]
  stacked: boolean
  type: string
  like: Money | null
  label: string
}) {
  const { ref, width } = useWidth()
  const { wrapRef, markProps, tooltip, active } = useMarks({
    count: buckets.length,
    tip: (index) => buckets[index]?.tip ?? { title: '', rows: [] },
  })

  // Negative parts (refunds outrunning a day's takings) are drawn from zero
  // up to nothing rather than below the axis; the tooltip and the table carry
  // the exact figure.
  const heights = buckets.map((bucket) => bucket.values.map((value) => Math.max(0, value)))
  const peaks = heights.map((values, index) => {
    const ghosts = (buckets[index]?.ghost ?? []).map((value) => value ?? 0)

    return Math.max(stacked ? values.reduce((sum, value) => sum + value, 0) : Math.max(0, ...values), ...ghosts, 0)
  })

  const [max, ticks] = niceScale(Math.max(0, ...peaks), type === 'integer')

  const axisWidth = Math.max(30, ...ticks.map((tick) => formatAxis(tick, type, like).length * 7 + 12))
  const plot = Math.max(80, width - axisWidth - RIGHT)
  const band = buckets.length > 0 ? plot / buckets.length : plot
  const groups = stacked ? 1 : Math.max(1, segments.length)
  const column = Math.max(2, Math.min(stacked ? 24 : 14, (band * 0.72 - 2 * (groups - 1)) / groups))
  const groupWidth = column * groups + 2 * (groups - 1)
  const y = (value: number) => TOP + (HEIGHT - TOP - BOTTOM) * (1 - value / max)

  // Enough labels to read, never so many that they touch.
  const every = Math.max(1, Math.ceil(buckets.length / Math.max(1, Math.floor(plot / 52))))

  return (
    <div className="viz-columns" ref={ref}>
      <div className="viz-columns__frame" ref={wrapRef}>
        <svg width={width} height={HEIGHT} role="group" aria-label={label} className="viz-columns__svg">
          {ticks.map((tick) => (
            <g key={tick} aria-hidden="true">
              <line
                x1={axisWidth}
                x2={width - RIGHT}
                y1={y(tick)}
                y2={y(tick)}
                className={tick === 0 ? 'viz-axis__base' : 'viz-axis__grid'}
              />
              <text x={axisWidth - 6} y={y(tick)} dy="0.32em" textAnchor="end" className="viz-axis__tick">
                {formatAxis(tick, type, like)}
              </text>
            </g>
          ))}

          {buckets.map((bucket, index) => {
            const centre = axisWidth + band * index + band / 2
            const left = centre - groupWidth / 2
            const parts = heights[index] ?? []
            // Where each part of a stack starts: the sum of the parts under it.
            const starts = parts.map((_, part) => parts.slice(0, part).reduce((sum, value) => sum + value, 0))

            return (
              <g
                key={bucket.id}
                className="viz-columns__bucket"
                role="img"
                aria-label={bucket.description}
                {...markProps(index)}
              >
                <rect
                  x={axisWidth + band * index}
                  y={TOP}
                  width={band}
                  height={HEIGHT - TOP - BOTTOM}
                  className={active === index ? 'viz-columns__hit viz-columns__hit--active' : 'viz-columns__hit'}
                />

                {segments.map((segment, part) => {
                  const value = parts[part] ?? 0
                  const x = stacked ? left : left + part * (column + 2)
                  const from = stacked ? (starts[part] ?? 0) : 0
                  const to = from + value

                  // The part a stack ends on gets the rounded end; the 2px
                  // gap between parts is the card showing through.
                  const last = !stacked || parts.slice(part + 1).every((rest) => rest <= 0)
                  const top = y(to)
                  const bottom = y(from) - (stacked && from > 0 ? 2 : 0)

                  return value > 0 && bottom - top > 0 ? (
                    <path
                      key={segment.key}
                      d={columnPath(x, top, column, bottom - top, last ? 4 : 0)}
                      style={{ fill: segment.tone }}
                    />
                  ) : null
                })}

                {(bucket.ghost ?? []).map((value, part) => {
                  if (value === null) return null

                  const x = stacked ? left : left + part * (column + 2)
                  // Wider than its column where there is room; side by side
                  // and narrow, no wider, or the ticks run into one line.
                  const reach = stacked ? 3 : Math.min(3, Math.max(0, (band - groupWidth) / 4))

                  return (
                    <line
                      key={`ghost-${segments[part]?.key ?? part}`}
                      x1={x - reach}
                      x2={x + column + reach}
                      y1={y(Math.max(0, value))}
                      y2={y(Math.max(0, value))}
                      className="viz-columns__ghost"
                    />
                  )
                })}

                {index % every === 0 && (
                  <text x={centre} y={HEIGHT - 6} textAnchor="middle" className="viz-axis__tick" aria-hidden="true">
                    {bucket.short}
                  </text>
                )}
              </g>
            )
          })}
        </svg>
        {tooltip}
      </div>
    </div>
  )
}

/** A column with its top corners rounded, square where it meets the axis. */
function columnPath(x: number, y: number, width: number, height: number, radius: number): string {
  const r = Math.min(radius, width / 2, height)

  return [
    `M${x},${y + height}`,
    `V${y + r}`,
    r > 0 ? `Q${x},${y} ${x + r},${y}` : '',
    `H${x + width - r}`,
    r > 0 ? `Q${x + width},${y} ${x + width},${y + r}` : '',
    `V${y + height}`,
    'Z',
  ].join(' ')
}
