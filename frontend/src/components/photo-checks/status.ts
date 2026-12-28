import type { CheckKind, CheckStatus, Finding, ShotStatus } from '@/api/photoChecks'

export const CHECK_COLOUR: Record<CheckStatus, string> = {
  in_progress: 'sky',
  needs_fix: 'rose',
  needs_review: 'amber',
  passed: 'emerald',
  approved: 'indigo',
  recorded: 'slate',
}

export const SHOT_COLOUR: Record<ShotStatus, string> = {
  open: 'zinc',
  checking: 'sky',
  pass: 'emerald',
  fail: 'rose',
  retake: 'amber',
  unchecked: 'amber',
}

export const KIND_LABEL: Record<CheckKind, string> = { cleaning: 'After cleaning', checkout: 'After checkout' }

export const FINDING_LABEL: Record<Finding['kind'], string> = {
  cleanliness: 'Not clean',
  arrangement: 'Out of place',
  missing: 'Missing',
  damage: 'Possible damage',
}

/** What a photo's answer means; a checkout photo is recorded, not passed. */
export function shotLabel(status: ShotStatus, kind: CheckKind): string {
  switch (status) {
    case 'checking':
      return 'Checking…'
    case 'pass':
      return kind === 'checkout' ? 'Recorded' : 'Passed'
    case 'fail':
      return 'Needs fixing'
    case 'retake':
      return 'Being taken again'
    case 'unchecked':
      return 'Not checked by the AI'
    default:
      return 'Not taken yet'
  }
}
