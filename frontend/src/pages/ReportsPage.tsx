import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { ArrowLeft } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import { FRESH } from '@/api/queries'
import type { ReportDefinition, ReportRun } from '@/api/types'
import { NewBadge } from '@/components/NewBadge'
import { QueryState } from '@/components/QueryState'
import { ReportSchedules } from '@/components/ReportSchedules'
import { formatDateRange, formatNumber } from '@/lib/format'
import { useAuth } from '@/lib/auth'
import { propertyOptionsQuery } from '@/lib/options'
import { Headline } from '@/pages/reports/Headline'
import { ReportChart } from '@/pages/reports/ReportChart'
import { COMPARISONS, PERIODS, useReportView, type CompareChoice } from '@/pages/reports/reportView'
import { ReportTable, SeriesTable } from '@/pages/reports/ReportTable'
import { OCCUPANCY_METRICS, VIZ } from '@/pages/reports/viz'

/**
 * Reports.
 *
 * The catalogue is whatever the server says this user may run — it is filtered
 * there, not here, so a report nobody is allowed to open never appears and
 * then refuses.
 *
 * Column types come from the report itself, so a money column is formatted as
 * money and a percentage as a percentage without this screen keeping its own
 * list of which is which and drifting from it.
 *
 * Each report is drawn as a chart chosen for what it is for, with the table
 * beneath it as its text twin. A report can be compared with another period —
 * the server runs the same report again over that period, so a change is the
 * business changing and never two ways of doing the sums — and drilled into: a
 * property or an owner, the same report filtered to it, drawn over time. All
 * of it lives in the address, so a view can be shared and survives a reload.
 */
export function ReportsPage() {
  const { can } = useAuth()

  const [view, setView] = useReportView()
  const [exporting, setExporting] = useState(false)
  const [exportError, setExportError] = useState<string | null>(null)

  const catalogue = useQuery({
    queryKey: ['reports'],
    queryFn: () => api.get<{ data: ReportDefinition[] }>('reports'),
    // The catalogue of reports is fixed by the release, not by anybody's work.
    staleTime: FRESH.reference,
  })

  const reports = catalogue.data?.data ?? []
  const definition = reports.find((report) => report.key === view.report) ?? reports[0] ?? null
  const activeKey = definition?.key ?? null

  const byProperty = definition !== null && definition.by_property !== false
  const drill = definition?.drill ?? null
  const property = byProperty ? view.property : null
  const drillValue = drill !== null && drill.param !== 'property_ids' ? view.drill : null
  const drilled = property !== null || drillValue !== null
  const viz = activeKey !== null ? VIZ[activeKey] : undefined
  const metric = OCCUPANCY_METRICS.some((option) => option.value === view.metric)
    ? (view.metric as string)
    : 'occupancy_rate'

  // The filters, as the server takes them. A drill-in is the same report
  // with one of them set; the comparison and the series are views of it.
  const filters: Record<string, string | undefined> = {
    period: view.period,
    'property_ids[]': property ?? undefined,
    ...(drill !== null && drillValue !== null ? { [drill.param]: drillValue } : {}),
  }

  const query = {
    ...filters,
    compare: view.compare === 'none' ? undefined : view.compare,
    series: drilled || viz?.main === 'series' ? 1 : undefined,
  }

  const run = useQuery({
    queryKey: ['report-run', activeKey, query],
    queryFn: () => api.get<ReportRun>(`reports/${activeKey}`, query),
    enabled: activeKey !== null,
    placeholderData: keepPreviousData,
  })

  // The properties somebody may pick from: the server's list for them, so a
  // member kept to some properties is only offered those.
  const properties = useQuery({
    ...propertyOptionsQuery(),
    enabled: byProperty && can('properties.view'),
  })
  const propertyOptions = (properties.data?.data ?? []).map((option) => ({ value: option.id, label: option.name }))

  const result = run.data

  // Grouped so a long catalogue reads as a menu rather than a wall.
  const grouped = new Map<string, ReportDefinition[]>()
  for (const report of reports) {
    grouped.set(report.category, [...(grouped.get(report.category) ?? []), report])
  }

  function openRow(row: Record<string, unknown>) {
    if (drill === null) return

    const value = row[drill.field]
    if (typeof value !== 'string' && typeof value !== 'number') return

    if (drill.param === 'property_ids') setView({ property: String(value), drill: null }, { push: true })
    else setView({ drill: String(value) }, { push: true })
  }

  function back() {
    setView({ property: null, drill: null }, { push: true })
  }

  const drilledName = (() => {
    if (!drilled) return null

    if (property !== null) {
      const known = propertyOptions.find((option) => option.value === property)?.label
      const fromRows = result?.rows.find((row) => row.property_id === property)?.property_name

      return known ?? (typeof fromRows === 'string' ? fromRows : 'Selected property')
    }

    const named = drill !== null ? result?.rows.find((row) => String(row[drill.field]) === drillValue)?.[drill.label] : null

    return typeof named === 'string' ? named : `Selected ${drill?.noun ?? 'row'}`
  })()

  /**
   * The export is a streamed file rather than JSON, so it goes through the
   * client's download path: the same credentials and the same account checks
   * as every other request, then handed to the browser as a blob. Opening the
   * URL in a new tab would drop the Authorization header and the account, and
   * arrive as a 401.
   *
   * It carries the period and any drill-in — the report on screen — and never
   * the comparison: the file has the report's own columns, as it always had.
   */
  async function download(): Promise<void> {
    if (activeKey === null) return

    setExporting(true)
    setExportError(null)

    try {
      await api.download(`reports/${activeKey}/export`, `${activeKey}-${view.period}.csv`, {
        query: filters,
        accept: 'text/csv',
        failureMessage: 'That report could not be exported.',
      })
    } catch (error) {
      setExportError(
        error instanceof ApiError && error.isForbidden
          ? 'You do not have permission to export reports.'
          : 'That report could not be exported.',
      )
    } finally {
      setExporting(false)
    }
  }

  const comparison = result?.comparison
  const range = result?.parameters ? formatDateRange(result.parameters.from, result.parameters.to) : null
  const extraNotes = (comparison?.notes ?? []).filter((note) => !(result?.notes ?? []).includes(note))
  const rowsCompared = (result?.report.row_key ?? []).length > 0

  return (
    <>
      <div className="page-header">
        <div>
          <h1>
            Reports <NewBadge feature="reports-charts" />
          </h1>
          <div className="page-header__subtitle">
            {result?.report.description ?? 'Choose a report.'}
          </div>
        </div>

        <div className="row report-controls">
          <select
            value={view.period}
            onChange={(event) => setView({ period: event.target.value })}
            style={{ width: 'auto' }}
            aria-label="Period"
          >
            {PERIODS.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>

          <label className="report-controls__compare">
            <span>Compare with</span>
            <select
              value={view.compare}
              onChange={(event) => setView({ compare: event.target.value as CompareChoice })}
              style={{ width: 'auto' }}
            >
              {COMPARISONS.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
          </label>

          {byProperty && propertyOptions.length > 0 && (
            <select
              value={property ?? ''}
              onChange={(event) =>
                setView({ property: event.target.value === '' ? null : event.target.value, drill: null }, { push: true })
              }
              style={{ width: 'auto', maxWidth: 220 }}
              aria-label="Property"
            >
              <option value="">All properties</option>
              {propertyOptions.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
          )}

          {can('reports.export') && (
            <button
              type="button"
              className="btn btn--sm"
              onClick={() => void download()}
              disabled={exporting || activeKey === null}
            >
              {exporting ? 'Exporting…' : 'Export CSV'}
            </button>
          )}
        </div>
      </div>

      {exportError !== null && (
        <div className="notice notice--error" role="alert">
          {exportError}
        </div>
      )}

      <div className="reports">
        <aside className="card reports__catalogue">
          <QueryState
            isLoading={catalogue.isLoading}
            error={catalogue.error}
            isEmpty={reports.length === 0}
            emptyTitle="No reports available"
            emptyBody="Your role does not include any reports."
          >
            {[...grouped.entries()].map(([category, entries]) => (
              <div key={category}>
                <div className="sidebar__section">{category}</div>
                {entries.map((report) => (
                  <button
                    key={report.key}
                    type="button"
                    className={
                      report.key === activeKey ? 'nav-link nav-link--active' : 'nav-link'
                    }
                    aria-current={report.key === activeKey ? 'page' : undefined}
                    // Another report keeps the property being looked at, if it
                    // can be filtered by property; an owner is this report's.
                    onClick={() => setView({ report: report.key, drill: null }, { push: true })}
                  >
                    {report.name}
                  </button>
                ))}
              </div>
            ))}
          </QueryState>
        </aside>

        <section className="card reports__result">
          {activeKey === null ? (
            <div className="empty">
              <div className="empty__title">No report selected</div>
            </div>
          ) : (
            <QueryState isLoading={run.isLoading} error={run.error}>
              <header className="card__header report-head">
                <div className="report-head__title">
                  {drilled && drill !== null && (
                    <button type="button" className="btn btn--ghost btn--sm report-head__back" onClick={back}>
                      <ArrowLeft size={14} aria-hidden="true" />
                      All {drill.plural}
                    </button>
                  )}
                  <h2>
                    {result?.report.name}
                    {drilledName !== null && <span className="report-head__drilled"> · {drilledName}</span>}
                  </h2>
                  {range !== null && (
                    <div className="small faint">
                      {range}
                      {comparison !== undefined && comparison.error === undefined && (
                        <> · compared with {formatDateRange(comparison.from, comparison.to)}</>
                      )}
                    </div>
                  )}
                </div>
                <span className="small faint">
                  {formatNumber(result?.rows.length ?? 0)} row(s)
                </span>
              </header>

              <div className={run.isPlaceholderData ? 'card__body report-body report-body--stale' : 'card__body report-body'}>
                {/* Caveats are shown above the numbers, never tucked into a
                    footnote. A report read without them is a report read
                    wrongly, and by the time somebody scrolls to the bottom the
                    decision is already made. */}
                {result?.notes.map((note) => (
                  <div key={note} className="notice notice--info">
                    {note}
                  </div>
                ))}

                {comparison?.error !== undefined && (
                  <div className="notice notice--warning">
                    Not compared with {comparison.label.toLowerCase()}: {comparison.error}
                  </div>
                )}

                {extraNotes.map((note) => (
                  <div key={`comparison-${note}`} className="notice notice--info">
                    In the comparison period: {note}
                  </div>
                ))}

                {result !== undefined && (
                  <>
                    <Headline run={result} />

                    {result.rows.length > 0 || drilled ? (
                      <ReportChart
                        run={result}
                        drilled={drilled}
                        metric={metric}
                        onMetric={(next) => setView({ metric: next })}
                        onOpen={drilled ? undefined : openRow}
                      />
                    ) : null}

                    {comparison !== undefined && comparison.error === undefined && !rowsCompared && result.rows.length > 0 && (
                      <p className="small faint report-body__aside">
                        Each row here is a single date or stay, so the comparison is made on the totals and the chart.
                      </p>
                    )}
                  </>
                )}
              </div>

              {result !== undefined && result.rows.length === 0 ? (
                <div className="empty">
                  <div className="empty__title">Nothing to report</div>
                  <p>No rows fall inside this period.</p>
                </div>
              ) : (
                result !== undefined && <ReportTable run={result} onOpen={drilled ? undefined : openRow} />
              )}

              {drilled && result?.series !== undefined && <SeriesTable run={result} series={result.series} />}
            </QueryState>
          )}
        </section>
      </div>

      {/* Saving and scheduling sits under the report it is saving, so the
          thing being scheduled is on screen while it is being described. */}
      <ReportSchedules report={definition} />
    </>
  )
}
