import { queryOptions } from '@tanstack/react-query'
import { api } from '@/api/client'
import { FRESH } from '@/api/queries'
import type { TemperatureUnit } from '@/lib/weather'

/**
 * The dashboard's own two answers (routes/api/dashboard.php).
 *
 * A card is null when this person may not see it: not zero, which would
 * claim there is nothing. The inbox counts are not here; the dashboard reads
 * the inbox summary the layout already polls.
 */

export interface Occupancy {
  nights_sold: number
  nights_available: number
  occupancy_rate: number
}

export interface DashboardSummary {
  /** The account's own day, and the dates the cards' links filter on. */
  today: string
  tomorrow: string
  timezone: string
  stays: {
    arrivals_today: number
    arrivals_tomorrow: number
    departures_today: number
    departures_tomorrow: number
    in_house: number
  } | null
  held_drafts: { waiting: number } | null
  learning: {
    waiting: number
    may_decide: boolean
    properties: { id: string; name: string; waiting: number }[]
  } | null
  reviews: { awaiting_response: number } | null
  channels: {
    connections: number
    accounts_in_error: number
    listings_failing: number
    listings_behind: number
  } | null
  occupancy: { next_7: Occupancy; next_30: Occupancy } | null
  pricing: { suggest_only: number; properties: { id: string; name: string }[] } | null
}

export interface LocalWeather {
  temperature_c: number
  /** WMO weather interpretation code. */
  weather_code: number
  is_day: boolean
  condition: string
  observed_at: string | null
}

export interface DashboardLocation {
  key: string
  city: string
  /** A place with no city is named after its timezone. */
  named_by: 'city' | 'timezone'
  country_code: string | null
  timezone: string
  properties: number
  located_by: 'properties' | 'city' | null
  weather: LocalWeather | null
  weather_status: 'ok' | 'unavailable' | 'no_location'
}

export interface DashboardLocations {
  temperature_unit: Exclude<TemperatureUnit, 'auto'>
  temperature_unit_source: 'chosen' | 'account'
  weather_minutes: number
  locations: DashboardLocation[]
  more: number
}

export const dashboardSummaryQuery = () =>
  queryOptions({
    queryKey: ['dashboard', 'summary'] as const,
    queryFn: () => api.get<{ data: DashboardSummary }>('dashboard/summary'),
    staleTime: FRESH.live,
    refetchOnWindowFocus: true,
    refetchInterval: 2 * 60_000,
  })

/**
 * Asked for after the page has drawn: the weather comes from outside, via
 * the server, and never holds the page up. Keyed by the unit chosen, so a
 * change in Settings is shown at once.
 */
export const dashboardLocationsQuery = (unit: TemperatureUnit) =>
  queryOptions({
    queryKey: ['dashboard', 'locations', unit] as const,
    queryFn: () =>
      api.get<{ data: DashboardLocations; meta: { weather_source: { name: string; url: string } } }>('dashboard/locations'),
    staleTime: 10 * 60_000,
    refetchInterval: 20 * 60_000,
    retry: false,
  })
