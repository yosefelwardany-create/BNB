import { queryOptions, useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query'
import { ApiError, api, request } from '@/api/client'

/**
 * The pricing bot, as the API shapes it (`/pricing/assistant/...`).
 *
 * One assistant for every property: the same method everywhere, worked out
 * from each property's own bookings, prices and settings. It explains, it
 * suggests, and it changes nothing until a person accepts the suggestions
 * they chose; every accepted batch can be undone.
 *
 * Unlike the rest of Manage > Pricing, money here is a plain number in the
 * property's major units (120.5 is 120.50) with its currency beside it, as
 * the algorithm works in them. Dates are the property's own calendar days.
 */

export type SuggestionKind =
  | 'night_price'
  | 'weekend_adjustment'
  | 'last_minute_discount'
  | 'far_out_premium'
  | 'min_stay'
  | 'gap_night'
  | 'setting'

/**
 * Exactly what Accept writes: one night's price or minimum stay (on the
 * listing named), or one setting: "minimum_nightly_rate" (an amount, null
 * for none) or "strategies.<strategy>.enabled".
 */
export type SuggestionChange =
  | { type: 'nightly_price'; date: string; from: number | null; to: number; listing_id?: string }
  | { type: 'min_stay'; date: string; from: number | null; to: number; listing_id?: string }
  | { type: 'setting'; key: string; label: string; from: unknown; to: unknown }

/** The setting that holds an amount of money rather than a switch. */
export const MONEY_SETTINGS: readonly string[] = ['minimum_nightly_rate']

export interface SuggestionEffect {
  /** Signed: 12 is 12% higher, -10 is 10% lower. */
  price_change_pct: number | null
  /** Percentage points: 4 is four points more of the nights booked. */
  occupancy_change_pts: number | null
  /** In the property's currency, over the dates the suggestion touches. */
  revenue_change: number | null
  confidence: 'low' | 'medium' | 'high'
  /** What the estimate rests on, in plain words. */
  basis: string
}

export interface PricingSuggestion {
  /** Unique within its run. */
  id: string
  property_id: string
  property_name: string
  currency: string
  /** One of {@link SuggestionKind}; a kind this screen does not know yet is still shown. */
  kind: string
  title: string
  /** The data it used and why, in plain words. */
  reason: string
  dates: { from: string; to: string } | null
  changes: SuggestionChange[]
  /** Null when the data does not support an estimate. */
  effect: SuggestionEffect | null
  /** What data would make this better, if any. */
  data_missing: string | null
  /** 1 is do first; the list comes sorted by it. */
  priority: number
}

/** One run of the algorithm, stored so Accept applies exactly what was shown. */
export interface SuggestionRun {
  run_id: string
  generated_at: string
  /** A day after it was worked out; Accept on it after that answers 422. */
  expires_at?: string | null
  /** Known to be past its expiry (said by the server for a run in the chat). */
  expired?: boolean
  suggestions: PricingSuggestion[]
  notes: string[]
}

export interface PropertyInsight {
  property_id: string
  property_name: string
  currency: string
  metrics: {
    /** 0 to 1: booked nights over available nights. */
    occupancy_next_30: number | null
    occupancy_next_90: number | null
    occupancy_last_90: number | null
    /** The average nightly rate of the nights stayed. */
    adr_last_90: number | null
    /** Revenue per available night. */
    revpar_last_90: number | null
    avg_lead_time_days: number | null
    avg_length_of_stay: number | null
    /** 0.18 is weekends booking 18% higher. */
    weekend_premium_observed: number | null
    /** Unbookable or orphan nights between stays. */
    gap_nights_next_60: number | null
  }
  /** What the figures could not take into account, said plainly. */
  data_notes: string[]
}

export interface PersonRef {
  id: string
  name: string
}

/** Suggestions accepted together, undone together. */
export interface SuggestionBatch {
  id: string
  created_at: string
  created_by: PersonRef | null
  status: 'applied' | 'undone'
  undone_at: string | null
  undone_by: PersonRef | null
  /** "7 changes on 2 properties". */
  summary: string
  suggestions: { id: string; title: string; property_id: string; property_name: string; kind: string }[]
  changes_count: number
  can_undo: boolean
  /** Why it cannot be undone now, when it cannot. */
  undo_blocked_reason: string | null
  /** The undo put back what was there over changes made by hand since. */
  undo_forced?: boolean
  /** What the undo could not put back, and why (a night already over). */
  undo_notes?: string[]
  /** What the batch changed, as shown when it was accepted. */
  changes?: BatchChange[]
}

/** One change a batch made, with the property it was on. */
export interface BatchChange {
  type: 'nightly_price' | 'min_stay' | 'setting'
  property_id: string
  property_name: string | null
  date: string | null
  key: string | null
  label: string | null
  from: unknown
  to: unknown
  currency: string | null
}

export interface AssistantMessage {
  id: string
  role: 'user' | 'assistant'
  /** Plain text: line breaks and "- " bullets at most. */
  content: string
  created_at: string
  /** Set when the reply carries suggestions to choose from. */
  run_id: string | null
  suggestions: PricingSuggestion[] | null
  /** "Pricing bot" on the bot's replies. */
  author?: string | null
  run_expires_at?: string | null
  /** The suggestions it carries can no longer be accepted: ask again. */
  run_expired?: boolean | null
}

/** "all", or one property's id. */
export type AssistantScope = string

export const ALL_PROPERTIES: AssistantScope = 'all'

/**
 * Applying and undoing take the same permissions as changing a night's price
 * by hand on this page, because they write the same prices; the server
 * checks them again.
 */
export const APPLY_PERMISSIONS = ['calendar.update', 'listings.update'] as const

const ROOT = 'pricing-assistant'

export const pricingAssistantKeys = {
  all: [ROOT] as const,
  insights: (scope?: AssistantScope) => (scope === undefined ? ([ROOT, 'insights'] as const) : ([ROOT, 'insights', scope] as const)),
  chat: (scope: AssistantScope) => [ROOT, 'chat', scope] as const,
  batches: () => [ROOT, 'batches'] as const,
}

/** The query string for a scope: nothing for every property. */
function scopeQuery(scope: AssistantScope): { property_id: string } | undefined {
  return scope === ALL_PROPERTIES ? undefined : { property_id: scope }
}

type ChatAnswer = { data: { messages: AssistantMessage[] } }

export const assistantInsightsQuery = (scope: AssistantScope) =>
  queryOptions({
    queryKey: pricingAssistantKeys.insights(scope),
    queryFn: ({ signal }) => api.get<{ data: PropertyInsight[] }>('pricing/assistant/insights', scopeQuery(scope), signal),
  })

export const assistantChatQuery = (scope: AssistantScope) =>
  queryOptions({
    queryKey: pricingAssistantKeys.chat(scope),
    queryFn: ({ signal }) => api.get<ChatAnswer>('pricing/assistant/chat', scopeQuery(scope), signal),
  })

export const suggestionBatchesQuery = () =>
  queryOptions({
    queryKey: pricingAssistantKeys.batches(),
    queryFn: ({ signal }) => api.get<{ data: SuggestionBatch[] }>('pricing/assistant/batches', undefined, signal),
  })

export function useAssistantInsights(scope: AssistantScope) {
  return useQuery(assistantInsightsQuery(scope))
}

export function useAssistantChat(scope: AssistantScope) {
  return useQuery(assistantChatQuery(scope))
}

export function useSuggestionBatches() {
  return useQuery(suggestionBatchesQuery())
}

/**
 * Everything on the Pricing page (and the calendar) that accepting or undoing
 * suggestions makes stale: the nights table and its later windows, the live
 * preview, the Automatic preview, the change log, the property list's modes,
 * and the bot's own figures and history.
 */
export function refreshPricingData(queryClient: QueryClient): Promise<unknown> {
  const stale = [
    ['pricing-properties'],
    ['pricing-property'],
    ['pricing-draft-preview'],
    ['pricing-preview'],
    ['pricing-changes'],
    ['calendar'],
    pricingAssistantKeys.insights(),
    pricingAssistantKeys.batches(),
  ]

  return Promise.all(stale.map((queryKey) => queryClient.invalidateQueries({ queryKey })))
}

/** The thread with the new messages added, each once. */
function withMessages(cached: ChatAnswer | undefined, added: AssistantMessage[]): ChatAnswer {
  const kept = (cached?.data.messages ?? []).filter((message) => !added.some((next) => next.id === message.id))

  return { data: { messages: [...kept, ...added] } }
}

/** A batch put first in the history, or put in its place there. */
function withBatch(cached: { data: SuggestionBatch[] } | undefined, batch: SuggestionBatch): { data: SuggestionBatch[] } | undefined {
  if (cached === undefined) return cached

  return cached.data.some((row) => row.id === batch.id)
    ? { data: cached.data.map((row) => (row.id === batch.id ? batch : row)) }
    : { data: [batch, ...cached.data] }
}

/**
 * A message to the bot; the answer carries the message as saved and the
 * reply. The scope travels with the message, so a reply that lands after
 * somebody switched scope still goes into the thread it was asked in.
 */
export function useSendAssistantMessage() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: ({ message, scope }: { message: string; scope: AssistantScope }) =>
      api.post<ChatAnswer>('pricing/assistant/chat', {
        message,
        property_id: scope === ALL_PROPERTIES ? null : scope,
      }),
    onSuccess: (result, { scope }) => {
      queryClient.setQueryData<ChatAnswer>(pricingAssistantKeys.chat(scope), (cached) => withMessages(cached, result.data.messages))
    },
  })
}

/** Starts a scope's thread again. Only this person's messages go. */
export function useClearAssistantChat() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (scope: AssistantScope) => request<ChatAnswer>('pricing/assistant/chat', { method: 'DELETE', query: scopeQuery(scope) }),
    onSuccess: (_result, scope) => {
      queryClient.setQueryData<ChatAnswer>(pricingAssistantKeys.chat(scope), { data: { messages: [] } })
    },
  })
}

/** Runs the algorithm for a scope. Reads only; the run is kept for Accept. */
export function useRequestSuggestions() {
  return useMutation({
    mutationFn: ({ scope, horizonDays }: { scope: AssistantScope; horizonDays: number | null }) =>
      api.post<{ data: SuggestionRun }>('pricing/assistant/suggestions', {
        property_ids: scope === ALL_PROPERTIES ? null : [scope],
        horizon_days: horizonDays,
      }),
  })
}

/** Applies the chosen suggestions of one run, and only those. */
export function useAcceptSuggestions() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: ({ runId, suggestionIds }: { runId: string; suggestionIds: string[] }) =>
      api.post<{ data: SuggestionBatch }>('pricing/assistant/batches', { run_id: runId, suggestion_ids: suggestionIds }),
    onSuccess: (result) => {
      queryClient.setQueryData(pricingAssistantKeys.batches(), (cached: { data: SuggestionBatch[] } | undefined) => withBatch(cached, result.data))
      void refreshPricingData(queryClient)
    },
  })
}

/** Puts back everything a batch changed. `force` overwrites changes made by hand since. */
export function useUndoSuggestionBatch() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: ({ batchId, force }: { batchId: string; force: boolean }) =>
      api.post<{ data: SuggestionBatch }>(`pricing/assistant/batches/${batchId}/undo`, { force }),
    onSuccess: (result) => {
      queryClient.setQueryData(pricingAssistantKeys.batches(), (cached: { data: SuggestionBatch[] } | undefined) => withBatch(cached, result.data))
      void refreshPricingData(queryClient)
    },
    // Refused as already undone (by somebody else, say): the history is read
    // again so it says so.
    onError: (error) => {
      if (error instanceof ApiError && error.isValidation) {
        void queryClient.invalidateQueries({ queryKey: pricingAssistantKeys.batches() })
      }
    },
  })
}

/** A refusal because prices or settings moved: the server's words and what moved. */
export interface PricingConflict {
  message: string
  conflicts: string[]
  /**
   * Whether sending it again with "force" gets past it: only an undo held up
   * by changes made by hand since. Null when the server does not say.
   */
  forceAllowed: boolean | null
}

export function pricingConflict(error: unknown): PricingConflict | null {
  if (!(error instanceof ApiError) || !error.isConflict) return null

  const payload = (error.payload ?? {}) as Record<string, unknown>
  const conflicts = Array.isArray(payload.conflicts)
    ? payload.conflicts.filter((item): item is string => typeof item === 'string')
    : []

  return { message: error.message, conflicts, forceAllowed: typeof payload.can_force === 'boolean' ? payload.can_force : null }
}

/** The first thing worth saying about a failure: a field's message, else the server's. */
export function failureText(error: unknown, fallback: string): string {
  if (error instanceof ApiError) {
    // The server names the listing or setting when it can; the framework's
    // own words for a refusal say nothing a person can act on.
    if (error.isForbidden) {
      return specificRefusal(error.message) ? error.message : 'You do not have permission to do this.'
    }
    if (error.status === 429) return 'That was a lot of requests in a minute. Wait a moment, then try again.'

    return Object.values(error.errors).flat()[0] ?? error.message
  }

  return fallback
}

const GENERIC_REFUSALS = ['This action is unauthorized.', 'User does not have the right permissions.', 'Forbidden']

function specificRefusal(message: string): boolean {
  return message !== '' && !GENERIC_REFUSALS.includes(message) && !message.startsWith('Request failed with status')
}
