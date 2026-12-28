import type { Check, CheckAngle } from './api'

/** Somebody still has something to photograph, or an answer is on its way. */
export const isOpen = (check: Pick<Check, 'status'>) => ['in_progress', 'needs_fix', 'needs_review'].includes(check.status)

/** Not photographed yet, or the photo could not be used. */
export const needsPhoto = (angle: CheckAngle) => angle.shot === null || angle.shot.status === 'open' || angle.shot.status === 'retake'

/** Has to be put right first, then photographed again. */
export const needsFix = (angle: CheckAngle) => angle.shot?.status === 'fail'

export const isWaiting = (check: Check) => check.angles.some((angle) => angle.shot?.status === 'checking')

export interface Step {
  title: string
  body: string
  tone: 'plain' | 'good' | 'bad' | 'wait'
  /** The angles the main button walks through, and what it says. */
  queue: string[]
  action: string | null
}

/** Where a check stands, in the words the supervisor needs next. */
export function nextStep(check: Check): Step {
  const toShoot = check.angles.filter(needsPhoto).map((angle) => angle.id)
  const toFix = check.angles.filter(needsFix).map((angle) => angle.id)
  const count = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`
  const step = (tone: Step['tone'], title: string, body: string, queue: string[] = [], action: string | null = null): Step => ({
    tone,
    title,
    body,
    queue,
    action,
  })

  if (check.status === 'passed' || check.status === 'approved') {
    const open = check.task?.checklist_open ?? []
    if (check.task !== null && check.task.status !== 'completed' && open.length > 0) {
      return step('wait', 'Photos passed', `The cleaner can mark the clean ready once the checklist is done. ${open.length === 1 ? open[0] : `${open.length} steps are still open.`}`)
    }

    return step('good', check.status === 'passed' ? 'Passed' : 'Approved by a manager', check.task === null ? 'The apartment matches its standard.' : 'The clean is closed.')
  }
  if (check.status === 'recorded') {
    return step('good', 'Recorded', 'Operations can see how the guest left the apartment.')
  }
  if (toShoot.length > 0) {
    const started = toShoot.length < check.angles.length

    return step(
      'plain',
      `${count(toShoot.length, 'photo', 'photos')} to take`,
      'Stand where the reference photo was taken and line the picture up.',
      toShoot,
      started ? 'Continue' : 'Start taking photos',
    )
  }
  if (isWaiting(check)) {
    return step('wait', 'Checking the photos', 'This usually takes under a minute. You can keep the app open.')
  }
  if (toFix.length > 0) {
    return step(
      'bad',
      `${count(toFix.length, 'place needs', 'places need')} fixing`,
      'Send the notes below to the cleaner. Once it is done, take those photos again.',
      toFix,
      'It is fixed: take photos again',
    )
  }

  return step('wait', 'Waiting for a manager', 'The AI could not check every photo. A manager has been asked to look.')
}

/** The angles left to photograph after this one. */
export const queueAfter = (queue: string[], angleId: string) => queue.slice(queue.indexOf(angleId) + 1)

/** The notes as text, to share with the cleaner. */
export function fixNotes(check: Check): string {
  const place = check.unit === null ? check.property.name : `${check.property.name}, ${check.unit.name}`
  const lines = check.angles.filter(needsFix).flatMap((angle) => [
    '',
    `${angle.room} (${angle.name})`,
    ...(angle.shot?.findings ?? [])
      .filter((finding) => finding.status === 'open' && finding.kind !== 'damage')
      .map((finding) => `- ${finding.fix ?? finding.note}${finding.location === null ? '' : ` (${finding.location})`}`),
  ])

  return [`${place}: to fix`, ...lines].join('\n')
}
