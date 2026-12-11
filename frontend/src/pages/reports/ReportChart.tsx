import type { ReactNode } from 'react'
import type { Money, ReportColumn, ReportRun, ReportSeries } from '@/api/types'
import { formatPercent } from '@/lib/format'
import { BarRows, type BarRow } from '@/pages/reports/BarRows'
import { ColumnChart, type ColumnBucket } from '@/pages/reports/ColumnChart'
import { Figure, type LegendItem } from '@/pages/reports/Figure'
import type { TipRow } from '@/pages/reports/useMarks'
import { ShareBars, type ShareBar } from '@/pages/reports/ShareBars'
import {
  asText,
  bucketLabel,
  isMoney,
  matchRows,
  moneyLike,
  numberOf,
  renderCell,
  rowIdentity,
} from '@/pages/reports/values'
import {
  BUCKET_NAMES,
  OCCUPANCY_METRICS,
  RATE_METRICS,
  rowSegments,
  sourceName,
  sourceTone,
  tone,
  VIZ,
  type Segment,
  type SeriesSpec,
} from '@/pages/reports/viz'
import { Segmented } from '@/components/Segmented'

/**
 * The chart for a report, chosen for what the report is for (see viz.ts).
 *
 * Every figure drawn comes from the run the table below shows: the chart is a
 * picture of the table, not a second source of numbers. The comparison
 * period is a grey tick at its own figure; where it could not be added up,
 * the chart says so instead of drawing ticks at zero.
 */

type Row = Record<string, unknown>

interface Props {
  run: ReportRun
  /** Drilled into one property or owner: draw the period over time. */
  drilled: boolean
  metric: string
  onMetric: (metric: string) => void
  /** Drill into a row, when the report's rows are something to drill into. */
  onOpen?: (row: Row) => void
}

export function ReportChart({ run, drilled, metric, onMetric, onOpen }: Props) {
  const key = run.report.key
  const viz = VIZ[key]
  const comparing = run.comparison !== undefined && run.comparison.error === undefined

  const ghostLegend: LegendItem[] = comparing && run.comparison
    ? [{ key: 'ghost', label: `${run.comparison.label}`, ghost: true }]
    : []

  if (viz === undefined) return null

  const charts: ReactNode[] = []

  const metricChoice =
    key === 'occupancy' ? (
      <Segmented
        label="Figure to chart"
        value={metric}
        options={OCCUPANCY_METRICS.map((option) => ({ value: option.value, label: option.label }))}
        onChange={onMetric}
      />
    ) : undefined

  // The rows compared: a bar per property, a share per source, a split per
  // tax or person. Drawn over time instead when the rows already are dates.
  const showMain = viz.main !== 'series' && !(drilled && viz.main === 'property-bars')

  if (showMain) {
    charts.push(<MainChart key="main" run={run} metric={metric} ghostLegend={ghostLegend} onOpen={onOpen} aside={drilled ? undefined : metricChoice} />)
  }

  if ((viz.main === 'series' || drilled) && run.series !== undefined) {
    charts.push(
      <SeriesChart
        key="series"
        run={run}
        series={run.series}
        metric={metric}
        ghostLegend={ghostLegend}
        aside={drilled ? metricChoice : undefined}
      />,
    )
  }

  if (key === 'owner_profit_and_loss' && !drilled && run.rows.length > 1) {
    charts.push(<OwnerBars key="owners" run={run} ghostLegend={ghostLegend} onOpen={onOpen} />)
  }

  return <div className="viz-charts">{charts}</div>
}

function columnOf(run: ReportRun, key: string): ReportColumn {
  return run.report.columns.find((column) => column.key === key) ?? { key, label: key, type: 'integer' }
}

function compareRows(run: ReportRun) {
  return matchRows(run.comparison?.rows, run.report.row_key)
}

function ghostRow(run: ReportRun, row: Row): Row | undefined {
  const key = run.report.row_key ?? []
  if (key.length === 0) return undefined

  return compareRows(run).get(rowIdentity(row, key))
}

function comparisonLabel(run: ReportRun): string {
  return run.comparison?.label ?? 'Comparison'
}

function describe(title: string, rows: TipRow[]): string {
  return `${title}: ${rows.map((row) => `${row.label} ${row.value}`).join(', ')}`
}

// ---------------------------------------------------------------------------
// The rows
// ---------------------------------------------------------------------------

function MainChart({
  run,
  metric,
  ghostLegend,
  onOpen,
  aside,
}: {
  run: ReportRun
  metric: string
  ghostLegend: LegendItem[]
  onOpen?: (row: Row) => void
  aside?: ReactNode
}) {
  const viz = VIZ[run.report.key]

  if (viz?.main === 'property-bars') return <PropertyBars run={run} metric={metric} ghostLegend={ghostLegend} onOpen={onOpen} aside={aside} />
  if (viz?.main === 'share') return <SourceShare run={run} />
  if (viz?.main === 'stacked-bars') return <SplitBars run={run} ghostLegend={ghostLegend} />
  if (viz?.main === 'waterfall') return <Waterfall run={run} ghostLegend={ghostLegend} />

  return null
}

/** Occupancy: a bar per property, the portfolio marked, the comparison ticked. */
function PropertyBars({
  run,
  metric,
  ghostLegend,
  onOpen,
  aside,
}: {
  run: ReportRun
  metric: string
  ghostLegend: LegendItem[]
  onOpen?: (row: Row) => void
  aside?: ReactNode
}) {
  const column = columnOf(run, metric)
  const name = run.report.drill?.label ?? 'property_name'
  const rate = RATE_METRICS.has(metric)
  const total = numberOf(run.totals[metric])

  const rows: BarRow[] = run.rows.map((row, index) => {
    const value = numberOf(row[metric]) ?? 0
    const then = ghostRow(run, row)
    const ghost = then === undefined ? null : numberOf(then[metric])
    const title = asText(row[name] ?? `Row ${index + 1}`)
    const tipRows: TipRow[] = [
      { key: 'now', label: column.label, value: renderCell(row[metric], column), tone: tone(1) },
      ...(then !== undefined ? [{ key: 'then', label: comparisonLabel(run), value: renderCell(then[metric], column), ghost: true }] : []),
      ...(rate && total !== null ? [{ key: 'all', label: 'All properties', value: renderCell(run.totals[metric], column) }] : []),
    ]

    return {
      id: rowIdentity(row, run.report.row_key ?? [name]) + index,
      label: title,
      parts: [{ key: 'value', from: 0, to: value, tone: tone(1) }],
      value: renderCell(row[metric], column),
      ghost,
      tip: { title, rows: tipRows },
      description: describe(title, tipRows),
    }
  })

  const legend: LegendItem[] = [
    ...ghostLegend,
    ...(rate && total !== null ? [{ key: 'reference', label: 'All properties', reference: true }] : []),
  ]

  return (
    <Figure title={`${column.label} by property`} legend={legend} aside={aside}>
      <BarRows
        rows={rows}
        label={`${column.label} by property`}
        reference={rate && total !== null ? { value: total, label: `All properties ${renderCell(run.totals[metric], column)}` } : null}
        onOpen={onOpen ? (index) => onOpen(run.rows[index] ?? {}) : undefined}
        openLabel={(row) => `Open ${row.label}`}
      />
    </Figure>
  )
}

/** The source mix: this period's split, and the comparison's under it. */
function SourceShare({ run }: { run: ReportRun }) {
  const revenue = columnOf(run, 'accommodation_revenue')
  const bookings = columnOf(run, 'reservations')

  const bar = (id: string, label: string, rows: Row[]): ShareBar => ({
    id,
    label,
    parts: rows.map((row) => {
      const source = asText(row.source ?? '')
      const share = numberOf(row.share_of_revenue) ?? 0
      const title = sourceName(source)
      const tipRows: TipRow[] = [
        { key: 'share', label: 'Share of revenue', value: formatPercent(share), tone: sourceTone(source) },
        { key: 'revenue', label: revenue.label, value: renderCell(row.accommodation_revenue, revenue) },
        { key: 'bookings', label: bookings.label, value: renderCell(row.reservations, bookings) },
      ]

      return {
        key: source,
        label: title,
        share,
        tone: sourceTone(source),
        dark: sourceTone(source) === tone(4) || sourceTone(source) === tone('muted'),
        tip: { title: `${title} · ${label}`, rows: tipRows },
        description: describe(`${title}, ${label}`, tipRows),
      }
    }),
  })

  const bars = [bar('now', 'This period', run.rows)]
  if (run.comparison?.rows) bars.push(bar('then', run.comparison.label, run.comparison.rows))

  // Every source named once, in the order the blocks run.
  const seen = new Set<string>()
  const legend: LegendItem[] = []
  for (const row of [...run.rows, ...(run.comparison?.rows ?? [])]) {
    const source = asText(row.source ?? '')
    if (seen.has(source)) continue
    seen.add(source)
    legend.push({ key: source, label: sourceName(source), tone: sourceTone(source) })
  }

  return (
    <Figure title="Share of room revenue by source" legend={legend}>
      <ShareBars bars={bars} label="Share of room revenue by source" />
    </Figure>
  )
}

/** Tax by who collected it, or tasks by how they ended: one split bar per row. */
function SplitBars({ run, ghostLegend }: { run: ReportRun; ghostLegend: LegendItem[] }) {
  const housekeeping = run.report.key === 'housekeeping'
  const segments = rowSegments(run.report.key)
  const totalKey = housekeeping ? 'total' : 'total_charged'
  const totalColumn = columnOf(run, totalKey)

  // Each part as the report gave it; "on time" is the completed tasks that
  // were not late, which is how the report's own on-time rate is measured.
  const partValue = (row: Row, key: string): unknown =>
    key === 'on_time' ? (numberOf(row.completed) ?? 0) - (numberOf(row.completed_late) ?? 0) : row[key]

  const rows: BarRow[] = run.rows.map((row, index) => {
    const title = housekeeping
      ? `${asText(row.assignee ?? 'Unassigned')} · ${asText(row.kind ?? '')}`
      : `${asText(row.tax_name ?? 'Tax')}${row.jurisdiction ? ` · ${asText(row.jurisdiction)}` : ''}`
    const then = ghostRow(run, row)

    const values = segments.map((segment) => Math.max(0, numberOf(partValue(row, segment.key)) ?? 0))
    const parts = segments.map((segment, part) => {
      const from = values.slice(0, part).reduce((sum, value) => sum + value, 0)

      return { key: segment.key, from, to: from + (values[part] ?? 0), tone: segment.tone }
    })

    const tipRows: TipRow[] = [
      ...segments.map((segment) => {
        const value = partValue(row, segment.key)
        const column = housekeeping ? { key: segment.key, label: segment.label, type: 'integer' } : columnOf(run, segment.key)

        return { key: segment.key, label: segment.label, value: renderCell(value, column), tone: segment.tone }
      }),
      { key: 'total', label: totalColumn.label, value: renderCell(row[totalKey], totalColumn) },
      ...(then !== undefined
        ? [{ key: 'then', label: `${totalColumn.label}, ${comparisonLabel(run).toLowerCase()}`, value: renderCell(then[totalKey], totalColumn), ghost: true }]
        : []),
    ]

    return {
      id: rowIdentity(row, run.report.row_key ?? []) + index,
      label: title,
      parts,
      value: renderCell(row[totalKey], totalColumn),
      ghost: then === undefined ? null : numberOf(then[totalKey]),
      tip: { title, rows: tipRows },
      description: describe(title, tipRows),
    }
  })

  const title = housekeeping ? 'Tasks by how they ended' : 'Tax by who collected it'

  return (
    <Figure
      title={title}
      legend={[...segments.map((segment) => ({ key: segment.key, label: segment.label, tone: segment.tone })), ...ghostLegend]}
    >
      <BarRows rows={rows} label={title} />
    </Figure>
  )
}

/**
 * An owner's walk from gross to net: what the guests paid, each thing taken
 * off it, and what was left for the owner. "Other" is whatever the statements
 * adjusted beyond the named deductions — adjustments, money the owner
 * collected themselves — so the walk always lands on the net the statements
 * show rather than on a figure computed here.
 */
function Waterfall({ run, ghostLegend }: { run: ReportRun; ghostLegend: LegendItem[] }) {
  const steps = walk(run.totals)
  const then = run.comparison?.totals ? walk(run.comparison.totals) : null
  const gross = run.totals.gross_revenue

  if (steps.length === 0 || !isMoney(gross)) return null

  const rows: BarRow[] = steps.map((step, index) => {
    const ghost = then?.[index]?.end ?? null
    const money = moneyLike(step.amount, gross)
    const value = renderCell(money, { key: step.key, label: step.label, type: 'money' })
    const shown = step.kind === 'deduction' && step.amount > 0 ? `−${value}` : value
    const tipRows: TipRow[] = [
      { key: 'now', label: step.label, value: shown, tone: step.tone },
      ...(then?.[index] !== undefined && then[index]
        ? [{ key: 'then', label: comparisonLabel(run), value: renderCell(moneyLike(then[index].amount, gross), { key: step.key, label: step.label, type: 'money' }), ghost: true }]
        : []),
    ]

    return {
      id: step.key,
      label: step.label,
      parts: [{ key: step.key, from: step.start, to: step.end, tone: step.tone }],
      value: shown,
      ghost,
      tip: { title: step.label, rows: tipRows },
      description: describe(step.label, tipRows),
      emphasis: step.kind === 'total',
    }
  })

  return (
    <Figure
      title="From gross revenue to net due"
      legend={[
        { key: 'total', label: 'Revenue and net due', tone: tone(1) },
        { key: 'deduction', label: 'Taken off', tone: tone(2) },
        ...ghostLegend,
      ]}
    >
      <BarRows rows={rows} label="From gross revenue to net due" />
    </Figure>
  )
}

interface Step {
  key: string
  label: string
  amount: number
  start: number
  end: number
  tone: string
  kind: 'total' | 'deduction'
}

const DEDUCTIONS = [
  ['taxes_collected', 'Tax'],
  ['channel_commission', 'Channel commission'],
  ['payment_fees', 'Payment fees'],
  ['management_fee', 'Management fee'],
  ['expenses_total', 'Expenses'],
] as const

function walk(totals: Row): Step[] {
  const gross = numberOf(totals.gross_revenue)
  const net = numberOf(totals.net_due)

  if (gross === null || net === null) return []

  const steps: Step[] = [{ key: 'gross', label: 'Gross revenue', amount: gross, start: 0, end: gross, tone: tone(1), kind: 'total' }]
  let at = gross

  for (const [key, label] of DEDUCTIONS) {
    const amount = numberOf(totals[key]) ?? 0
    if (amount === 0) continue
    steps.push({ key, label, amount, start: at, end: at - amount, tone: tone(2), kind: 'deduction' })
    at -= amount
  }

  // Whatever else the statements adjusted, so the walk ends on their net.
  const other = net - at
  if (other !== 0) {
    steps.push({ key: 'other', label: 'Adjustments and owner-collected', amount: -other, start: at, end: net, tone: tone(2), kind: 'deduction' })
  }

  steps.push({ key: 'net', label: 'Net due to owner', amount: net, start: 0, end: net, tone: tone(1), kind: 'total' })

  return steps
}

/** Owners side by side by net due, each one a way in. */
function OwnerBars({ run, ghostLegend, onOpen }: { run: ReportRun; ghostLegend: LegendItem[]; onOpen?: (row: Row) => void }) {
  const column = columnOf(run, 'net_due')

  const rows: BarRow[] = run.rows.map((row, index) => {
    const title = asText(row.owner_name ?? `Owner ${index + 1}`)
    const then = ghostRow(run, row)
    const tipRows: TipRow[] = [
      { key: 'now', label: column.label, value: renderCell(row.net_due, column), tone: tone(1) },
      ...(then !== undefined ? [{ key: 'then', label: comparisonLabel(run), value: renderCell(then.net_due, column), ghost: true }] : []),
    ]

    return {
      id: rowIdentity(row, run.report.row_key ?? []) + index,
      label: title,
      parts: [{ key: 'net', from: 0, to: numberOf(row.net_due) ?? 0, tone: tone(1) }],
      value: renderCell(row.net_due, column),
      ghost: then === undefined ? null : numberOf(then.net_due),
      tip: { title, rows: tipRows },
      description: describe(title, tipRows),
    }
  })

  return (
    <Figure title="Net due by owner" legend={ghostLegend}>
      <BarRows
        rows={rows}
        label="Net due by owner"
        onOpen={onOpen ? (index) => onOpen(run.rows[index] ?? {}) : undefined}
        openLabel={(row) => `Open ${row.label}`}
      />
    </Figure>
  )
}

// ---------------------------------------------------------------------------
// Over time
// ---------------------------------------------------------------------------

/** What a series is drawn as: which parts, stacked or side by side, and which column is the whole. */
function drawing(
  spec: SeriesSpec | undefined,
  series: ReportSeries,
  metric: ReportColumn,
): { segments: Segment[]; stacked: boolean; total: string | null } {
  if (spec?.mode === 'metric') {
    return { segments: [{ key: metric.key, label: metric.label, tone: tone(1) }], stacked: false, total: null }
  }

  if (spec?.mode === 'sources') {
    return {
      segments: series.columns.map((column) => ({ key: column.key, label: sourceName(column.key), tone: sourceTone(column.key) })),
      stacked: true,
      total: null,
    }
  }

  return { segments: spec?.segments ?? [], stacked: spec?.mode === 'stacked', total: spec?.total ?? null }
}

function SeriesChart({
  run,
  series,
  metric,
  ghostLegend,
  aside,
}: {
  run: ReportRun
  series: ReportSeries
  metric: string
  ghostLegend: LegendItem[]
  aside?: ReactNode
}) {
  const spec = VIZ[run.report.key]?.series
  const then = run.comparison?.series?.points ?? null
  const label = (key: string) => series.columns.find((column) => column.key === key)
  const columnFor = (key: string): ReportColumn => label(key) ?? { key, label: key, type: 'integer' }

  const { segments, stacked, total } = drawing(spec, series, columnFor(metric))
  const type = columnFor(segments[0]?.key ?? '').type
  // Any amount in the series sets the currency for the axis and for sums.
  const like: Money | null =
    series.points.flatMap((point) => Object.values(point.values)).find((value): value is Money => isMoney(value)) ?? null

  const whole = (values: Record<string, unknown>): number =>
    total !== null
      ? (numberOf(values[total]) ?? 0)
      : segments.reduce((sum, segment) => sum + (numberOf(values[segment.key]) ?? 0), 0)

  const buckets: ColumnBucket[] = series.points.map((point, index) => {
    const previous = then?.[index]
    const title = bucketLabel(point.start, point.end, series.bucket)
    const tipRows: TipRow[] = [
      ...segments.map((segment) => ({
        key: segment.key,
        label: segment.label,
        value: renderCell(point.values[segment.key], columnFor(segment.key)),
        tone: segment.tone,
      })),
      ...(total !== null ? [{ key: 'total', label: columnFor(total).label, value: renderCell(point.values[total], columnFor(total)) }] : []),
      ...(previous !== undefined
        ? stacked
          ? [{ key: 'then', label: `${comparisonLabel(run)} (${bucketLabel(previous.start, previous.end, series.bucket)})`, value: renderCell(stackTotal(previous.values), columnFor(total ?? segments[0]?.key ?? '')), ghost: true }]
          : segments.map((segment) => ({
              key: `then-${segment.key}`,
              label: `${segment.label}, ${comparisonLabel(run).toLowerCase()}`,
              value: renderCell(previous.values[segment.key], columnFor(segment.key)),
              ghost: true,
            }))
        : []),
    ]

    function stackTotal(values: Record<string, unknown>): unknown {
      if (total !== null) return values[total]
      const sum = whole(values)

      return like !== null ? moneyLike(sum, like) : sum
    }

    return {
      id: point.start,
      short: bucketLabel(point.start, point.end, series.bucket, true),
      values: segments.map((segment) => numberOf(point.values[segment.key]) ?? 0),
      ghost:
        previous === undefined
          ? null
          : stacked
            ? [whole(previous.values)]
            : segments.map((segment) => numberOf(previous.values[segment.key])),
      tip: { title, rows: tipRows },
      description: describe(title, tipRows),
    }
  })

  const title = spec?.mode === 'metric' ? `${columnFor(metric).label}, ${BUCKET_NAMES[series.bucket].toLowerCase()}` : `${run.report.name}, ${BUCKET_NAMES[series.bucket].toLowerCase()}`
  const legend: LegendItem[] = [
    ...(segments.length > 1 ? segments.map((segment) => ({ key: segment.key, label: segment.label, tone: segment.tone })) : []),
    ...(then !== null ? ghostLegend : []),
  ]

  return (
    <Figure
      title={title}
      legend={legend}
      aside={aside}
      caption={then !== null && run.comparison ? `Grey ticks: ${run.comparison.label.toLowerCase()}, lined up ${series.bucket} for ${series.bucket}.` : undefined}
    >
      <ColumnChart buckets={buckets} segments={segments} stacked={stacked} type={type} like={like} label={title} />
    </Figure>
  )
}
