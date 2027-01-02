import type { ComponentProps } from 'react'
import { apiRequestsInFlight, currentAuth, whenApiIdle } from '@/api/client'
import { lazyPage } from '@/routes/lazyPage'
import { readHint } from '@/routes/sessionHint'

/**
 * Every screen, each in its own chunk.
 *
 * Only the shell (sidebar, top bar, sign-in state) is in the bundle that every
 * visit downloads. The rest arrives per route, and usually before it is asked
 * for: see `preloadRoute` and the nav links.
 */

// Signed out.
export const LoginPage = lazyPage(() => import('@/pages/LoginPage').then((m) => m.LoginPage))
export const RegisterPage = lazyPage(() => import('@/pages/RegisterPage').then((m) => m.RegisterPage))
export const ForgotPasswordPage = lazyPage(() => import('@/pages/PasswordResetPage').then((m) => m.ForgotPasswordPage))
export const ResetPasswordPage = lazyPage(() => import('@/pages/PasswordResetPage').then((m) => m.ResetPasswordPage))
export const AcceptInvitationPage = lazyPage(() =>
  import('@/pages/AcceptInvitationPage').then((m) => m.AcceptInvitationPage),
)

// The workspace.
export const HomePage = lazyPage(() => import('@/pages/HomePage').then((m) => m.HomePage))
export const DashboardPage = lazyPage(() => import('@/pages/DashboardPage').then((m) => m.DashboardPage))
export const CalendarPage = lazyPage(() => import('@/pages/CalendarPage').then((m) => m.CalendarPage))
export const ReservationsPage = lazyPage(() => import('@/pages/ReservationsPage').then((m) => m.ReservationsPage))
export const InboxPage = lazyPage(() => import('@/pages/InboxPage').then((m) => m.InboxPage))
export const ScheduledTemplatesPage = lazyPage(() =>
  import('@/pages/ScheduledTemplatesPage').then((m) => m.ScheduledTemplatesPage),
)
// Round 11: the WhatsApp Inbox and its connection.
export const WhatsAppInboxPage = lazyPage(() => import('@/pages/WhatsAppInboxPage').then((m) => m.WhatsAppInboxPage))
export const WhatsAppConnectionPage = lazyPage(() =>
  import('@/pages/WhatsAppConnectionPage').then((m) => m.WhatsAppConnectionPage),
)
export const OperationsPage = lazyPage(() => import('@/pages/OperationsPage').then((m) => m.OperationsPage))
export const TurnoversPage = lazyPage(() => import('@/pages/TurnoversPage').then((m) => m.TurnoversPage))
export const TurnoverCleanersPage = lazyPage(() =>
  import('@/pages/turnovers/CleanersTab').then((m) => m.CleanersTab),
)
export const TurnoverChecklistsPage = lazyPage(() =>
  import('@/pages/turnovers/ChecklistsTab').then((m) => m.ChecklistsTab),
)
export const PhotoChecksPage = lazyPage(() =>
  import('@/pages/turnovers/PhotoChecksTab').then((m) => m.PhotoChecksTab),
)
export const PropertiesPage = lazyPage(() => import('@/pages/PropertiesPage').then((m) => m.PropertiesPage))
export const AgentsPage = lazyPage(() => import('@/pages/AgentsPage').then((m) => m.AgentsPage))
export const GuestsPage = lazyPage(() => import('@/pages/GuestsPage').then((m) => m.GuestsPage))
export const OwnersPage = lazyPage(() => import('@/pages/OwnersPage').then((m) => m.OwnersPage))
export const ReviewsPage = lazyPage(() => import('@/pages/ReviewsPage').then((m) => m.ReviewsPage))
export const ChannelsPage = lazyPage(() => import('@/pages/ChannelsPage').then((m) => m.ChannelsPage))
export const PricingPage = lazyPage(() => import('@/pages/PricingPage').then((m) => m.PricingPage))
export const FinancialsPage = lazyPage(() => import('@/pages/FinancialsPage').then((m) => m.FinancialsPage))
export const RevenuePage = lazyPage(() => import('@/pages/RevenuePage').then((m) => m.RevenuePage))
export const ReportsPage = lazyPage(() => import('@/pages/ReportsPage').then((m) => m.ReportsPage))
export const SettingsPage = lazyPage<NonNullable<ComponentProps<typeof import('@/pages/SettingsPage').SettingsPage>>>(() =>
  import('@/pages/SettingsPage').then((m) => m.SettingsPage),
)
export const AccountsPage = lazyPage(() => import('@/pages/AccountsPage').then((m) => m.AccountsPage))
export const WebsitesPage = lazyPage(() => import('@/pages/WebsitesPage').then((m) => m.WebsitesPage))
export const SiteEditorPage = lazyPage(() => import('@/pages/site-editor/SiteEditor').then((m) => m.SiteEditorPage))

// The client portal.
export const OwnerOverviewPage = lazyPage(() =>
  import('@/pages/owner/OwnerOverviewPage').then((m) => m.OwnerOverviewPage),
)
export const OwnerPropertiesPage = lazyPage(() =>
  import('@/pages/owner/OwnerPropertiesPage').then((m) => m.OwnerPropertiesPage),
)
export const OwnerCalendarPage = lazyPage(() =>
  import('@/pages/owner/OwnerCalendarPage').then((m) => m.OwnerCalendarPage),
)
export const OwnerMoneyPage = lazyPage(() => import('@/pages/owner/OwnerMoneyPage').then((m) => m.OwnerMoneyPage))
export const OwnerWebsitePage = lazyPage<ComponentProps<typeof import('@/pages/owner/OwnerWebsitePage').OwnerWebsitePage>>(
  () => import('@/pages/owner/OwnerWebsitePage').then((m) => m.OwnerWebsitePage),
)
export const OwnerSiteEditorPage = lazyPage(() =>
  import('@/pages/owner/OwnerWebsitePage').then((m) => m.OwnerSiteEditorPage),
)

type Preload = () => Promise<unknown>

/** The workspace's screens by the address the sidebar links to. */
const WORKSPACE: Record<string, Preload> = {
  '/home': HomePage.preload,
  '/dashboard': DashboardPage.preload,
  '/calendar': CalendarPage.preload,
  '/reservations': ReservationsPage.preload,
  '/inbox': InboxPage.preload,
  '/inbox/scheduled-templates': ScheduledTemplatesPage.preload,
  '/whatsapp': WhatsAppInboxPage.preload,
  '/whatsapp/connection': WhatsAppConnectionPage.preload,
  '/operations': OperationsPage.preload,
  '/turnovers': TurnoversPage.preload,
  '/turnovers/cleaners': TurnoverCleanersPage.preload,
  '/turnovers/photo-checks': PhotoChecksPage.preload,
  '/turnovers/checklists': TurnoverChecklistsPage.preload,
  '/properties': PropertiesPage.preload,
  '/agent': AgentsPage.preload,
  '/guests': GuestsPage.preload,
  '/owners': OwnersPage.preload,
  '/reviews': ReviewsPage.preload,
  '/channels': ChannelsPage.preload,
  '/pricing': PricingPage.preload,
  '/financials': FinancialsPage.preload,
  '/revenue': RevenuePage.preload,
  '/reports': ReportsPage.preload,
  '/settings': SettingsPage.preload,
  '/team': SettingsPage.preload,
  '/accounts': AccountsPage.preload,
  '/websites': WebsitesPage.preload,
}

/** The client portal's, which reuses some of the same addresses. */
const PORTAL: Record<string, Preload> = {
  '/': OwnerOverviewPage.preload,
  '/properties': OwnerPropertiesPage.preload,
  '/calendar': OwnerCalendarPage.preload,
  '/money': OwnerMoneyPage.preload,
  '/website': OwnerWebsitePage.preload,
}

const SIGNED_OUT: Record<string, Preload> = {
  '/login': LoginPage.preload,
  '/register': RegisterPage.preload,
  '/forgot-password': ForgotPasswordPage.preload,
  '/reset-password': ResetPasswordPage.preload,
}

export type RouteArea = 'workspace' | 'portal' | 'signed-out'

const AREAS: Record<RouteArea, Record<string, Preload>> = {
  workspace: WORKSPACE,
  portal: PORTAL,
  'signed-out': SIGNED_OUT,
}

/**
 * Start downloading the screen at an address. Unknown addresses are ignored:
 * this is a head start, never a requirement.
 */
export function preloadRoute(path: string, area: RouteArea = 'workspace'): void {
  const table = AREAS[area]
  const address = path.split(/[?#]/)[0]?.replace(/\/+$/, '') || '/'
  // The homepage is Habitat Home for some and the dashboard for the rest.
  const clean =
    area === 'workspace' && address === '/' ? (readHint()?.home === true ? '/home' : '/dashboard') : address

  if (area === 'workspace' && /^\/websites\/[^/]+\/edit$/.test(clean)) {
    void SiteEditorPage.preload().catch(() => undefined)
    return
  }

  const preload = table[clean]
  // A failure here is not reported: the route itself asks again and shows it.
  if (preload !== undefined) void preload().catch(() => undefined)
}

/** The address inside the application, without the /app it is served under. */
function appPath(): string {
  const base = import.meta.env.BASE_URL.replace(/\/$/, '')
  const path = window.location.pathname

  return base !== '' && path.startsWith(base) ? path.slice(base.length) || '/' : path
}

/**
 * At start-up, fetch the code for the screen being opened while the session
 * is still being checked, rather than after: the two used to happen one after
 * the other, and the session check alone takes a second or more.
 *
 * Signed out, every address but a handful ends on the sign-in screen.
 */
export function preloadInitialRoute(): void {
  const path = appPath()

  if (currentAuth()?.token) {
    preloadRoute(path)
    return
  }

  if (path in SIGNED_OUT) preloadRoute(path, 'signed-out')
  else if (!path.startsWith('/invitations/')) void LoginPage.preload().catch(() => undefined)
}

/** How long the API must stay quiet before the background downloads start. */
const QUIET_MS = 500

/** The latest they start, for a screen whose polling never leaves it quiet. */
const LATEST_MS = 15000

/**
 * Once the first screen has its data and the browser is idle, fetch the
 * screens people open most, so the first visit to each does not wait on a
 * download. Touch screens have no hover to start it any earlier.
 *
 * Not before: on a slow connection these downloads would compete with the
 * data the person is waiting for. The session check and the screen's own
 * requests follow one another, so the API has to stay quiet for a moment, not
 * just be quiet once.
 */
export function preloadCommonRoutes(load: (path: string) => void = preloadRoute): void {
  if (!currentAuth()?.token) return

  let started = false
  const run = () => {
    if (started) return
    started = true
    for (const path of ['/inbox', '/calendar', '/reservations', '/']) load(path)
  }

  const whenIdle = () => {
    if (typeof window.requestIdleCallback === 'function') window.requestIdleCallback(run, { timeout: 5000 })
    else window.setTimeout(run, 0)
  }

  const waitForQuiet = () => {
    if (started) return
    whenApiIdle(() => window.setTimeout(() => (apiRequestsInFlight() === 0 ? whenIdle() : waitForQuiet()), QUIET_MS))
  }

  waitForQuiet()
  window.setTimeout(whenIdle, LATEST_MS)
}
