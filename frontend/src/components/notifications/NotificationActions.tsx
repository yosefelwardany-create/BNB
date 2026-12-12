import { useQuery } from '@tanstack/react-query'
import { api } from '@/api/client'
import type { NotificationAction } from '@/api/changeRequests'
import type { AppNotification } from '@/api/types'
import { ChangeRequestCard } from '@/components/changeRequests/ChangeRequestCard'
import { DrawerDraft } from './DrawerDraft'

/** The notifications that can be acted on from the bell. */
const ACTIONABLE = new Set(['reservation.alteration_request', 'agent.held'])

/**
 * What can be done about a notification without opening its thread: a change
 * request to accept or decline, a held reply to send, edit or discard.
 *
 * The notification is only a record of what happened, so the state is read
 * now, when the drawer shows it: a request answered in the thread shows how
 * it ended, a draft a colleague sent shows who sent it. Acting goes through
 * the thread's own endpoints, with the same confirmations and permissions;
 * the notification is marked read once something was done.
 */
export function NotificationActions({
  notification,
  onActed,
  onNavigate,
}: {
  notification: AppNotification
  /** Something was done about it: mark it read. */
  onActed: () => void
  /** Leaving for the thread: close the drawer. */
  onNavigate?: () => void
}) {
  const actionable = ACTIONABLE.has(notification.type)

  const query = useQuery({
    queryKey: ['notifications', 'action', notification.id],
    queryFn: () => api.get<{ data: NotificationAction }>(`notifications/${notification.id}/action`),
    enabled: actionable,
    staleTime: 0,
  })

  if (!actionable) return null
  if (query.isError) return null
  if (query.data === undefined) return <div className="bell__action bell__action--loading" aria-hidden />

  const action = query.data.data

  switch (action.kind) {
    case 'change_request':
      return (
        <div className="bell__action">
          <ChangeRequestCard
            request={action.request}
            reservationId={action.reservation_id}
            canAnswer={action.can_answer}
            onAnswered={() => {
              onActed()
              void query.refetch()
            }}
          />
        </div>
      )
    case 'held_draft':
      return (
        <div className="bell__action">
          <DrawerDraft
            action={action}
            onActed={() => {
              onActed()
              void query.refetch()
            }}
            onChanged={() => void query.refetch()}
            onNavigate={onNavigate}
          />
        </div>
      )
    case 'gone':
    case 'unavailable':
      return <p className="bell__action small faint">{action.message}</p>
    default:
      return null
  }
}
