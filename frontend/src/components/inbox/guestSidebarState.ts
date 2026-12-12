import { useCallback, useState, useSyncExternalStore } from 'react'

/**
 * Whether the guest sidebar is open, and how it is drawn.
 *
 * On a wide screen (1200px and up) it is a column beside the conversation,
 * and open or closed is remembered per person in this browser (open to
 * begin with from 1440px, closed below). Narrower it is a drawer over the
 * conversation that opens only when asked, so a narrow screen always starts
 * on the conversation.
 */

export const WIDE_QUERY = '(min-width: 1200px)'
export const LARGE_QUERY = '(min-width: 1440px)'
export const GUEST_SIDEBAR_KEY = 'habitat.inbox.guest-details'
export const GUEST_DETAILS_TOGGLE_ID = 'guest-details-toggle'

/** Whether a media query matches, following it as the window changes. */
export function useMediaQuery(query: string): boolean {
  const subscribe = useCallback(
    (notify: () => void) => {
      if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return () => {}
      const list = window.matchMedia(query)
      list.addEventListener?.('change', notify)
      return () => list.removeEventListener?.('change', notify)
    },
    [query],
  )
  const read = () =>
    typeof window !== 'undefined' && typeof window.matchMedia === 'function' ? window.matchMedia(query).matches : false

  return useSyncExternalStore(subscribe, read, () => false)
}

function readStored(key: string): boolean | null {
  try {
    const value = localStorage.getItem(key)
    return value === 'open' ? true : value === 'closed' ? false : null
  } catch {
    // Private mode: nothing remembered.
    return null
  }
}

export interface GuestSidebarState {
  open: boolean
  /** Drawn over the conversation (narrow screens) rather than beside it. */
  overlay: boolean
  toggle: () => void
  /** Closes it and gives the focus back to the header's toggle. */
  close: () => void
}

export function useGuestSidebar(userId: string | undefined): GuestSidebarState {
  const wide = useMediaQuery(WIDE_QUERY)
  const large = useMediaQuery(LARGE_QUERY)
  const key = `${GUEST_SIDEBAR_KEY}:${userId ?? 'signed-out'}`
  const [chosen, setChosen] = useState<{ key: string; open: boolean | null }>(() => ({ key, open: readStored(key) }))
  const stored = chosen.key === key ? chosen.open : readStored(key)
  const [drawer, setDrawer] = useState(false)

  const columnOpen = stored ?? large
  const open = wide ? columnOpen : drawer

  const remember = useCallback(
    (next: boolean) => {
      try {
        localStorage.setItem(key, next ? 'open' : 'closed')
      } catch {
        // Private mode: the choice lasts as long as the page does.
      }
      setChosen({ key, open: next })
    },
    [key],
  )

  const toggle = useCallback(() => {
    if (wide) remember(!columnOpen)
    else setDrawer((current) => !current)
  }, [wide, columnOpen, remember])

  const close = useCallback(() => {
    if (wide) remember(false)
    else setDrawer(false)
    window.requestAnimationFrame(() => document.getElementById(GUEST_DETAILS_TOGGLE_ID)?.focus())
  }, [wide, remember])

  return { open, overlay: !wide, toggle, close }
}
