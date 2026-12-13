import type { ReactNode } from 'react'
import { Navigate } from 'react-router-dom'
import { useTurnoversOnly } from '@/lib/turnoversOnly'

/**
 * The workspace's front door.
 *
 * A cleaner found a greeting and little else on the dashboard, so they start
 * on Today's turnovers instead. Everyone else gets the dashboard, unchanged.
 */
export function HomeRoute({ dashboard }: { dashboard: ReactNode }) {
  const turnoversOnly = useTurnoversOnly()

  if (turnoversOnly) return <Navigate to="/turnovers" replace />

  return <>{dashboard}</>
}
