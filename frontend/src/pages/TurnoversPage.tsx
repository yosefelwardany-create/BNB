import { useSearchParams } from 'react-router-dom'
import { useAuth } from '@/lib/auth'
import { CleanerPortal } from '@/pages/turnovers/CleanerPortal'
import { HostTurnovers } from '@/pages/turnovers/HostTurnovers'

/**
 * Turnovers: two screens behind one address.
 *
 * Somebody who runs the whole operation (`tasks.view`) gets the host's
 * command view: the schedule, the cleaners and the checklists. A cleaner
 * (`tasks.view_own` alone) gets their own portal, built for a phone, which
 * never shows payouts, prices, the inbox or settings.
 *
 * A host can look through a cleaner's eyes with `?view_as=<user id>` (or
 * `?view_as=sample`). That renders the cleaner portal in preview: the server
 * answers as that cleaner would be answered, and refuses every change.
 */
export function TurnoversPage() {
  const { can } = useAuth()
  const [params] = useSearchParams()
  const viewAs = params.get('view_as')

  if (!can('tasks.view') || viewAs !== null) return <CleanerPortal viewAs={can('tasks.view') ? viewAs : null} />

  return <HostTurnovers />
}
