import { useEffect } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { Navigate, Route, Routes, useLocation, useMatch } from 'react-router-dom'
import { useAuth } from '@/lib/auth'
import { useTurnoversOnly } from '@/lib/turnoversOnly'
import { useClientView } from '@/lib/clientView'
import { AppLayout } from '@/components/AppLayout'
import { BrandMark, BrandWordmark } from '@/components/BrandMark'
import { OwnerLayout } from '@/components/OwnerLayout'
import {
  AcceptInvitationPage,
  AccountsPage,
  AgentsPage,
  CalendarPage,
  ChannelsPage,
  DashboardPage,
  FinancialsPage,
  ForgotPasswordPage,
  GuestsPage,
  HomePage,
  InboxPage,
  LoginPage,
  OperationsPage,
  OwnerCalendarPage,
  OwnerMoneyPage,
  OwnerOverviewPage,
  OwnerPropertiesPage,
  OwnerSiteEditorPage,
  OwnerWebsitePage,
  OwnersPage,
  PricingPage,
  PropertiesPage,
  RegisterPage,
  ReportsPage,
  ReservationsPage,
  ResetPasswordPage,
  RevenuePage,
  ReviewsPage,
  ScheduledTemplatesPage,
  SettingsPage,
  SiteEditorPage,
  PhotoChecksPage,
  TurnoverChecklistsPage,
  TurnoverCleanersPage,
  TurnoversPage,
  WebsitesPage,
  WhatsAppConnectionPage,
  WhatsAppInboxPage,
} from '@/routes/pages'
import { HomeRoute } from '@/components/turnovers/HomeRoute'
import { RouteBoundary } from '@/routes/RouteBoundary'
import { prefetchAtStartup, rememberSession } from '@/routes/prefetch'

/*
  Every screen is its own chunk (see routes/pages). The shell around them is
  not: it is the first thing drawn, and it draws the skeleton a screen shows
  while its code arrives. Screens that take the whole window, and the signed-out
  ones, wait behind the splash instead.
*/

function Splash() {
  return (
    <div className="auth">
      <div className="splash">
        <BrandMark size={64} />
        <span className="splash__word">
          <BrandWordmark height={26} />
          <span className="sr-only">Habitat</span>
        </span>
        <span className="muted small">Loading…</span>
      </div>
    </div>
  )
}

export function App() {
  const { session, loading } = useAuth()
  const clientView = useClientView()
  const client = useQueryClient()
  const location = useLocation()

  // The opening screen's data is asked for alongside the session check, not
  // after it (see routes/prefetch). Once per page load.
  useEffect(() => {
    if (loading) prefetchAtStartup(location.pathname, client)
  }, [loading, location.pathname, client])

  // What the next start-up needs to do the same.
  useEffect(() => {
    if (!loading) rememberSession(session)
  }, [loading, session])

  if (loading) {
    return <Splash />
  }

  if (session === null) {
    return (
      <RouteBoundary fallback={<Splash />}>
        <Routes>
          <Route path="/login" element={<LoginPage />} />
          <Route path="/register" element={<RegisterPage />} />
          <Route path="/forgot-password" element={<ForgotPasswordPage />} />
          <Route path="/reset-password" element={<ResetPasswordPage />} />
          {/*
            Reachable signed out by definition — the invitation is how somebody
            without an account gets one.
          */}
          <Route path="/invitations/:token" element={<AcceptInvitationPage />} />
          <Route path="*" element={<Navigate to="/login" replace />} />
        </Routes>
      </RouteBoundary>
    )
  }

  /*
    The platform owner always gets the owner workspace, whatever portal any
    membership of theirs says. They operate every client account from it, with
    the sidebar choosing which; the client portal below is for clients.
  */
  if (session.is_platform_admin) {
    // The client view of the selected account: the client's own screens, read
    // through the same portal endpoints, with a switch back. Needs an account.
    if (clientView && session.organization !== null) {
      return <OwnerRoutes preview />
    }

    return <TenantRoutes />
  }

  /*
    A client gets their own read-only screens, not the management interface.

    Decided by the membership's portal rather than by a role name or a
    permission count: the server records which portal a person belongs to and
    returns it at sign-in. This is a courtesy, not the control. A client's role
    holds no permissions and the server refuses every write from a client
    membership, so typing a management URL gets the server's refusal rather
    than a screen that works.
  */
  if (session.membership?.default_portal === 'owner') {
    return <OwnerRoutes />
  }

  return <TenantRoutes />
}

function OwnerRoutes({ preview = false }: { preview?: boolean }) {
  const editingSite = useMatch('/website/:websiteId/edit')

  // A client's own site in the page builder, which takes the whole window.
  // Not in the platform owner's client view: they edit it from Websites.
  if (editingSite !== null && !preview) {
    return (
      <RouteBoundary fallback={<Splash />}>
        <Routes>
          <Route path="/website/:websiteId/edit" element={<OwnerSiteEditorPage />} />
        </Routes>
      </RouteBoundary>
    )
  }

  return (
    <OwnerLayout preview={preview}>
      <Routes>
        <Route path="/" element={<OwnerOverviewPage />} />
        <Route path="/properties" element={<OwnerPropertiesPage />} />
        <Route path="/properties/:propertyId" element={<OwnerPropertiesPage />} />
        <Route path="/calendar" element={<OwnerCalendarPage />} />
        <Route path="/money" element={<OwnerMoneyPage />} />
        <Route path="/website" element={<OwnerWebsitePage preview={preview} />} />
        {/*
          Anything else belongs to the management interface, which is not theirs
          to see. Sent to their overview rather than shown a dead end.
        */}
        <Route path="*" element={<Navigate to="/" replace />} />
      </Routes>
    </OwnerLayout>
  )
}

function TenantRoutes() {
  const { session } = useAuth()
  const location = useLocation()
  const editingSite = useMatch('/websites/:websiteId/edit')
  const turnoversOnly = useTurnoversOnly()

  // Every route is reachable by anyone signed in; what they may actually do is
  // decided by the server on each request, and the navigation hides what a role
  // does not include. A screen reached directly shows the server's own refusal
  // rather than a guess made here.
  //
  // A platform owner with no account selected (no client accounts exist yet)
  // has nothing for the operational screens to be about, so everything but
  // Accounts sends them there to create the first one.
  const needsAccount = session?.is_platform_admin === true && session.organization === null

  if (needsAccount) {
    return (
      <AppLayout>
        <Routes>
          <Route path="/accounts" element={<AccountsPage />} />
          <Route path="*" element={<Navigate to="/accounts" replace />} />
        </Routes>
      </AppLayout>
    )
  }

  // A cleaner's work is their own turnovers and their account. Any other
  // address (a bookmark, a typed URL) takes them back to their turnovers
  // rather than to a screen whose every request the server refuses.
  if (turnoversOnly) {
    return (
      <AppLayout>
        <Routes>
          <Route path="/turnovers" element={<TurnoversPage />} />
          <Route path="/settings" element={<SettingsPage />} />
          <Route path="*" element={<Navigate to="/turnovers" replace />} />
        </Routes>
      </AppLayout>
    )
  }

  // The page builder takes the whole window: the site it edits needs the room.
  if (editingSite !== null && session?.is_platform_admin === true) {
    return (
      <RouteBoundary fallback={<Splash />}>
        <Routes>
          <Route path="/websites/:websiteId/edit" element={<SiteEditorPage />} />
        </Routes>
      </RouteBoundary>
    )
  }

  return (
    <AppLayout>
      <Routes>
        {session?.is_platform_admin === true && <Route path="/accounts" element={<AccountsPage />} />}
        {session?.is_platform_admin === true && <Route path="/websites" element={<WebsitesPage />} />}
        {/* The old console's address. Everything it did lives in the workspace now. */}
        <Route path="/platform/*" element={<Navigate to="/" replace />} />
        <Route path="/" element={<HomeRoute dashboard={<DashboardPage />} home={<HomePage />} />} />
        {/* Each by name too, whichever of them the homepage is. */}
        <Route path="/dashboard" element={<DashboardPage />} />
        <Route
          path="/home"
          element={session?.home === 'available' ? <HomePage /> : <Navigate to={{ pathname: '/', search: location.search }} replace />}
        />
        <Route path="/calendar" element={<CalendarPage />} />
        <Route path="/reservations" element={<ReservationsPage />} />
        <Route path="/inbox" element={<InboxPage />} />
        <Route path="/inbox/scheduled-templates" element={<ScheduledTemplatesPage />} />
        <Route path="/whatsapp" element={<WhatsAppInboxPage />} />
        <Route path="/whatsapp/connection" element={<WhatsAppConnectionPage />} />
        <Route path="/operations" element={<OperationsPage />} />
        <Route path="/turnovers" element={<TurnoversPage />} />
        <Route path="/turnovers/cleaners" element={<TurnoverCleanersPage />} />
        <Route path="/turnovers/photo-checks" element={<PhotoChecksPage />} />
        <Route path="/turnovers/checklists" element={<TurnoverChecklistsPage />} />
        <Route path="/properties" element={<PropertiesPage />} />
        <Route path="/agent" element={<AgentsPage />} />
        <Route path="/guests" element={<GuestsPage />} />
        <Route path="/owners" element={<OwnersPage />} />
        <Route path="/reviews" element={<ReviewsPage />} />
        <Route path="/channels" element={<ChannelsPage />} />
        <Route path="/pricing" element={<PricingPage />} />
        <Route path="/financials" element={<FinancialsPage />} />
        <Route path="/revenue" element={<RevenuePage />} />
        <Route path="/reports" element={<ReportsPage />} />
        <Route path="/settings" element={<SettingsPage />} />
        <Route path="/team" element={<SettingsPage initialTab="team" />} />
        <Route path="/login" element={<Navigate to="/" replace />} />
        <Route
          path="*"
          element={
            <div className="empty">
              <div className="empty__title">Page not found</div>
              <p>That screen does not exist yet.</p>
            </div>
          }
        />
      </Routes>
    </AppLayout>
  )
}
