import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import {
  BadgePercent,
  Bot,
  CalendarX2,
  FileBarChart,
  Inbox,
  Plus,
  Sparkles,
  type LucideIcon,
} from 'lucide-react'
import { inboxSummaryQuery } from '@/api/queries'
import { useAuth } from '@/lib/auth'
import { usePrefetchRoute } from '@/routes/prefetch'
import { usePreloadIntent } from '@/routes/usePreloadIntent'

interface Action {
  to: string
  label: string
  icon: LucideIcon
  allowed: boolean
  /** A count beside the label, such as guests waiting. */
  count?: number
  hint: string
}

/**
 * The things people come to the dashboard to start: each a link to where it
 * is done, already in the right state (the new-booking form open, the inbox
 * on the guests still waiting). Only what this person may do is offered; a
 * button somebody is not allowed to press is clutter.
 *
 * Links, so the keyboard reaches each in turn and the browser's own "open in
 * a new tab" works; each gets its screen ready on hover or focus.
 */
export function QuickActions() {
  const { can, canAny } = useAuth()
  const readsInbox = canAny(['messages.view', 'messages.send'])
  const inbox = useQuery({ ...inboxSummaryQuery(), enabled: can('messages.view') })
  const waiting = inbox.data?.data.awaiting_reply

  const actions: Action[] = [
    {
      to: '/reservations?new=1',
      label: 'New reservation',
      icon: Plus,
      allowed: can('reservations.create'),
      hint: 'Record a booking taken elsewhere',
    },
    {
      to: '/inbox?filter=awaiting_reply',
      label: 'Open inbox',
      icon: Inbox,
      allowed: readsInbox,
      count: waiting,
      hint: 'Guests waiting for a reply',
    },
    {
      to: '/calendar',
      label: 'Block dates',
      icon: CalendarX2,
      allowed: can('calendar.view') && can('calendar.update'),
      hint: 'Close nights on the calendar',
    },
    { to: '/pricing', label: 'Pricing', icon: BadgePercent, allowed: can('revenue.view'), hint: 'Prices and suggestions' },
    { to: '/operations', label: "Today's tasks", icon: Sparkles, allowed: can('tasks.view'), hint: 'Cleaning and maintenance' },
    { to: '/agent', label: 'Agents', icon: Bot, allowed: can('properties.view'), hint: 'What each property’s agent does' },
    { to: '/reports', label: 'Reports', icon: FileBarChart, allowed: can('reports.view'), hint: 'Exports and schedules' },
  ]

  const shown = actions.filter((action) => action.allowed)

  if (shown.length === 0) return null

  return (
    <nav className="hero__actions" aria-label="Quick actions">
      {shown.map((action) => (
        <QuickAction key={action.to} action={action} />
      ))}
    </nav>
  )
}

function QuickAction({ action }: { action: Action }) {
  const prefetchRoute = usePrefetchRoute()
  const intent = usePreloadIntent((withData) => prefetchRoute(action.to, withData))
  const Icon = action.icon
  const counted = action.count !== undefined && action.count > 0

  return (
    <Link to={action.to} className="hero__action" title={action.hint} {...intent}>
      <Icon size={16} aria-hidden />
      {action.label}
      {counted && (
        <span className="hero__action-count" aria-label={`${action.count} waiting`}>
          {action.count}
        </span>
      )}
    </Link>
  )
}
