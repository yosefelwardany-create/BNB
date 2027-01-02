import { Fragment, type ReactNode } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { INBOX_POLL_MS, inboxSummaryQuery } from '@/api/queries'
import {
  BadgePercent,
  Bot,
  Building2,
  Eye,
  CalendarDays,
  ChartNoAxesCombined,
  ClipboardList,
  FileBarChart,
  Gift,
  Home,
  Inbox,
  Globe,
  KeyRound,
  Landmark,
  LayoutDashboard,
  LogOut,
  MessageCircle,
  Moon,
  Network,
  ShieldCheck,
  Sparkles,
  SprayCan,
  Star,
  UserCog,
  UserRound,
  Users,
  Wallet,
  type LucideIcon,
} from 'lucide-react'
import { useAuth } from '@/lib/auth'
import { WhatsNew } from '@/components/WhatsNew'
import { openWhatsNew } from '@/lib/whatsNew'
import { switchTheme } from '@/lib/themeSwitch'
import { toast } from '@/lib/toast'
import { AccountSelector } from '@/components/AccountSelector'
import { ViewSwitch } from '@/components/ViewSwitch'
import { setClientView } from '@/lib/clientView'
import type { Command } from '@/components/CommandPalette'
import { Shell } from '@/components/Shell'
import { useTurnoversOnly } from '@/lib/turnoversOnly'
import { initials } from '@/lib/format'
import { DEFAULT_DISPLAY } from '@/lib/datetime'
import { usePinnedNav } from '@/lib/pinnedNav'
import type { NewFeatureKey } from '@/lib/newFeatures'
import type { MeResponse } from '@/api/types'
import { usePrefetchRoute } from '@/routes/prefetch'
import { useWhatsAppUnread } from '@/api/whatsapp'

interface NavItem {
  to: string
  label: string
  icon: LucideIcon
  /** Hidden unless the signed-in user holds one of these. */
  permissions?: string[]
  /** Shown only to the platform owner, whatever permissions say. */
  platformAdminOnly?: boolean
  end?: boolean
  badge?: { count: number; label: string }
  /** A "New" label beside it, while that feature is new to this person. */
  isNew?: NewFeatureKey
  keywords?: string
  preload?: (withData: boolean) => void
}

/**
 * The owner workspace's navigation.
 *
 * Every operational screen is here and scoped to the selected client account.
 * The one section that is not about a single account is "Accounts", which is
 * where the platform owner creates clients, suspends and reinstates them and
 * manages who else administers the platform: the administration that used to
 * live in a separate console.
 */
const NAVIGATION: { section: string; items: NavItem[]; foldedByDefault?: boolean }[] = [
  {
    section: 'Operate',
    items: [
      { to: '/', label: 'Dashboard', icon: Home, end: true, isNew: 'dashboard-redesign', keywords: 'today home overview' },
      { to: '/calendar', label: 'Calendar', icon: CalendarDays, permissions: ['calendar.view'], keywords: 'availability' },
      { to: '/reservations', label: 'Reservations', icon: ClipboardList, permissions: ['reservations.view'], keywords: 'bookings stays' },
      { to: '/inbox', label: 'Inbox', icon: Inbox, permissions: ['messages.view', 'messages.send'], keywords: 'messages guests chat' },
      // Round 11: WhatsApp's threads, which the Inbox leaves out.
      { to: '/whatsapp', label: 'WhatsApp Inbox', icon: MessageCircle, permissions: ['messages.view', 'messages.send'], isNew: 'whatsapp-inbox', keywords: 'whatsapp chat messages guests phone meta business templates' },
      { to: '/operations', label: 'Operations', icon: Sparkles, permissions: ['tasks.view'], keywords: 'cleaning tasks housekeeping board' },
      { to: '/turnovers', label: 'Turnovers', icon: SprayCan, permissions: ['tasks.view', 'tasks.view_own'], isNew: 'turnovers-platform', keywords: 'cleaning turnover checkout check-in housekeeping today ready cleaner cleaners photos checklist schedule calendar' },
    ],
  },
  {
    section: 'Manage',
    items: [
      { to: '/properties', label: 'Properties', icon: Building2, permissions: ['properties.view'], keywords: 'listings units' },
      {
        to: '/agent',
        // "Guest agent" was accurate when the screen only drafted replies to
        // guests. It is now also where an operator asks their own questions
        // about a property, and somebody looking for that was not going to find
        // it under a label about guests.
        label: 'Agents',
        icon: Bot,
        permissions: ['properties.view'],
        keywords: 'ai assistant bot grok automation replies bench evals webhook ask',
      },
      { to: '/guests', label: 'Guests', icon: Users, permissions: ['guests.view'], keywords: 'people contacts' },
      { to: '/owners', label: 'Owners', icon: UserRound, permissions: ['owners.view'], keywords: 'landlords statements agreement commission' },
      { to: '/reviews', label: 'Reviews', icon: Star, permissions: ['reviews.view', 'reservations.view'], keywords: 'ratings feedback' },
      { to: '/channels', label: 'Channels', icon: Network, permissions: ['channels.view', 'channels.manage'], keywords: 'distribution airbnb booking ota hostex' },
      // Read with revenue.view; changing a property's pricing needs
      // revenue.manage, which the page checks for every control.
      { to: '/pricing', label: 'Pricing', icon: BadgePercent, permissions: ['revenue.view'], isNew: 'pricing-redesign', keywords: 'rates automatic dynamic decay last minute floor minimum price strategy' },
    ],
  },
  {
    section: 'Money',
    // Folded by default, per the Oct 1 review: the platform's point is the
    // properties and the agents running them. These are read on purpose, once a
    // week, and a sidebar giving them equal weight buries the thing people open
    // fifty times a day. Folded, never removed — and a section reopens itself
    // whenever somebody is on one of its pages.
    foldedByDefault: true,
    items: [
      {
        to: '/financials',
        label: 'Financials',
        icon: Wallet,
        permissions: ['payments.view', 'expenses.manage', 'owner_statements.view'],
        keywords: 'payments expenses ledger',
      },
      { to: '/revenue', label: 'Revenue', icon: ChartNoAxesCombined, permissions: ['revenue.view'], keywords: 'occupancy adr revpar pace' },
      { to: '/reports', label: 'Reports', icon: FileBarChart, permissions: ['reports.view'], isNew: 'reports-charts', keywords: 'exports schedules' },
    ],
  },
  {
    section: 'Configure',
    items: [
      {
        to: '/accounts',
        label: 'Accounts',
        icon: ShieldCheck,
        platformAdminOnly: true,
        keywords: 'clients organizations tenants create suspend invite administrators audit',
      },
      {
        to: '/websites',
        label: 'Websites',
        icon: Globe,
        platformAdminOnly: true,
        keywords: 'booking site direct bookings brand website publish',
      },
      {
        // Who is in the account and what each of them sees. Its own entry:
        // under "Developer" it was hidden from anybody who manages the team
        // without holding API keys or webhooks.
        to: '/team',
        label: 'Team',
        icon: UserCog,
        permissions: ['users.view'],
        keywords: 'users staff people members permissions roles invite access who can see',
      },
      {
        to: '/settings',
        label: 'Developer',
        icon: KeyRound,
        permissions: ['api_keys.manage', 'webhooks.manage', 'integrations.view'],
        keywords: 'api keys webhooks integrations settings',
      },
    ],
  },
]

const STATUS_COLOURS: Record<string, string> = {
  active: 'emerald',
  trial: 'sky',
  suspended: 'rose',
  cancelled: 'slate',
}

// A cleaner's sidebar: their turnovers and their own account. Sign out is
// in the footer. Nothing about bookings, guests, money or settings.
const TURNOVERS_ONLY_NAVIGATION: typeof NAVIGATION = [
  {
    section: 'Work',
    items: [
      { to: '/turnovers', label: 'Turnovers', icon: SprayCan, keywords: 'cleaning turnover today ready photos' },
      { to: '/settings', label: 'Your account', icon: UserRound, keywords: 'profile password display name' },
    ],
  },
]

/** Where Habitat Home is for this account, or null where it is switched off. */
function homePath(home: MeResponse['home']): string | null {
  return home === 'on' ? '/' : home === 'available' ? '/home' : null
}

/**
 * The homepage's own place in the sidebar. Habitat Home sits first wherever it
 * is switched on, at "/" when it is the homepage; the dashboard keeps its link
 * either way.
 */
function withHome(items: NavItem[], home: MeResponse['home']): NavItem[] {
  const path = homePath(home)
  if (path === null) return items

  return items.flatMap((item) =>
    item.to === '/'
      ? [
          { to: path, label: 'Home', icon: Home, end: true, isNew: 'habitat-home', keywords: 'habitat today agents ask chat brief' },
          { ...item, to: home === 'on' ? '/dashboard' : '/', icon: LayoutDashboard },
        ]
      : [item],
  )
}

export function AppLayout({ children }: { children: ReactNode }) {
  const { session, organizations, signOut, switchOrganization, canAny } = useAuth()
  const turnoversOnly = useTurnoversOnly()
  const navigate = useNavigate()
  const { pathname } = useLocation()
  const prefetchRoute = usePrefetchRoute()

  const isPlatformAdmin = session?.is_platform_admin === true
  const display = session?.user.display ?? DEFAULT_DISPLAY

  // Pages this person pinned to the top of the sidebar, kept on their
  // account. The sidebar draws only the ones in the navigation below, so a
  // pinned page this person may no longer open is never shown.
  const pins = usePinnedNav()

  // Chats the agent handed to a person, on the Inbox link wherever somebody
  // is. Polled like the bell, so a hand-off is seen without opening the inbox.
  // This is the only poller of the counts: the inbox page and the dashboard's
  // attention card read the same cache entry.
  const readsInbox = canAny(['messages.view', 'messages.send'])
  const inboxSummary = useQuery({
    ...inboxSummaryQuery(),
    enabled: readsInbox && session?.organization != null,
    refetchInterval: INBOX_POLL_MS,
  })
  const needsHelp = inboxSummary.data?.data.needs_help ?? 0
  // Round 11: unread WhatsApp conversations, on the WhatsApp Inbox link.
  const whatsappUnread = useWhatsAppUnread(readsInbox && session?.organization != null)

  const groups: { section: string; items: NavItem[]; foldedByDefault?: boolean }[] = (
    turnoversOnly ? TURNOVERS_ONLY_NAVIGATION : NAVIGATION
  ).map((group) => ({
    section: group.section,
    foldedByDefault: group.foldedByDefault,
    items: withHome(group.items, session?.home)
      .filter((item) => {
        if (item.platformAdminOnly === true) return isPlatformAdmin

        return item.permissions === undefined || canAny(item.permissions)
      })
      .map((item) => ({
        ...item,
        preload: (withData: boolean) => prefetchRoute(item.to, withData),
        ...(item.to === '/inbox' && needsHelp > 0
          ? { badge: { count: needsHelp, label: `${needsHelp} conversation(s) the agent handed to a person` } }
          : {}),
        ...(item.to === '/whatsapp' && whatsappUnread > 0
          ? { badge: { count: whatsappUnread, label: `${whatsappUnread} unread WhatsApp conversation(s)` } }
          : {}),
      })),
  })).filter((group) => group.items.length > 0)

  const organizationId = session?.organization?.id

  const commands: Command[] = [
    ...groups.flatMap((group) =>
      group.items.map((item) => ({
        id: `nav:${item.to}`,
        label: item.label,
        group: 'Go to',
        icon: item.icon,
        hint: group.section,
        keywords: item.keywords,
        run: () => void navigate(item.to),
      })),
    ),
    ...organizations
      .filter((organization) => organization.id !== organizationId)
      .map((organization) => ({
        id: `org:${organization.id}`,
        label: `Switch to ${organization.name}`,
        group: 'Accounts',
        icon: Landmark,
        keywords: 'account client organization company switch',
        run: () => {
          void switchOrganization(organization.id).then(() => {
            // A path from the previous account may carry its ids.
            void navigate('/')
            toast(`Now managing ${organization.name}`)
          })
        },
      })),
    ...(isPlatformAdmin && organizationId !== undefined
      ? [
          {
            id: 'client-view',
            label: 'See this account as its client does',
            group: 'Accounts',
            icon: Eye,
            keywords: 'client view preview portal read-only owner',
            run: () => {
              setClientView(true)
              void navigate('/')
            },
          },
        ]
      : []),
    {
      id: 'theme',
      label: 'Toggle light and dark theme',
      group: 'Interface',
      icon: Moon,
      keywords: 'dark mode light mode appearance',
      run: () => switchTheme(),
    },
    {
      id: 'whats-new',
      label: "What's new",
      group: 'Interface',
      icon: Gift,
      keywords: 'changelog updates release notes new features',
      run: openWhatsNew,
    },
    {
      id: 'sign-out',
      label: 'Sign out',
      group: 'Account',
      icon: LogOut,
      keywords: 'log out logout exit',
      run: () => void signOut(),
    },
  ]

  const organization = session?.organization ?? null

  return (
    <Shell
      brandSub={isPlatformAdmin ? 'Owner workspace' : undefined}
      account={isPlatformAdmin ? <AccountSelector /> : undefined}
      groups={groups}
      pins={pins}
      commands={commands}
      ambient={session?.user.display?.background_animation !== false}
      bare={!turnoversOnly && pathname === homePath(session?.home)}
      header={
        <div className="topbar__org">
          {/* The account every screen below is about. For the platform owner
              this is the selected client; saying so in the top bar means no
              screen can be read without knowing whose it is. */}
          {isPlatformAdmin && organization !== null && <span className="small faint">Managing</span>}
          <strong>{organization?.name ?? (isPlatformAdmin ? 'No account selected' : '')}</strong>
          {organization !== null && (
            <span className={`chip chip--${STATUS_COLOURS[organization.status] ?? 'slate'}`}>
              {organization.status}
            </span>
          )}

          {/* The platform owner can see the account as its client does. */}
          {isPlatformAdmin && organization !== null && <ViewSwitch />}

          {/* Staff of a client with more than one company. The platform owner
              switches from the sidebar instead. */}
          {!isPlatformAdmin && organizations.length > 1 && (
            <select
              value={organizationId ?? ''}
              onChange={(event) => {
                const next = organizations.find((candidate) => candidate.id === event.target.value)
                void switchOrganization(event.target.value).then(() => {
                  void navigate('/')
                  if (next !== undefined) toast(`Switched to ${next.name}`)
                })
              }}
              aria-label="Switch organization"
            >
              {organizations.map((candidate) => (
                <option key={candidate.id} value={candidate.id}>
                  {candidate.name}
                </option>
              ))}
            </select>
          )}
        </div>
      }
      footer={
        <>
          <div className="user-card">
            <span className="avatar" aria-hidden="true">
              {initials(session?.user.name)}
            </span>
            <div className="user-card__text">
              <div className="small strong truncate">{session?.user.name}</div>
              <div className="small faint truncate">
                {isPlatformAdmin ? 'Platform owner' : organization?.name}
              </div>
            </div>
          </div>

          {/* What changed lately, for this person's role; opens by itself
              after a deploy that brought them something. */}
          <WhatsNew />

          <button type="button" className="btn btn--ghost btn--sm" onClick={() => void signOut()}>
            <LogOut size={16} className="nav-link__icon" aria-hidden />
            <span className="btn__label">Sign out</span>
          </button>
        </>
      }
    >
      {/*
        Keyed by the person's date style and clock, so choosing another one in
        Settings > Display rewrites every date on the page at once.
      */}
      <Fragment key={`${display.date_style}-${display.clock}`}>{children}</Fragment>
    </Shell>
  )
}
