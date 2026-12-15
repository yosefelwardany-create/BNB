/**
 * Agent learning: what an agent proposes to add to its property's knowledge
 * base after reading finished conversations, and the log of each review.
 *
 * Kept apart from `types.ts` on purpose; this whole surface belongs to one
 * screen section and one route file on the server
 * (`routes/api/agent-learning.php`).
 */

export interface AgentLearningSettings {
  property_id: string
  /** Off until a person with `agents.manage` switches it on. */
  enabled: boolean
  /** ISO weekdays, 1 = Monday. */
  days: number[]
  /** Local hour, 0–23, in `timezone`. */
  hour: number
  timezone: string
  enabled_by: string | null
  enabled_at: string | null
  disabled_by: string | null
  disabled_at: string | null
  next_run_at: string | null
  provider: {
    key: string
    name: string
    is_live: boolean
    simulation_reason: string | null
  }
  /** Whether the person looking may switch it, approve or reject. */
  may_manage: boolean
}

export type LearningProposalKind = 'new_entry' | 'change_entry' | 'pattern_note'

export type LearningProposalStatus = 'proposed' | 'approved' | 'rejected' | 'expired'

export interface LearningProposal {
  id: string
  property_id: string
  run_id: string | null
  kind: LearningProposalKind
  kind_label: string
  topic: string
  /** Short, in the reviewer's words, with no guest details. */
  summary: string
  /** Exactly what approval writes. */
  proposed_text: string
  /** Exactly what it replaces; null for a new entry. */
  current_text: string | null
  replaces_text: boolean
  sources: { conversation_id: string; url: string }[]
  confidence: number
  /**
   * `model` when a language model suggested it, `heuristic` for a local
   * pattern note, `person` for a turned-down one a person revised and saved.
   */
  origin: 'model' | 'heuristic' | 'person'
  provider: string | null
  status: LearningProposalStatus
  is_open: boolean
  /** The entry it would change has moved on since; approval will be refused. */
  is_stale: boolean
  /** The knowledge-base entry an approval wrote. */
  applied_entry_id?: string | null
  /** On a revision: the turned-down proposal it replaced. */
  revised_from_id?: string | null
  /** On a turned-down one: the revision a person saved instead, if any. */
  revised_as_id?: string | null
  /** Turned down or expired, so a person may revise it (once). */
  is_revisable?: boolean
  stale_reason: string | null
  rejection_reason: string | null
  decided_by: string | null
  decided_at: string | null
  expires_at: string | null
  created_at: string | null
}

/** What the agent would write instead, from a person's instruction. Nothing is saved. */
export interface LearningRewrite {
  text: string
  provider: string
  /** What saving it would replace, as the knowledge base stands now. */
  current_text: string | null
}

export type LearningRunStatus = 'running' | 'completed' | 'skipped' | 'failed'

export interface LearningRun {
  id: string
  trigger: 'scheduled' | 'manual'
  status: LearningRunStatus
  period_from: string | null
  period_to: string | null
  threads_read: number
  threads_with_staff: number
  threads_handed_off: number
  proposals_made: number
  method: 'model' | 'heuristic' | null
  provider: string | null
  note: string | null
  /** Why things were left out, by reason, with a count each. */
  skipped: Record<string, number>
  errors: string[]
  requested_by: string | null
  started_at: string | null
  finished_at: string | null
}
