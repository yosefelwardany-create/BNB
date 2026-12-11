import { useCallback, useMemo } from 'react'
import { useSearchParams } from 'react-router-dom'
import type { ReportComparisonMode } from '@/api/types'

/**
 * What the Reports screen is showing, kept in the address.
 *
 * The report, the period, the comparison and any drill-in all live in the
 * query string, so a view can be sent to somebody, bookmarked, or reloaded and
 * come back as it was — and so the browser's Back button climbs out of a
 * drill-in rather than leaving the screen.
 *
 * Anything in the address is somebody's typing, so it is checked against the
 * known choices; a value the screen does not recognise falls back to the
 * default rather than being sent to the server as it came.
 */

export const PERIODS = [
  { value: 'last_30_days', label: 'Last 30 days' },
  { value: 'this_month', label: 'This month' },
  { value: 'last_month', label: 'Last month' },
  { value: 'last_7_days', label: 'Last 7 days' },
  { value: 'this_year', label: 'This year' },
  { value: 'last_year', label: 'Last year' },
  { value: 'next_30_days', label: 'Next 30 days' },
  { value: 'next_90_days', label: 'Next 90 days' },
] as const

export type CompareChoice = 'none' | ReportComparisonMode

export const COMPARISONS: { value: CompareChoice; label: string }[] = [
  { value: 'previous_period', label: 'Previous period' },
  { value: 'same_period_last_year', label: 'Same period last year' },
  { value: 'none', label: 'Nothing' },
]

const DEFAULT_PERIOD = 'last_30_days'
const DEFAULT_COMPARE: CompareChoice = 'previous_period'

/** Ids and keys are short and plain; anything else in the address is ignored. */
const PLAIN = /^[A-Za-z0-9_.:-]{1,64}$/

export interface ReportView {
  /** The report's key, or null for the first one in the catalogue. */
  report: string | null
  period: string
  compare: CompareChoice
  /** The property drilled into, or null for all of them. */
  property: string | null
  /** The row drilled into for a report that drills by something other than property (an owner). */
  drill: string | null
  /** Which figure a chart with a choice of figures shows. */
  metric: string | null
}

function plain(value: string | null): string | null {
  return value !== null && PLAIN.test(value) ? value : null
}

export function useReportView(): [ReportView, (change: Partial<ReportView>, how?: { push?: boolean }) => void] {
  const [params, setParams] = useSearchParams()

  const view = useMemo<ReportView>(() => {
    const period = params.get('period')
    const compare = params.get('compare')

    return {
      report: plain(params.get('report')),
      period: PERIODS.some((option) => option.value === period) ? (period as string) : DEFAULT_PERIOD,
      compare: COMPARISONS.some((option) => option.value === compare) ? (compare as CompareChoice) : DEFAULT_COMPARE,
      property: plain(params.get('property')),
      drill: plain(params.get('drill')),
      metric: plain(params.get('metric')),
    }
  }, [params])

  const change = useCallback(
    (next: Partial<ReportView>, how: { push?: boolean } = {}) => {
      setParams(
        (current) => {
          const updated = new URLSearchParams(current)

          for (const [key, value] of Object.entries(next)) {
            if (value === null || value === undefined) updated.delete(key)
            else updated.set(key, String(value))
          }

          return updated
        },
        // Drilling in and out are steps somebody may want to take back;
        // changing the period is not.
        { replace: how.push !== true },
      )
    },
    [setParams],
  )

  return [view, change]
}
