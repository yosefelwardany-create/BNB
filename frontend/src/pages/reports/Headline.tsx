import type { ReportColumn, ReportRun } from '@/api/types'
import { DeltaLine } from '@/pages/reports/ReportTable'
import { deltaOf, renderCell } from '@/pages/reports/values'
import { VIZ } from '@/pages/reports/viz'

/**
 * The few figures a report leads with, from its totals row, each with its
 * change on the comparison period. The same numbers as the totals row under
 * the chart, in large type, so the answer to "how did we do" is the first
 * thing on the screen.
 */
export function Headline({ run }: { run: ReportRun }) {
  const specs = VIZ[run.report.key]?.headline ?? []
  const comparison = run.comparison !== undefined && run.comparison.error === undefined ? run.comparison : null

  if (specs.length === 0) return null

  return (
    <div className="report-kpis">
      {specs.map((spec) => {
        const column: ReportColumn =
          spec.from === 'meta'
            ? { key: spec.key, label: spec.label ?? spec.key, type: spec.type ?? 'integer' }
            : (run.report.columns.find((candidate) => candidate.key === spec.key) ?? {
                key: spec.key,
                label: spec.label ?? spec.key,
                type: spec.type ?? 'integer',
              })
        const source = spec.from === 'meta' ? run.meta : run.totals
        const before = spec.from === 'meta' ? comparison?.meta : comparison?.totals
        const better = spec.better ?? run.report.directions?.[spec.key]

        return (
          <div key={spec.key} className="report-kpi">
            <div className="stat__label">{column.label}</div>
            <div className="report-kpi__value">{renderCell(source[spec.key], column)}</div>
            {comparison !== null && before !== undefined && before !== null && (
              <DeltaLine delta={deltaOf(source[spec.key], before[spec.key], column, better)} />
            )}
          </div>
        )
      })}
    </div>
  )
}
