import type { ReactNode } from 'react'
import { Navigate } from 'react-router-dom'
import { useAuth } from '@/lib/auth'
import { useTurnoversOnly } from '@/lib/turnoversOnly'

/**
 * The workspace's front door.
 *
 * A cleaner found a greeting and little else on the dashboard, so they start
 * on Today's turnovers instead. Everyone else gets Habitat Home where it is
 * switched on as the homepage, and the dashboard, unchanged, where it is not.
 */
export function HomeRoute({ dashboard, home }: { dashboard: ReactNode; home?: ReactNode }) {
  const turnoversOnly = useTurnoversOnly()
  const { session } = useAuth()

  if (turnoversOnly) return <Navigate to="/turnovers" replace />

  return <>{session?.home === 'on' && home !== undefined ? home : dashboard}</>
}
