/**
 * Where a turnover stands, in the words a host and a cleaner use.
 * Mirrors App\Domain\Operations\Enums\TurnoverState on the server, which is
 * the only place a state is decided; the client only names and colours it.
 */
export type TurnoverState =
  | 'unassigned'
  | 'scheduled'
  | 'accepted'
  | 'in_progress'
  | 'ready'
  | 'issue_flagged'
  | 'needs_reclean'
  | 'cancelled'

export const TURNOVER_STATES: TurnoverState[] = [
  'unassigned',
  'scheduled',
  'accepted',
  'in_progress',
  'ready',
  'issue_flagged',
  'needs_reclean',
  'cancelled',
]

export const TURNOVER_STATE_LABELS: Record<TurnoverState, string> = {
  unassigned: 'Unassigned',
  scheduled: 'Scheduled',
  accepted: 'Accepted',
  in_progress: 'In progress',
  ready: 'Ready',
  issue_flagged: 'Issue flagged',
  needs_reclean: 'Needs re-clean',
  cancelled: 'Cancelled',
}

/** Chip colour per state (see components/Chip), the same as the server's. */
export const TURNOVER_STATE_COLOURS: Record<TurnoverState, string> = {
  unassigned: 'orange',
  scheduled: 'sky',
  accepted: 'indigo',
  in_progress: 'amber',
  ready: 'emerald',
  issue_flagged: 'rose',
  needs_reclean: 'rose',
  cancelled: 'zinc',
}
