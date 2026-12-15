import { useState } from 'react'
import { useMutation, useQueryClient, type QueryKey } from '@tanstack/react-query'
import { ApiError, api } from '@/api/client'
import { toast } from '@/lib/toast'
import { formatPrice, moneyOf, nightLabel } from './format'

/**
 * Changing or removing one night's manual price on the spot, from the
 * Pricing page (its 30-night table, the live preview) and the calendar.
 *
 * It goes through the calendar's own endpoint for nights
 * (`PATCH calendar/listings/{listing}/days`, the same date twice), never a
 * route of its own, so it is the same edit as "Change nights": the floor is
 * checked there, the same permissions apply, and the night is marked for the
 * channels and sent by the usual push. Removing sends `rate_override: null`,
 * which leaves the night's stay rules and note as they are.
 *
 * Optimistic: the screen's cached nights are changed at once, put back if
 * the server says no, and asked for again either way so the numbers on
 * screen are the server's. A refusal is kept for the screen to show next to
 * the night, not only in a toast that is gone in four seconds.
 */

export interface ManualPriceTarget {
  listingId: string
  /** Named in the editor where a screen shows more than one listing. */
  listingName?: string
  date: string
  /** The manual price now, in minor units of `currency`. */
  amount: number
  /** The listing's own currency: what a price is typed, saved and sent in. */
  currency: string
  /** The property's minimum nightly price in minor units of `currency`, or null. */
  floor: number | null
  /** Automatic pricing is on, so removing says when the strategies set the night again. */
  automatic: boolean
  /**
   * False for a night with no manual price yet, opened to set one: `amount`
   * is then the night's price now, offered as a start, and there is nothing
   * to remove. Absent means the night has one.
   */
  manual?: boolean
}

export interface ManualPriceChange {
  target: ManualPriceTarget
  /** The new manual price in minor units; null removes it. */
  amount: number | null
}

export interface ManualPriceFailure {
  key: string
  message: string
  change: ManualPriceChange
}

/** One cached query on screen, and how a change reads in it. */
export interface CachePatch {
  queryKey: QueryKey
  patch: (data: unknown, change: ManualPriceChange) => unknown
}

/** A {@link CachePatch} for a query whose data has a known shape. */
export function cachePatch<T>(queryKey: QueryKey, patch: (data: T, change: ManualPriceChange) => T): CachePatch {
  return { queryKey, patch: patch as (data: unknown, change: ManualPriceChange) => unknown }
}

export function nightKey(listingId: string, date: string): string {
  return `${listingId}|${date}`
}

/** What the person is told when a change could not be made. */
function refusal(failure: unknown): string {
  if (failure instanceof ApiError) {
    return failure.fieldError('rate_override') ?? failure.message
  }

  return failure instanceof Error ? failure.message : 'The price could not be saved.'
}

export function useManualPrices({
  patches,
  refresh,
  toastFailures = false,
}: {
  /** The cached queries showing these nights: changed at once, put back on failure. */
  patches: CachePatch[]
  /** Asked for again once the server has answered, whatever it said. */
  refresh: QueryKey[]
  /**
   * Also say a refusal in a toast. For a screen where the night may be
   * scrolled or paged out of view by the time the server answers, so the
   * reason kept beside the night could go unseen.
   */
  toastFailures?: boolean
}) {
  const queryClient = useQueryClient()
  const [failure, setFailure] = useState<ManualPriceFailure | null>(null)

  const mutation = useMutation({
    mutationFn: ({ target, amount }: ManualPriceChange) =>
      api.patch<{ updated: number }>(`calendar/listings/${target.listingId}/days`, {
        from: target.date,
        to: target.date,
        rate_override: amount,
      }),
    onMutate: async (change) => {
      setFailure((current) => (current?.key === nightKey(change.target.listingId, change.target.date) ? null : current))

      // Whatever is on its way would land over the change just made.
      await Promise.all(patches.map(({ queryKey }) => queryClient.cancelQueries({ queryKey })))

      const snapshots = patches.flatMap(({ queryKey }) => queryClient.getQueriesData({ queryKey }))

      for (const { queryKey, patch } of patches) {
        queryClient.setQueriesData({ queryKey }, (data: unknown) => (data === undefined ? data : patch(data, change)))
      }

      return { snapshots }
    },
    onError: (error, change, context) => {
      for (const [queryKey, data] of context?.snapshots ?? []) queryClient.setQueryData(queryKey, data)

      const message = refusal(error)

      setFailure({
        key: nightKey(change.target.listingId, change.target.date),
        message,
        change,
      })

      if (toastFailures) {
        toast(change.amount === null ? 'Manual price not removed' : 'Price not saved', {
          body: `${nightLabel(change.target.date)}: ${message}`,
          tone: 'error',
        })
      }
    },
    onSuccess: (_result, { target, amount }) => {
      const night = nightLabel(target.date)

      toast(amount === null ? 'Manual price removed' : 'Manual price saved', {
        body:
          amount === null
            ? `${night} follows the pricing rules again. Channels hear about it with the usual push.`
            : `${night}: ${formatPrice(moneyOf(amount, target.currency))}. Channels hear about it with the usual push.`,
      })
    },
    onSettled: () => Promise.all(refresh.map((queryKey) => queryClient.invalidateQueries({ queryKey }))),
  })

  return {
    change: (change: ManualPriceChange) => mutation.mutate(change),
    failure,
    /** The refusal for one night, if its last change was refused. */
    failureFor: (listingId: string, date: string) => (failure?.key === nightKey(listingId, date) ? failure : null),
    dismiss: () => setFailure(null),
  }
}

/**
 * A typed price as minor units of a currency, or why it cannot be one.
 *
 * Checked here only to answer at once: the server checks the floor again and
 * its answer is the one that counts.
 */
export function parsePrice(
  value: string,
  currency: string,
  digits: number,
  floor: number | null,
): { amount: number } | { error: string } {
  const text = value.trim().replace(/,/g, '')

  if (text === '') return { error: 'Type a price, or remove the manual price below.' }

  const number = Number(text)
  if (!/^\d+(\.\d+)?$/.test(text) || !Number.isFinite(number)) {
    return { error: `Type the price in ${currency} as a number, such as 120 or 120.50.` }
  }

  const scale = 10 ** digits
  const amount = Math.round(number * scale)

  if (Math.abs(amount / scale - number) > 1e-9) {
    return { error: digits === 0 ? `${currency} has no smaller unit: type a whole number.` : `Use at most ${digits} decimal places.` }
  }

  if (floor !== null && amount < floor) {
    return {
      error: `That is below this property’s minimum nightly price of ${formatPrice(moneyOf(floor, currency))}. Lower the minimum on the Pricing page first if you mean it.`,
    }
  }

  return { amount }
}
