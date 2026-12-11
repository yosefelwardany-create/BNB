import type { ReportColumn, ReportRun, ReportSeries } from '@/api/types'
import { asText, bucketLabel, deltaOf, isNumeric, matchRows, renderCell, rowIdentity, type Delta } from '@/pages/reports/values'
import { BUCKET_NAMES, sourceName } from '@/pages/reports/viz'

/**
 * The report as a table: every figure the chart draws, as text.
 *
 * This is the chart's accessible twin and the thing somebody copies into an
 * email, so it keeps the report's own columns and totals exactly. When the
 * report is compared, each figure gains a line under it: the change, absolute
 * and relative, marked good or bad for that column by an arrow and a word as
 * well as a colour. Rows that are a way in (a property, an owner) open on a
 * click or on Enter.
 */

type Row = Record<string, unknown>

export function ReportTable({
  run,
  onOpen,
}: {
  run: ReportRun
  onOpen?: (row: Row) => void
}) {
  const columns = run.report.columns
  const comparison = run.comparison !== undefined && run.comparison.error === undefined ? run.comparison : null
  const key = run.report.row_key ?? []
  const matched = matchRows(comparison?.rows, key)
  const directions = run.report.directions ?? {}
  const drill = run.report.drill ?? null
  const opens = (row: Row) => onOpen !== undefined && drill !== null && row[drill.field] !== null && row[drill.field] !== undefined

  return (
    <div className="table-wrap">
      <table className="data report-table">
        <thead>
          <tr>
            {columns.map((column) => (
              <th key={column.key} className={isNumeric(column) ? 'numeric' : undefined}>
                {column.label}
              </th>
            ))}
          </tr>
        </thead>

        <tbody>
          {run.rows.map((row, index) => {
            const then = key.length > 0 ? matched.get(rowIdentity(row, key)) : undefined
            const open = opens(row)
            const name = drill !== null ? asText(row[drill.label] ?? '') : ''

            return (
              <tr
                key={index}
                className={open ? 'report-table__row--open' : undefined}
                tabIndex={open ? 0 : undefined}
                aria-label={open ? `Open ${name}` : undefined}
                onClick={open ? () => onOpen?.(row) : undefined}
                onKeyDown={
                  open
                    ? (event) => {
                        if (event.key === 'Enter' || event.key === ' ') {
                          event.preventDefault()
                          onOpen?.(row)
                        }
                      }
                    : undefined
                }
              >
                {columns.map((column, columnIndex) => (
                  <td key={column.key} className={isNumeric(column) ? 'numeric' : undefined}>
                    {open && columnIndex === 0 ? <span className="report-table__open">{renderCell(row[column.key], column)}</span> : renderCell(row[column.key], column)}
                    {comparison !== null && key.length > 0 && isNumeric(column) && (
                      <DeltaLine delta={then === undefined ? null : deltaOf(row[column.key], then[column.key], column, directions[column.key])} missing={then === undefined} />
                    )}
                  </td>
                ))}
              </tr>
            )
          })}
        </tbody>

        {/* Totals belong to the report, not to a sum computed here over the
            page that happens to be loaded. */}
        {Object.keys(run.totals).length > 0 && (
          <tfoot>
            <tr>
              {columns.map((column, index) => (
                <td key={column.key} className={isNumeric(column) ? 'numeric strong' : 'strong'}>
                  {column.key in run.totals ? renderCell(run.totals[column.key], column) : index === 0 ? 'Total' : ''}
                  {comparison?.totals && isNumeric(column) && column.key in run.totals && (
                    <DeltaLine delta={deltaOf(run.totals[column.key], comparison.totals[column.key], column, directions[column.key])} />
                  )}
                </td>
              ))}
            </tr>
          </tfoot>
        )}
      </table>
    </div>
  )
}

/** The change on one figure: "▲ +12.5% (+€340.00)", or that there was nothing to compare with. */
export function DeltaLine({ delta, missing = false }: { delta: Delta | null; missing?: boolean }) {
  if (delta === null) {
    return missing ? <span className="delta delta--neutral">not in the comparison</span> : null
  }

  const arrow = delta.direction === 'up' ? '▲' : delta.direction === 'down' ? '▼' : '='

  return (
    <span className={`delta delta--${delta.tone}`} title={delta.label}>
      <span aria-hidden="true">
        {arrow} {delta.relative}
        {delta.direction !== 'flat' && <span className="delta__absolute"> ({delta.absolute})</span>}
      </span>
      <span className="sr-only">{delta.label}</span>
    </span>
  )
}

/**
 * The period over time as text: the drill-in chart's twin. Folded away by
 * default because it is long, and a disclosure a screen reader can open.
 * Each bucket carries its change on the same bucket of the comparison.
 */
export function SeriesTable({ run, series }: { run: ReportRun; series: ReportSeries }) {
  const before = run.comparison?.series?.points ?? null
  const directions = run.report.directions ?? {}
  const columns: ReportColumn[] = series.columns.map((column) =>
    run.report.key === 'source_mix' ? { ...column, label: sourceName(column.label) } : column,
  )

  return (
    <details className="report-series">
      <summary>{BUCKET_NAMES[series.bucket]}: the figures behind the chart</summary>
      <div className="table-wrap">
        <table className="data report-table">
          <thead>
            <tr>
              <th>{series.bucket === 'day' ? 'Day' : series.bucket === 'week' ? 'Week' : 'Month'}</th>
              {columns.map((column) => (
                <th key={column.key} className={isNumeric(column) ? 'numeric' : undefined}>
                  {column.label}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {series.points.map((point, index) => (
              <tr key={point.start}>
                <td>{bucketLabel(point.start, point.end, series.bucket)}</td>
                {columns.map((column) => (
                  <td key={column.key} className={isNumeric(column) ? 'numeric' : undefined}>
                    {renderCell(point.values[column.key], column)}
                    {before?.[index] !== undefined && isNumeric(column) && (
                      <DeltaLine delta={deltaOf(point.values[column.key], before[index]?.values[column.key], column, directions[column.key])} />
                    )}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </details>
  )
}
