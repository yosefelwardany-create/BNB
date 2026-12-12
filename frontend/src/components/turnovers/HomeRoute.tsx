import type { ReactNode } from 'react'
import { Navigate } from 'react-router-dom'
import { useAuth } from '@/lib/auth'

/** Any of these means the dashboard has something for them. */
const DASHBOARD_WORK = ['tasks.view', 'reservations.view', 'messages.view', 'messages.send', 'revenue.view']

/**
 * The workspace's front door.
 *
 * Somebody whose work is their own cleans (a cleaner: `tasks.view_own`, and
 * none of bookings, messages, revenue or the whole task board) found a
 * greeting and little else on the dashboard. They start on Today's
 * turnovers instead. Everyone else gets the dashboard, unchanged.
 */
export function HomeRoute({ dashboard }: { dashboard: ReactNode }) {
  const { session, can, canAny } = useAuth()

  const turnoversOnly =
    session !== null &&
    session.is_platform_admin !== true &&
    can('tasks.view_own') &&
    !canAny(DASHBOARD_WORK)

  if (turnoversOnly) return <Navigate to="/turnovers" replace />

  return <>{dashboard}</>
}
