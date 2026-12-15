import type { Money } from '@/api/types'

/**
 * Manage > Pricing, as the API shapes it (`/pricing/...`).
 *
 * Kept apart from `types.ts` so the feature can be read in one place. Money is
 * always the API's integer minor units with its currency; nothing here is a
 * preformatted string to parse back.
 */

export type PricingMode = 'off' | 'suggest' | 'automatic'

export interface PricingPropertySummary {
  id: string
  name: string
  currency: string
  timezone: string
  mode: PricingMode
  floor: Money | null
}

export interface SeasonalWindow {
  name: string
  from: string
  to: string
  percent: number
}

/** Every strategy's parameters, always complete (the server fills in defaults). */
export interface StrategySettings {
  seasonal: { enabled: boolean; windows: SeasonalWindow[] }
  weekday_premiums: { enabled: boolean; weekend_days: number[]; weekend_percent: number; weekday_percent: number }
  early_booking: { enabled: boolean; days_ahead: number; percent: number }
  occupancy_pacing: {
    enabled: boolean
    window_days: number
    target_percent: number
    band_percent: number
    raise_percent: number
    lower_percent: number
  }
  gap_fill: { enabled: boolean; max_gap_nights: number; gap_percent: number; orphan_percent: number }
  last_minute_decay: { enabled: boolean; window_days: number; steps_percent: number[] }
}

export type StrategyKey = keyof StrategySettings

export interface StrategyDescription {
  key: StrategyKey
  label: string
  group: 'market' | 'fill'
  description: string
}

export interface StrategyAdjustment {
  key: string
  kind: string
  label: string
  basis_points: number
  detail: string
}

export interface PricingNight {
  listing_id: string
  date: string
  available: boolean
  base: Money
  /** Signed: -500 is 5% lower. */
  adjustment_basis_points: number
  /** The strategies' adjustment as money, before the floor. */
  adjustment: Money
  strategies: StrategyAdjustment[]
  floor: Money | null
  floor_applied: boolean
  override: Money | null
  /** A person reverted automation on this night. */
  held: boolean
  /** The night's minimum stay, where one is set. */
  minimum_nights?: number | null
  /** What the engine charges now. */
  current: Money
  /** What it charges with the strategies (in Suggest only, what it would). */
  final: Money
  changes: boolean
  /**
   * Never sent by the server: set on this screen while a manual price change
   * on the night is on its way, so the row can say so until the server's own
   * numbers arrive ('clear' has no price to show yet).
   */
  pending?: 'set' | 'clear'
}

export interface PricingChannel {
  name: string
  channel: string
  receives_rates: boolean
}

export interface PricingSettings {
  mode: PricingMode
  minimum_nightly_rate: Money | null
  fixed_costs_per_night: Money | null
  floor: Money | null
  strategies: StrategySettings
  activated_at: string | null
  activated_by: { id: string; name: string } | null
  last_run_at: string | null
}

export interface PricingPropertyDetail {
  property: { id: string; name: string; currency: string; timezone: string }
  settings: PricingSettings
  strategies: StrategyDescription[]
  horizon_days: number
  listings: { id: string; name: string; is_primary: boolean }[]
  listing_id: string | null
  nights: PricingNight[]
  /** The table's first night: today, unless a later window was asked for (`?from=`). */
  nights_from?: string
  /** The latest first night the table may start on: 30 nights ending a year ahead. */
  nights_latest_from?: string
  notes: string[]
  channels: PricingChannel[]
  can_manage: boolean
}

export interface PricingPreviewChange {
  listing_id: string
  listing_name: string
  date: string
  old: Money
  new: Money
  reason: string
}

export interface PricingPreview {
  currency: string
  nights: number
  total_change: Money
  higher: number
  lower: number
  from: string
  to: string
  notes: string[]
  changes: PricingPreviewChange[]
}

/**
 * One strategy's worked example: the first coming night it would move on its
 * own, from the listing's real rates and calendar. `price` is after the floor.
 */
export interface StrategyExample {
  date: string
  base: Money
  price: Money
  basis_points: number
  label: string
  detail: string
  /** The floor lifted the strategy's price. */
  at_floor: boolean
}

/**
 * One night on a strategy card's calendar strip: the night with that strategy
 * alone (and the floor), exactly as the server's pricing works it out.
 */
export interface StrategyStripNight {
  date: string
  /** Unbooked and not closed. */
  available: boolean
  /** A manual price is set: it is the price, and automation leaves it. */
  manual: boolean
  /** A person reverted automation on the night (Automatic only). */
  held: boolean
  /** The rules' price, before the floor. */
  base: Money
  /** With this strategy alone, after the floor; the manual price where set. */
  price: Money
  /** Against the price without this strategy; nothing where automation may not touch the night. */
  change: Money
  /** The same change as a share of the price without the strategy. */
  change_basis_points: number
  /** The strategy's own adjustment, before the floor. */
  basis_points: number
  floor_applied: boolean
  label: string | null
  detail: string | null
}

export interface StrategyStrip {
  /** As typed on the card: a strip for a strategy switched off shows what it would do. */
  enabled: boolean
  nights: StrategyStripNight[]
}

/**
 * The live preview (`GET .../draft-preview`): the next 30 nights as settings
 * nobody has saved yet would price them, with the strategies applied whatever
 * the mode, and each strategy card's 14-night strip. Reads only.
 */
export interface PricingDraftPreview {
  nights: PricingNight[]
  notes: string[]
  floor: Money | null
  examples: Partial<Record<StrategyKey, { night: StrategyExample | null; notes: string[] }>>
  /** Older responses had none. */
  strategies?: Partial<Record<StrategyKey, StrategyStrip>>
}

export interface PricingActivation {
  data: PricingPropertyDetail
  run: { nights: number; total_change: Money; run_id: string | null }
}

export interface PricingChange {
  id: string
  listing: { id: string; name: string | null }
  night: string
  kind: 'automatic' | 'revert' | 'switched_off'
  trigger: string
  old: Money
  new: Money
  change: Money
  reason: string
  run_id: string | null
  by: { id: string; name: string } | null
  created_at: string | null
  reverted_at: string | null
  reverted_by: { id: string; name: string } | null
  revertible: boolean
  not_revertible_because: string | null
}

export interface PricingChangePage {
  data: PricingChange[]
  meta: { current_page: number; last_page: number; per_page: number; total: number }
}

/** What the settings form sends. Amounts are minor units; null clears. */
export interface PricingSettingsUpdate {
  /** Automatic is refused here unless already on: it is reached through the preview. */
  mode?: PricingMode
  minimum_nightly_rate?: number | null
  fixed_costs_per_night?: number | null
  strategies?: Partial<StrategySettings>
  listing_id?: string | null
}
