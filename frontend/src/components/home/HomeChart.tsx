import type { HomeBlock } from '@/api/home'
import type { Money } from '@/api/types'
import { formatNumber, formatPercent } from '@/lib/format'
import { BarRows, type BarRow } from '@/pages/reports/BarRows'
import { ColumnChart, type ColumnBucket } from '@/pages/reports/ColumnChart'
import { Figure, type LegendItem } from '@/pages/reports/Figure'
import type { Tip } from '@/pages/reports/useMarks'
import { tone } from '@/pages/reports/viz'

type Chart = Extract<HomeBlock, { type: 'chart' }>

/**
 * A comparison, drawn the way the reports draw theirs.
 *
 * One or two figures per thing compared are bars, the second as the tick the
 * reports use for "the period before". More figures, or a run of many points,
 * are columns. The numbers are always there to read under it.
 */
export function HomeChart({ block }: { block: Chart }) {
  const { title, unit, currency, series, points } = block
  const print = (value: number | null) => (value === null ? 'No figure' : printed(value, unit, currency))
  const columns = series.length > 2 || points.length > 12

  const describe = (point: Chart['points'][number]) =>
    `${point.label}: ${series.map((name, index) => `${name} ${print(point.values[index] ?? null)}`).join(', ')}`

  const tipOf = (point: Chart['points'][number]): Tip => ({
    title: point.label,
    rows: series.map((name, index) => ({
      key: name,
      label: name,
      value: print(point.values[index] ?? null),
      ...(!columns && index === 1 ? { ghost: true } : { tone: tone(index + 1) }),
    })),
  })

  const legend: LegendItem[] =
    series.length < 2
      ? []
      : series.map((name, index) =>
          !columns && index === 1 ? { key: name, label: name, ghost: true } : { key: name, label: name, tone: tone(index + 1) },
        )

  // The columns print money from minor units, as the reports send it.
  const like: Money | null = unit === 'money' && currency !== null ? { amount: 0, currency, formatted: '' } : null
  const minor = like === null ? 1 : 10 ** decimals(like.currency)

  return (
    <div className="home-chart">
      <Figure title={title} legend={legend}>
        {columns ? (
          <ColumnChart
            label={title}
            stacked={false}
            type={unit === 'percent' ? 'percentage' : unit === 'money' ? 'money' : 'integer'}
            like={like}
            segments={series.map((name, index) => ({ key: name, label: name, tone: tone(index + 1) }))}
            buckets={points.map(
              (point, index): ColumnBucket => ({
                id: `${index}-${point.label}`,
                short: point.label,
                values: series.map((_, at) => (point.values[at] ?? 0) * minor),
                ghost: null,
                tip: tipOf(point),
                description: describe(point),
              }),
            )}
          />
        ) : (
          <BarRows
            label={title}
            rows={points.map(
              (point, index): BarRow => ({
                id: `${index}-${point.label}`,
                label: point.label,
                parts: [{ key: series[0] ?? 'value', from: 0, to: point.values[0] ?? 0, tone: tone(1) }],
                value: print(point.values[0] ?? null),
                ghost: series.length > 1 ? (point.values[1] ?? null) : null,
                tip: tipOf(point),
                description: describe(point),
              }),
            )}
          />
        )}
      </Figure>

      <details className="home-chart__numbers">
        <summary>Show the numbers</summary>
        <div className="table-wrap">
          <table className="data">
            <thead>
              <tr>
                <th scope="col">
                  <span className="sr-only">Compared</span>
                </th>
                {series.map((name) => (
                  <th key={name} scope="col" className="home-num">
                    {name}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {points.map((point, index) => (
                <tr key={`${index}-${point.label}`}>
                  <th scope="row">{point.label}</th>
                  {series.map((name, at) => (
                    <td key={name} className="home-num">
                      {print(point.values[at] ?? null)}
                    </td>
                  ))}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </details>
    </div>
  )
}

function decimals(currency: string): number {
  try {
    return new Intl.NumberFormat('en', { style: 'currency', currency }).resolvedOptions().maximumFractionDigits ?? 2
  } catch {
    return 2
  }
}

function printed(value: number, unit: Chart['unit'], currency: string | null): string {
  if (unit === 'percent') return formatPercent(value)
  if (unit === 'number' || currency === null) return formatNumber(value)

  return new Intl.NumberFormat('en-GB', {
    style: 'currency',
    currency,
    maximumFractionDigits: Math.abs(value) >= 1000 ? 0 : 2,
  }).format(value)
}
