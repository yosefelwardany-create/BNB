import { useQueryClient } from '@tanstack/react-query'
import { Image } from 'expo-image'
import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react'
import { disconnectAlerts } from './alerts'
import { createApi, type Api, type Organization } from './api'
import { vault } from './vault'

export interface Session {
  server: string
  token: string
  name: string
  organization: Organization
}

interface Signed {
  session: Session
  api: Api
  signOut: () => void
}

interface SessionState {
  /** Undefined until the phone has been asked. */
  signed: Signed | null | undefined
  signIn: (session: Session) => Promise<void>
}

const Context = createContext<SessionState | null>(null)

export function SessionProvider({ children }: { children: ReactNode }) {
  const queries = useQueryClient()
  const [session, setSession] = useState<Session | null | undefined>(undefined)

  useEffect(() => {
    vault
      .read()
      .then((saved) => setSession(saved === null ? null : (JSON.parse(saved) as Session)))
      .catch(() => setSession(null))
  }, [])

  const forget = useCallback(() => {
    // The next person on this phone must not see this one's apartments.
    queries.clear()
    setSession(null)
    disconnectAlerts()
    void vault.clear().catch(() => undefined)
    void Image.clearDiskCache()
    void Image.clearMemoryCache()
  }, [queries])

  const signIn = useCallback(async (next: Session) => {
    await vault.write(JSON.stringify(next))
    setSession(next)
  }, [])

  const signed = useMemo<Signed | null | undefined>(() => {
    if (session == null) return session
    const api = createApi({ server: session.server, token: session.token, organizationId: session.organization.id, onSignedOut: forget })

    return {
      session,
      api,
      signOut: () => {
        void api.logout().catch(() => undefined)
        forget()
      },
    }
  }, [session, forget])

  return <Context.Provider value={useMemo(() => ({ signed, signIn }), [signed, signIn])}>{children}</Context.Provider>
}

export function useSession(): SessionState {
  const state = useContext(Context)
  if (state === null) throw new Error('useSession outside SessionProvider')

  return state
}

/** The signed-in person's connection; only for screens behind the sign-in. */
export function useSigned(): Signed {
  const { signed } = useSession()
  if (signed == null) throw new Error('Not signed in')

  return signed
}
