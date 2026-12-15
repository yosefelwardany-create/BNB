import { queryOptions, useQuery } from '@tanstack/react-query'
import { api } from '@/api/client'
import { FRESH } from '@/api/queries'

/**
 * The colours people give their properties and rooms ("the grey room", "the
 * dark green one"). One map for the organization: every list already knows a
 * row's property and room, so it reads the colour from here.
 */
export interface UnitColors {
  /** Property id → `#rrggbb`. Only coloured ones are present. */
  properties: Record<string, string>
  /** Listing (room) id → `#rrggbb`. */
  listings: Record<string, string>
}

const EMPTY: UnitColors = { properties: {}, listings: {} }

export const unitColorsQuery = () =>
  queryOptions({
    queryKey: ['unit-colors'] as const,
    queryFn: () => api.get<{ data: UnitColors }>('unit-colors'),
    staleTime: FRESH.reference,
    retry: false,
  })

export function saveUnitColors(changes: { properties?: Record<string, string | null>; listings?: Record<string, string | null> }) {
  return api.put<{ data: UnitColors }>('unit-colors', changes)
}

/** The organization's colours; empty while loading or when they cannot be read. */
export function useUnitColors(): UnitColors {
  const query = useQuery(unitColorsQuery())
  const data = query.data?.data

  return data && typeof data === 'object' ? { properties: data.properties ?? {}, listings: data.listings ?? {} } : EMPTY
}

/** A room's own colour, else its property's, else none. */
export function colorFor(colors: UnitColors, propertyId?: string | null, listingId?: string | null): string | null {
  return (listingId ? colors.listings[listingId] : undefined) ?? (propertyId ? colors.properties[propertyId] : undefined) ?? null
}

/** The swatches offered first, named as people say them. Any other colour can be picked too. */
export const UNIT_SWATCHES: { name: string; value: string }[] = [
  { name: 'Grey', value: '#6b7280' },
  { name: 'Dark green', value: '#14532d' },
  { name: 'Green', value: '#16a34a' },
  { name: 'Teal', value: '#0d9488' },
  { name: 'Blue', value: '#2563eb' },
  { name: 'Navy', value: '#1e3a8a' },
  { name: 'Purple', value: '#7c3aed' },
  { name: 'Pink', value: '#db2777' },
  { name: 'Red', value: '#b91c1c' },
  { name: 'Orange', value: '#ea580c' },
  { name: 'Yellow', value: '#ca8a04' },
  { name: 'Brown', value: '#78350f' },
]

/** A swatch's name for a colour, when it is one of the swatches. */
export function swatchName(value: string | null): string | null {
  if (!value) return null

  return UNIT_SWATCHES.find((swatch) => swatch.value === value.toLowerCase())?.name ?? null
}
