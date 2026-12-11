import { channelLabel } from '@/lib/channelLabel'

/**
 * Which chart each report is drawn as, and in which colours.
 *
 * The form follows what the report is for. Occupancy compares properties, so
 * it is a bar per property with the portfolio marked. The source mix is one
 * whole split into channels. Reconciliation and arrivals are already by day,
 * so they are drawn over time. Owner profit and loss is a walk from gross to
 * net. Tax and housekeeping are a split per row: who collected the tax, and
 * whether the work was done on time.
 *
 * Colours are the categorical slots defined in report-viz.css, checked for
 * colour-blind separation against both themes' card surfaces. A series keeps
 * its slot whatever else is on screen — Airbnb is the same blue whether or
 * not Booking.com had a quiet month — and identity is never colour alone:
 * every chart has a legend, a tooltip and the table beneath it.
 */

export type MainChart = 'property-bars' | 'share' | 'stacked-bars' | 'waterfall' | 'series'

export interface Segment {
  key: string
  label: string
  tone: string
}

export interface SeriesSpec {
  /** Stacked into one column per bucket, or side by side. */
  mode: 'stacked' | 'grouped' | 'metric' | 'sources'
  segments?: Segment[]
  /** For stacked columns: the column whose value is the whole (the comparison's tick sits at it). */
  total?: string
}

export interface HeadlineSpec {
  key: string
  from: 'totals' | 'meta'
  /** For a figure in meta, which the report's columns do not describe. */
  label?: string
  type?: string
  better?: 'up' | 'down'
}

export interface ReportViz {
  main: MainChart
  series: SeriesSpec
  headline: HeadlineSpec[]
}

export const tone = (slot: number | 'muted') => `var(--viz-${slot})`

/** The figures the occupancy bars and trend can show. */
export const OCCUPANCY_METRICS = [
  { value: 'occupancy_rate', label: 'Occupancy' },
  { value: 'adr', label: 'ADR' },
  { value: 'revpar', label: 'RevPAR' },
  { value: 'accommodation_revenue', label: 'Room revenue' },
  { value: 'nights_sold', label: 'Nights sold' },
] as const

/** Figures that are a rate across the portfolio, where the portfolio's own figure is worth marking. */
export const RATE_METRICS = new Set(['occupancy_rate', 'adr', 'revpar'])

const HOUSEKEEPING: Segment[] = [
  { key: 'on_time', label: 'On time', tone: tone(1) },
  { key: 'completed_late', label: 'Finished late', tone: tone(2) },
  { key: 'outstanding', label: 'Outstanding', tone: tone(3) },
  { key: 'cancelled', label: 'Cancelled', tone: tone('muted') },
]

const RECONCILIATION: Segment[] = [
  { key: 'net_settled', label: 'Net to bank', tone: tone(1) },
  { key: 'processor_fees', label: 'Processor fees', tone: tone(2) },
  { key: 'refunded', label: 'Refunded', tone: tone(3) },
]

const TAX: Segment[] = [
  { key: 'collected_by_us', label: 'We collected', tone: tone(1) },
  { key: 'collected_by_channel', label: 'Channel collected', tone: tone(2) },
]

export const VIZ: Record<string, ReportViz> = {
  occupancy: {
    main: 'property-bars',
    series: { mode: 'metric' },
    headline: [
      { key: 'occupancy_rate', from: 'totals' },
      { key: 'adr', from: 'totals' },
      { key: 'revpar', from: 'totals' },
      { key: 'accommodation_revenue', from: 'totals' },
    ],
  },
  source_mix: {
    main: 'share',
    series: { mode: 'sources' },
    headline: [
      { key: 'reservations', from: 'totals' },
      { key: 'nights_sold', from: 'totals' },
      { key: 'accommodation_revenue', from: 'totals' },
      { key: 'adr', from: 'totals' },
    ],
  },
  payment_reconciliation: {
    main: 'series',
    series: { mode: 'stacked', segments: RECONCILIATION, total: 'gross_captured' },
    headline: [
      { key: 'gross_captured', from: 'totals' },
      { key: 'processor_fees', from: 'totals' },
      { key: 'refunded', from: 'totals' },
      { key: 'net_settled', from: 'totals' },
    ],
  },
  tax_liability: {
    main: 'stacked-bars',
    series: { mode: 'stacked', segments: TAX, total: 'total_charged' },
    headline: [
      { key: 'collected_by_us', from: 'totals' },
      { key: 'collected_by_channel', from: 'totals' },
      { key: 'total_charged', from: 'totals' },
    ],
  },
  owner_profit_and_loss: {
    main: 'waterfall',
    series: {
      mode: 'grouped',
      segments: [
        { key: 'gross_revenue', label: 'Gross revenue', tone: tone(1) },
        { key: 'net_due', label: 'Net due to owner', tone: tone(2) },
      ],
    },
    headline: [
      { key: 'gross_revenue', from: 'totals' },
      { key: 'net_due', from: 'totals' },
      { key: 'paid_out', from: 'totals' },
    ],
  },
  housekeeping: {
    main: 'stacked-bars',
    series: { mode: 'stacked', segments: HOUSEKEEPING, total: 'total' },
    headline: [
      { key: 'total', from: 'totals' },
      { key: 'on_time_rate', from: 'totals' },
      { key: 'completed_late', from: 'totals' },
      { key: 'outstanding', from: 'totals' },
    ],
  },
  arrivals_departures: {
    main: 'series',
    series: {
      mode: 'grouped',
      segments: [
        { key: 'arrivals', label: 'Arrivals', tone: tone(1) },
        { key: 'departures', label: 'Departures', tone: tone(2) },
      ],
    },
    headline: [
      { key: 'arrivals', from: 'meta', label: 'Arrivals', type: 'integer' },
      { key: 'departures', from: 'meta', label: 'Departures', type: 'integer' },
      { key: 'arrivals_with_balance', from: 'meta', label: 'Arrivals with a balance', type: 'integer', better: 'down' },
      { key: 'balance_due', from: 'totals' },
    ],
  },
}

/** The stacked segments a report's main chart splits each row into. */
export function rowSegments(key: string): Segment[] {
  if (key === 'tax_liability') return TAX
  if (key === 'housekeeping') return HOUSEKEEPING

  return []
}

/**
 * Each known booking source's fixed slot, so a channel keeps its colour on
 * every chart and in every period. Anything else is drawn in the neutral
 * grey and named in the legend.
 */
const SOURCE_SLOTS: Record<string, number> = {
  airbnb: 1,
  'booking.com': 2,
  booking: 2,
  booking_com: 2,
  direct: 3,
  website: 4,
  vrbo: 5,
  expedia: 6,
  agoda: 7,
  channel_manager: 8,
  hostex: 8,
  channex: 8,
}

export function sourceTone(source: string): string {
  const slot = SOURCE_SLOTS[source.toLowerCase()]

  return slot === undefined ? tone('muted') : tone(slot)
}

export function sourceName(source: string): string {
  return channelLabel(source)
}

/** What a series is cut into, as the axis says it. */
export const BUCKET_NAMES = { day: 'By day', week: 'By week', month: 'By month' } as const
