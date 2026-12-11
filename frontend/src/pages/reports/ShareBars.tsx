import { formatPercent } from '@/lib/format'
import { useMarks, type Tip } from '@/pages/reports/useMarks'

/**
 * One whole split into its parts: room revenue by booking source.
 *
 * A tall bar per period, each part its own block with its share printed on it
 * where it fits, rather than a donut: blocks laid along one line are easier to
 * compare than angles, and the comparison period's bar sits directly under
 * this one on the same scale. A part too narrow for its figure prints none;
 * the tooltip, the legend and the table still give it.
 */

export interface SharePart {
  key: string
  label: string
  /** Its share of the whole, as a percentage. */
  share: number
  tone: string
  /** Whether its fill is light enough to need dark text on it. */
  dark?: boolean
  tip: Tip
  description: string
}

export interface ShareBar {
  id: string
  label: string
  parts: SharePart[]
}

export function ShareBars({ bars, label }: { bars: ShareBar[]; label: string }) {
  return (
    <div className="viz-share" role="group" aria-label={label}>
      {bars.map((bar) => (
        <ShareRow key={bar.id} bar={bar} />
      ))}
    </div>
  )
}

function ShareRow({ bar }: { bar: ShareBar }) {
  const parts = bar.parts.filter((part) => part.share > 0)
  const { wrapRef, markProps, tooltip } = useMarks({
    count: parts.length,
    tip: (index) => parts[index]?.tip ?? { title: '', rows: [] },
  })

  return (
    <div className="viz-share__row" ref={wrapRef}>
      <div className="viz-share__label">{bar.label}</div>
      <div className="viz-share__bar">
        {parts.map((part, index) => (
          <div
            key={part.key}
            className={`viz-share__part${part.dark ? ' viz-share__part--dark' : ''}`}
            style={{ flexGrow: part.share, flexBasis: 0, background: part.tone }}
            role="img"
            aria-label={part.description}
            {...markProps(index)}
          >
            {part.share >= 9 && <span className="viz-share__figure">{formatPercent(part.share)}</span>}
          </div>
        ))}
      </div>
      {tooltip}
    </div>
  )
}
