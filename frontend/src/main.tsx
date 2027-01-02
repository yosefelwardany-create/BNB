import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { BrowserRouter } from 'react-router-dom'
import { AuthProvider } from '@/lib/auth'
import { OrganizationScopedQueries } from '@/lib/OrganizationScopedQueries'
import { initTheme } from '@/lib/theme'
import { initMotionLevel } from '@/lib/motionLevel'
import { installInteractions } from '@/lib/interactions'
import { installViewport } from '@/lib/viewport'
import { Toaster } from '@/components/Toaster'
import { App } from '@/App'
import { preloadCommonRoutes, preloadInitialRoute } from '@/routes/pages'
import '@fontsource-variable/plus-jakarta-sans'
import '@fontsource-variable/outfit'
import '@fontsource-variable/geist'
import '@/styles/app.css'

// Before the first render, so the page never paints in the wrong theme.
initTheme()
initMotionLevel()
installInteractions()
// On a phone, full-height screens fit above the on-screen keyboard.
installViewport()

// The screen being opened downloads alongside the session check, not after it.
preloadInitialRoute()

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    {/* The admin app is served from /app, so routing is based there. */}
    <BrowserRouter basename="/app">
      <AuthProvider>
        {/* One query cache per selected account: see the component. */}
        <OrganizationScopedQueries>
          <App />
        </OrganizationScopedQueries>
      </AuthProvider>
    </BrowserRouter>
    <Toaster />
  </StrictMode>,
)

// The screens people open most, once the first one is up and has its data.
window.addEventListener('load', () => preloadCommonRoutes(), { once: true })
