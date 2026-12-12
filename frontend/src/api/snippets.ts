import type { ScheduleTimingRule } from '@/api/scheduling'

/** A quick reply (snippet): words saved once, put into a reply in a click. */
export interface SavedReply {
  id: string
  name: string
  shortcut: string | null
  body: string
  category: string | null
  times_used: number
}

/** A message template as the composer's picker lists it. */
export interface PickerTemplate {
  id: string
  name: string
  category: string | null
  body: string
  is_active: boolean
}

/** A variable that could not be filled in for this conversation, and why. */
export interface UnfilledVariable {
  name: string
  reason: string
}

/** A snippet or template filled in for one conversation's booking. Never sent from here. */
export interface RenderedSnippet {
  text: string
  unfilled: UnfilledVariable[]
  language: string | null
}

/** One of the ready-made stay messages on the scheduled templates screen. */
export interface StayPreset {
  key: string
  name: string
  description: string
  timing: ScheduleTimingRule
  timing_label: string
  body: string
}

/** The placeholder vocabulary, grouped: group → name → what it is. */
export type Vocabulary = Record<string, Record<string, string>>
