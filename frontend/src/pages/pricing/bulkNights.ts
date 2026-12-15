import { useMutation, useQueryClient, type QueryKey } from '@tanstack/react-query'
import { ApiError, api } from '@/api/client'
import type { PricingNight } from '@/api/pricing'
import { toast } from '@/lib/toast'
import { formatPrice, moneyOf, pluralNights } from './format'

/**
 * Several nights changed at once from Manage > Pricing: a price, a minimum
 * stay, or the manual price taken off again.
 *
 * Through the calendar's own endpoint for nights, like a single night's
 * manual price, so the floor, the permissions and the channel push are the
 * calendar's. That endpoint takes a range, so the nights chosen are sent as
 * their runs of consecutive dates: one request for a block of nights picked
 * by dragging, a few for nights picked here and there, never one per night.
 *
 * Optimistic, as a single night is: the nights on screen change at once, go
 * back if any run is refused, and are asked for again either way so what
 * stays on screen is the server's. A refusal is said in a toast, with the
 * server's reason, because the change spans nights the screen may no longer
 * show.
 */

export interface BulkNightsChange {
  listingId: string
  currency: string
  /** Dates (YYYY-MM-DD), in any order. */
  dates: string[]
  /** A manual price in minor units, null to remove it, absent to leave it. */
  amount?: number | null
  /** A minimum stay in nights, absent to leave it. */
  minimumNights?: number
}

/** Consecutive dates as ranges, both ends included. */
export function runsOf(dates: string[]): { from: string; to: string }[] {
  const sorted = [...new Set(dates)].sort()
  const runs: { from: string; to: string }[] = []

  for (const date of sorted) {
    const last = runs[runs.length - 1]

    if (last !== undefined && nextDay(last.to) === date) last.to = date
    else runs.push({ from: date, to: date })
  }

  return runs
}

function nextDay(date: string): string {
  const day = new Date(`${date}T12:00:00Z`)
  day.setUTCDate(day.getUTCDate() + 1)

  return day.toISOString().slice(0, 10)
}

/**
 * A night with its manual price changed as the person asked, before the
 * server has answered. A manual price is the night's price and automation
 * leaves the night alone, so nothing else needs working out; a removed one
 * has no price to show until the server says what the rules make it.
 */
export function nightWithManualPrice(night: PricingNight, amount: number | null, currency: string): PricingNight {
  if (amount === null) return { ...night, override: null, pending: 'clear' }

  const price = moneyOf(amount, currency)

  return {
    ...night,
    override: price,
    current: price,
    final: price,
    adjustment_basis_points: 0,
    adjustment: moneyOf(0, currency),
    strategies: [],
    floor_applied: false,
    changes: false,
    pending: 'set',
  }
}

function changed(nights: PricingNight[], change: BulkNightsChange): PricingNight[] {
  const chosen = new Set(change.dates)

  return nights.map((night) => {
    if (night.listing_id !== change.listingId || !chosen.has(night.date)) return night

    let next = night
    if (change.amount !== undefined) next = nightWithManualPrice(next, change.amount, change.currency)
    if (change.minimumNights !== undefined) next = { ...next, minimum_nights: change.minimumNights }

    return next
  })
}

function refusal(failure: unknown): string {
  if (failure instanceof ApiError) {
    return failure.fieldError('rate_override') ?? failure.fieldError('minimum_nights') ?? failure.message
  }

  return failure instanceof Error ? failure.message : 'The nights could not be saved.'
}

export function useBulkNights({
  patches,
  refresh,
  onDone,
}: {
  /** The cached queries whose `data.nights` show these nights. */
  patches: QueryKey[]
  /** Asked for again once the server has answered, whatever it said. */
  refresh: QueryKey[]
  /** After every run was saved. */
  onDone?: () => void
}) {
  const queryClient = useQueryClient()

  const mutation = useMutation({
    mutationFn: async (change: BulkNightsChange) => {
      const body: Record<string, unknown> = {}
      if (change.amount !== undefined) body.rate_override = change.amount
      if (change.minimumNights !== undefined) body.minimum_nights = change.minimumNights

      // Together rather than one after another: they are separate ranges of
      // one listing and none waits on another.
      await Promise.all(
        runsOf(change.dates).map((run) =>
          api.patch<{ updated: number }>(`calendar/listings/${change.listingId}/days`, { ...run, ...body }),
        ),
      )
    },
    onMutate: async (change) => {
      await Promise.all(patches.map((queryKey) => queryClient.cancelQueries({ queryKey })))

      const snapshots = patches.flatMap((queryKey) => queryClient.getQueriesData({ queryKey }))

      for (const queryKey of patches) {
        queryClient.setQueriesData({ queryKey }, (data: unknown) => {
          const cached = data as { data?: { nights?: PricingNight[] } } | undefined
          if (cached?.data?.nights === undefined) return data

          return { ...cached, data: { ...cached.data, nights: changed(cached.data.nights, change) } }
        })
      }

      return { snapshots }
    },
    onError: (error, _change, context) => {
      for (const [queryKey, data] of context?.snapshots ?? []) queryClient.setQueryData(queryKey, data)

      toast('Those nights were not changed', { body: refusal(error), tone: 'error' })
    },
    onSuccess: (_result, change) => {
      const parts = [
        change.amount === null
          ? 'manual price removed'
          : change.amount !== undefined
            ? formatPrice(moneyOf(change.amount, change.currency))
            : null,
        change.minimumNights !== undefined ? `minimum stay ${pluralNights(change.minimumNights)}` : null,
      ].filter(Boolean)

      toast(`${pluralNights(change.dates.length)} changed`, {
        body: `${parts.join(', ')}. Channels hear about it with the usual push.`,
      })
      onDone?.()
    },
    onSettled: () => Promise.all(refresh.map((queryKey) => queryClient.invalidateQueries({ queryKey }))),
  })

  return { change: (change: BulkNightsChange) => mutation.mutate(change), isPending: mutation.isPending }
}
