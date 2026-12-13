import { useAuth } from '@/lib/auth'

/** Any of these means the dashboard and the wider workspace have something for them. */
const DASHBOARD_WORK = ['tasks.view', 'reservations.view', 'messages.view', 'messages.send', 'revenue.view']

/**
 * Whether this person's work is their own cleans and nothing else: a cleaner
 * (`tasks.view_own`, and none of bookings, messages, revenue or the whole
 * task board). Their sidebar is Turnovers and their own account; their front
 * door is Today's turnovers.
 */
export function useTurnoversOnly(): boolean {
  const { session, can, canAny } = useAuth()

  return session !== null && session.is_platform_admin !== true && can('tasks.view_own') && !canAny(DASHBOARD_WORK)
}
