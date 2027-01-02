import {
  useCallback,
  useEffect,
  useLayoutEffect,
  useRef,
  useState,
  type ComponentType,
  type CSSProperties,
  type KeyboardEvent,
  type PointerEvent,
  type ReactNode,
} from 'react'
import { NavLink, useLocation } from 'react-router-dom'
import { useSlideBetween } from '@/lib/slide'
import { ChevronRight, GripVertical, Menu, PanelLeftClose, Pin, Search } from 'lucide-react'
import { arrange, moveBy, pin, unpin } from '@/lib/pinnedNav'
import { AmbientBackground } from '@/components/AmbientBackground'
import { FutureBackdrop } from '@/components/FutureBackdrop'
import { BrandMark, BrandWordmark } from '@/components/BrandMark'
import { NewBadge } from '@/components/NewBadge'
import { useNewFeature, type NewFeatureKey } from '@/lib/newFeatures'
import { CommandPalette, type Command } from '@/components/CommandPalette'
import { useCommandPaletteShortcut } from '@/lib/shortcuts'
import { useMediaQuery } from '@/components/inbox/guestSidebarState'
import { NotificationBell } from '@/components/NotificationBell'
import { ThemeToggle } from '@/components/ThemeToggle'
import { useMenuFolds } from '@/lib/menuFolds'
import { TopProgress } from '@/components/TopProgress'
import { RouteBoundary } from '@/routes/RouteBoundary'
import { usePreloadIntent } from '@/routes/usePreloadIntent'

/**
 * The frame both interfaces share: a forest sidebar, a glass top bar, the
 * command palette and the page transition. The owner workspace and the client
 * portal each supply their own navigation, header and commands.
 */

export interface ShellNavItem {
  to: string
  label: string
  icon: ComponentType<{ size?: number; className?: string; 'aria-hidden'?: boolean }>
  end?: boolean
  /** A count that wants somebody's attention, such as chats the agent handed over. */
  badge?: { count: number; label: string }
  /** A "New" label beside it, while that feature is new to this person. */
  isNew?: NewFeatureKey
  /**
   * Get the screen ready before it is opened: its code always, its first
   * request too when `withData` is set. Called on hover and focus.
   */
  preload?: (withData: boolean) => void
}

export interface ShellNavGroup {
  section: string
  items: ShellNavItem[]
  /**
   * Shut until somebody opens it.
   *
   * For the sections that are real but secondary. The platform's point is the
   * properties and the agents running them; finances and reports are read on
   * purpose, once a week, and a sidebar that gives them the same weight as the
   * thing people open fifty times a day buries it.
   *
   * Folded, not removed — and it reopens on the section somebody is already
   * inside, so following a link into a report never leaves them looking at a
   * closed drawer.
   */
  foldedByDefault?: boolean
}

/**
 * Pages pinned to the top of the sidebar, by the person themselves.
 *
 * Given by the layout that keeps them (the owner workspace keeps them on the
 * account); without it the sidebar has no pin buttons at all.
 */
export interface ShellPins {
  /** Every pinned path, in the person's order. Ones not in `groups` are never drawn. */
  paths: string[]
  onChange: (next: string[]) => void
}

const COLLAPSE_KEY = 'habitat.sidebar'
const FOLDED_KEY = 'habitat.sidebar.folded'

/**
 * The sections this person has folded or unfolded by hand.
 *
 * Overrides only — never a snapshot of every section's state. The navigation is
 * built from the permissions on the session, so at first render it holds only
 * the sections that need none; a map captured then would be missing "Money"
 * entirely, and a section absent from the map reads as open. The section's own
 * default is applied at render instead, where the section is known.
 *
 * Per browser rather than per account: it is a preference about one screen on
 * one machine, and syncing it would let somebody's laptop decide what their
 * phone looks like.
 */
function readFolded(): Record<string, boolean> {
  try {
    const stored = localStorage.getItem(FOLDED_KEY)

    return stored === null ? {} : (JSON.parse(stored) as Record<string, boolean>)
  } catch {
    // Private windows, cleared site data, blocked storage. The defaults stand
    // on their own; nothing here is worth failing a render over.
    return {}
  }
}

function readCollapsed(): boolean {
  try {
    return localStorage.getItem(COLLAPSE_KEY) === 'collapsed'
  } catch {
    return false
  }
}

export function Shell({
  brandSub,
  account,
  groups,
  pins,
  footer,
  header,
  commands,
  ambient = false,
  bare = false,
  children,
}: {
  brandSub?: string
  /**
   * Which account the workspace is scoped to, shown under the brand so it is
   * the first thing read on every screen. The owner's layout supplies the
   * account selector here; the client's supplies nothing.
   */
  account?: ReactNode
  groups: ShellNavGroup[]
  pins?: ShellPins
  footer: ReactNode
  header: ReactNode
  commands: Command[]
  /** The living background behind the workspace (Settings > Display). */
  ambient?: boolean
  /**
   * A page that is only its own content, such as Home: no top bar and no
   * backdrop, and the menu starts folded to its icons. Search, notifications
   * and the theme move into the menu.
   */
  bare?: boolean
  children: ReactNode
}) {
  const location = useLocation()
  /** Settings > Display. Only a bare page asks: everywhere else the menu is folded by hand, as it always was. */
  const folds = useMenuFolds()
  const [remembered, setRemembered] = useState(readCollapsed)
  /** Kept open on a bare page, until it is left. */
  const [heldOpen, setHeldOpen] = useState(false)
  /** Out for as long as the pointer or the keyboard is in it. */
  const [peek, setPeek] = useState(false)
  // On a phone the menu is a drawer, which is either open or away.
  const drawer = useMediaQuery('(max-width: 880px)')
  const rail = bare ? folds && !drawer && !heldOpen : remembered
  const collapsed = rail && !peek
  // Pinning is new: a line saying how, until the first pin or until put away.
  const pinHint = useNewFeature('pinned-nav')
  const [folded, setFolded] = useState(readFolded)

  /**
   * Fold or unfold a section.
   *
   * Takes what the section is doing right now rather than deriving it, because
   * the stored map holds overrides and not every section's state: reading
   * `folded[section] ?? false` here would treat a section that is shut by
   * default as open, and the first click would appear to do nothing.
   */
  function toggleSection(section: string, isOpen: boolean) {
    setFolded((current) => {
      const next = { ...current, [section]: isOpen }

      try {
        localStorage.setItem(FOLDED_KEY, JSON.stringify(next))
      } catch {
        // See readFolded: a preference that cannot be stored still applies for
        // this visit.
      }

      return next
    })
  }
  const [navOpen, setNavOpen] = useState(false)
  const [paletteOpen, setPaletteOpen] = useState(false)

  const openPalette = useCallback(() => setPaletteOpen(true), [])
  useCommandPaletteShortcut(openPalette)

  // A drawer left open over the page after following one of its links is a
  // drawer the user then has to close by hand.
  const [drawerPath, setDrawerPath] = useState(location.pathname)
  if (drawerPath !== location.pathname) {
    setDrawerPath(location.pathname)
    setNavOpen(false)
    setHeldOpen(false)
  }

  // The page's own plain palette covers what is drawn outside it too (dialogs,
  // the drawer, toasts), so it is set on the document.
  useLayoutEffect(() => {
    if (!bare) return
    document.documentElement.dataset.bare = ''

    return () => {
      delete document.documentElement.dataset.bare
    }
  }, [bare])

  useEffect(() => {
    if (!peek) return
    const leave = (event: globalThis.KeyboardEvent) => {
      if (event.key === 'Escape') setPeek(false)
    }
    window.addEventListener('keydown', leave)

    return () => window.removeEventListener('keydown', leave)
  }, [peek])

  function toggleCollapsed() {
    setPeek(false)
    if (bare) {
      setHeldOpen(rail)
      return
    }
    setRemembered(!rail)
    try {
      localStorage.setItem(COLLAPSE_KEY, rail ? 'expanded' : 'collapsed')
    } catch {
      // Remembered for this visit only.
    }
  }

  const current = groups
    .flatMap((group) => group.items)
    .filter((item) =>
      item.end === true
        ? location.pathname === item.to
        : location.pathname === item.to || location.pathname.startsWith(`${item.to}/`),
    )
    .sort((a, b) => b.to.length - a.to.length)[0]

  /*
   * The pinned pages, as drawn: only ones in the navigation this person was
   * given, so a page pinned before a permission was taken away is never a
   * link here, whatever the saved list says.
   */
  const byPath = new Map(groups.flatMap((group) => group.items).map((item) => [item.to, item] as const))
  const pinned = (pins?.paths ?? []).flatMap((to) => {
    const item = byPath.get(to)
    return item === undefined ? [] : [item]
  })
  const drawn = pinned.map((item) => item.to)

  const pinnedList = useRef<HTMLDivElement>(null)
  const [said, setSaid] = useState('')
  const refocus = useRef<{ to: string; part: string } | null>(null)
  const [drag, setDrag] = useState<Drag | null>(null)

  // After a move from the keyboard, the focus stays on what was moved, so
  // Alt+Down pressed three times moves one page three places.
  useLayoutEffect(() => {
    const wanted = refocus.current
    if (wanted === null) return

    refocus.current = null
    const rows = Array.from(pinnedList.current?.querySelectorAll<HTMLElement>('[data-pin-row]') ?? [])
    const row = rows.find((each) => each.dataset.pinRow === wanted.to)
    row?.querySelector<HTMLElement>(`[data-pin-part="${wanted.part}"]`)?.focus()
  }, [pins?.paths])

  function togglePin(item: ShellNavItem) {
    if (pins === undefined) return

    if (drawn.includes(item.to)) {
      pins.onChange(unpin(pins.paths, item.to))
      setSaid(`${item.label} unpinned.`)
    } else {
      pins.onChange(pin(pins.paths, item.to))
      setSaid(`${item.label} pinned to the top.`)
      pinHint.markSeen()
    }
  }

  function move(item: ShellNavItem, delta: number, part: string) {
    if (pins === undefined) return

    const next = moveBy(pins.paths, drawn, item.to, delta)
    if (next === null) return

    const place = drawn.indexOf(item.to) + delta
    refocus.current = { to: item.to, part }
    pins.onChange(next)
    setSaid(`${item.label} moved to ${place + 1} of ${drawn.length} in Pinned.`)
  }

  /** Alt+Up and Alt+Down move a pinned page, from its link or its pin. */
  function onPinnedKey(event: KeyboardEvent<HTMLElement>, item: ShellNavItem) {
    if (!event.altKey || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) return

    event.preventDefault()
    const part = (event.target as HTMLElement).closest<HTMLElement>('[data-pin-part]')?.dataset.pinPart ?? 'link'
    move(item, event.key === 'ArrowUp' ? -1 : 1, part)
  }

  /*
   * Dragging by the grip. Every row's place is measured once, when the drag
   * starts, and the order is worked out from where the dragged row's middle
   * is: no library, and nothing measured again while the pointer moves.
   */
  function startDrag(event: PointerEvent<HTMLElement>, index: number) {
    if (event.pointerType === 'mouse' && event.button !== 0) return

    const rows = Array.from(pinnedList.current?.querySelectorAll<HTMLElement>('[data-pin-row]') ?? [])
    const boxes = rows.map((row) => row.getBoundingClientRect())
    const box = boxes[index]
    if (box === undefined) return

    event.preventDefault()
    event.currentTarget.setPointerCapture?.(event.pointerId)

    const [first, second] = boxes
    const gap = first !== undefined && second !== undefined ? Math.max(0, second.top - first.bottom) : 0
    setDrag({
      from: index,
      over: index,
      startY: event.clientY,
      dy: 0,
      step: box.height + gap,
      middles: boxes.map((each) => each.top + each.height / 2),
    })
  }

  function followDrag(event: PointerEvent<HTMLElement>) {
    if (drag === null) return

    const dy = event.clientY - drag.startY
    const middle = (drag.middles[drag.from] ?? 0) + dy
    const over = drag.middles.filter((at, index) => index !== drag.from && at < middle).length

    setDrag({ ...drag, dy, over })
  }

  function endDrag() {
    if (drag === null || pins === undefined) return

    const item = pinned[drag.from]
    setDrag(null)

    if (item !== undefined && drag.over !== drag.from) {
      const order = [...drawn]
      order.splice(drag.from, 1)
      order.splice(drag.over, 0, item.to)
      pins.onChange(arrange(pins.paths, order))
      setSaid(`${item.label} moved to ${drag.over + 1} of ${drawn.length} in Pinned.`)
    }
  }

  /** Where a pinned row is drawn while another is dragged past it. */
  function shift(index: number): CSSProperties | undefined {
    if (drag === null) return undefined
    if (index === drag.from) return { transform: `translateY(${drag.dy}px)` }
    if (drag.from < drag.over && index > drag.from && index <= drag.over) return { transform: `translateY(${-drag.step}px)` }
    if (drag.from > drag.over && index >= drag.over && index < drag.from) return { transform: `translateY(${drag.step}px)` }

    return { transform: 'none' }
  }

  const classes = ['shell']
  if (bare) classes.push('shell--bare')
  if (collapsed) classes.push('shell--collapsed')
  // Out over the page, which keeps its place.
  if (rail && peek) classes.push('shell--peek')
  if (navOpen) classes.push('shell--nav-open')

  const allCommands: Command[] = [
    ...commands,
    ...(!bare || (folds && !drawer)
      ? [
          {
            id: 'shell:collapse',
            label: rail ? 'Expand the sidebar' : 'Collapse the sidebar',
            group: 'Interface',
            icon: PanelLeftClose,
            keywords: 'sidebar menu navigation',
            run: toggleCollapsed,
          },
        ]
      : []),
  ]

  const search = (
    <button type="button" className="search-trigger" onClick={openPalette}>
      <Search size={16} aria-hidden="true" />
      <span className="search-trigger__label">Search or jump to…</span>
      <span className="search-trigger__keys" aria-hidden="true">
        <kbd>⌘</kbd>
        <kbd>K</kbd>
      </span>
      <span className="sr-only">Open the command palette</span>
    </button>
  )

  return (
    <div className={classes.join(' ')}>
      {!bare && <FutureBackdrop animated={ambient} />}
      {!bare && ambient && <AmbientBackground />}
      <TopProgress />

      <nav
        className="sidebar"
        aria-label="Main"
        // What the menu opens over the page (What's New, for one) is a child of
        // it here and not on the screen: being in that is not being in the menu.
        onPointerEnter={(event) => {
          if (bare && rail && event.pointerType === 'mouse' && event.currentTarget.contains(event.target as Node)) setPeek(true)
        }}
        onPointerLeave={() => setPeek(false)}
        onFocus={(event) => {
          // From the keyboard, the names are needed to know where one is.
          if (bare && rail && event.currentTarget.contains(event.target) && event.target.matches(':focus-visible')) setPeek(true)
        }}
        onBlur={(event) => {
          if (!event.currentTarget.contains(event.relatedTarget)) setPeek(false)
        }}
      >
        <div className="sidebar__brand">
          <BrandMark size={34} />
          <div className="sidebar__brand-text">
            <BrandWordmark height={21} />
            <span className="sr-only">Habitat</span>
            {brandSub !== undefined && <div className="sidebar__brand-sub">{brandSub}</div>}
          </div>
        </div>

        {bare && (
          <div className="sidebar__tools">
            {search}
            <NotificationBell />
            <ThemeToggle />
          </div>
        )}
        {account}

        {pins !== undefined && pinned.length === 0 && pinHint.show && !collapsed && (
          <p className="sidebar__hint">
            <Pin size={12} aria-hidden /> Keep the pages you use most at the top: hover one and press its pin.
            <NewBadge feature="pinned-nav" />
          </p>
        )}

        {pinned.length > 0 && (
          <div className="sidebar__pinned">
            <div className="sidebar__section" id="nav-pinned-heading">
              Pinned
            </div>
            <div
              ref={pinnedList}
              role="group"
              aria-labelledby="nav-pinned-heading"
              className={drag === null ? 'nav-pinned' : 'nav-pinned nav-pinned--dragging'}
            >
              {pinned.map((item, index) => (
                <div
                  key={item.to}
                  data-pin-row={item.to}
                  className={drag?.from === index ? 'nav-row nav-row--pinned nav-row--lifted' : 'nav-row nav-row--pinned'}
                  style={shift(index)}
                  onKeyDown={(event) => onPinnedKey(event, item)}
                >
                  <span
                    className="nav-row__grip"
                    aria-hidden="true"
                    title={`Drag to move ${item.label}`}
                    onPointerDown={(event) => startDrag(event, index)}
                    onPointerMove={followDrag}
                    onPointerUp={endDrag}
                    onPointerCancel={() => setDrag(null)}
                  >
                    <GripVertical size={14} />
                  </span>
                  <SidebarLink item={item} collapsed={collapsed} pill="nav-pill-pinned" movable />
                  <PinButton item={item} pinned quiet onToggle={() => togglePin(item)} />
                </div>
              ))}
            </div>
            <span id="nav-pinned-help" className="sr-only">
              Alt and the up or down arrow moves a pinned page.
            </span>
          </div>
        )}

        {groups.map((group) => {
          // Never folded over the page somebody is on: a section that hides the
          // link they just followed reads as the sidebar losing its place.
          const holdsCurrent = group.items.some((item) => item.to === current?.to)
          // A choice this person made wins; otherwise the section's own default.
          const open = holdsCurrent || !(folded[group.section] ?? group.foldedByDefault === true)

          return (
            <div key={group.section}>
              <button
                type="button"
                className="sidebar__section sidebar__section--toggle"
                onClick={() => toggleSection(group.section, open)}
                aria-expanded={open}
                aria-controls={`nav-${group.section}`}
              >
                <ChevronRight
                  size={12}
                  aria-hidden
                  className={open ? 'sidebar__chevron sidebar__chevron--open' : 'sidebar__chevron'}
                />
                {group.section}
              </button>

              {/* Not rendered rather than hidden with an attribute. A link
                  somebody cannot see but can still tab to is worse than one
                  that is folded away, and `hidden` is honoured inconsistently
                  enough that "is it reachable" stops being a question with one
                  answer. The command palette is unaffected — it is built from
                  the navigation data rather than from the DOM — so every page
                  stays one keystroke away however this is folded. */}
              {open && (
                <div id={`nav-${group.section}`}>
                  {group.items.map((item) =>
                    pins === undefined ? (
                      <SidebarLink key={item.to} item={item} collapsed={collapsed} />
                    ) : (
                      <div key={item.to} className="nav-row">
                        <SidebarLink item={item} collapsed={collapsed} />
                        <PinButton item={item} pinned={drawn.includes(item.to)} onToggle={() => togglePin(item)} />
                      </div>
                    ),
                  )}
                </div>
              )}
            </div>
          )
        })}

        {/* What a pin, an unpin or a move did, for somebody not looking at it.
            A live region without the status role, so the page's own status
            messages stay the ones a search for "the status" finds. */}
        {pins !== undefined && (
          <span className="sr-only" aria-live="polite" aria-atomic="true" data-testid="nav-pins-said">
            {said}
          </span>
        )}

        {bare && <div className="sidebar__where">{header}</div>}
        <div className="sidebar__footer">
          {footer}

          {(!bare || folds) && (
            <button
              type="button"
              className="btn btn--ghost btn--sm sidebar__collapse"
              onClick={toggleCollapsed}
              aria-label={rail ? 'Expand sidebar' : 'Collapse sidebar'}
              aria-expanded={!collapsed}
            >
              <PanelLeftClose size={16} className="nav-link__icon" aria-hidden />
              <span className="btn__label">{bare && rail ? 'Keep open' : 'Collapse'}</span>
            </button>
          )}
        </div>
      </nav>

      <div className="sidebar-scrim" onClick={() => setNavOpen(false)} aria-hidden="true" />

      <div className="main">
        {bare ? (
          <button
            type="button"
            className="icon-btn topbar__menu bare-menu"
            onClick={() => setNavOpen(true)}
            aria-label="Open navigation"
          >
            <Menu size={18} />
          </button>
        ) : (
          <header className="topbar">
            <div className="topbar__left">
              <button
                type="button"
                className="icon-btn topbar__menu"
                onClick={() => setNavOpen(true)}
                aria-label="Open navigation"
              >
                <Menu size={18} />
              </button>
              {header}
              {current !== undefined && (
                <span className="topbar__page" aria-hidden="true">
                  / {current.label}
                </span>
              )}
            </div>

            <div className="topbar__right" id="topbar-actions">
              {search}
              {/* What happened while you were not looking. Beside the search
                  because both answer "what is going on", one on demand and one
                  without being asked. */}
              <NotificationBell />
              <ThemeToggle />
            </div>
          </header>
        )}

        <main className="content">
          <div className="page" key={location.pathname} style={sectionLabel(groups, current)}>
            {/* The page area alone waits for a screen's code to arrive. */}
            <RouteBoundary>{children}</RouteBoundary>
          </div>
        </main>
      </div>

      <CommandPalette open={paletteOpen} onClose={() => setPaletteOpen(false)} commands={allCommands} />
    </div>
  )
}

interface Drag {
  /** Where the dragged row started, and where it would land now. */
  from: number
  over: number
  startY: number
  dy: number
  /** One row's height and the gap below it. */
  step: number
  /** Each row's middle when the drag began. */
  middles: number[]
}

function SidebarLink({
  item,
  collapsed,
  pill = 'nav-pill',
  movable = false,
}: {
  item: ShellNavItem
  collapsed: boolean
  /** The active pill's name, so the pinned copy's pill does not fly from the section's. */
  pill?: string
  /** In the Pinned group, where Alt+Up and Alt+Down move it. */
  movable?: boolean
}) {
  const Icon = item.icon
  const intent = usePreloadIntent(item.preload)

  return (
    <NavLink
      to={item.to}
      end={item.end}
      title={collapsed ? item.label : undefined}
      data-pin-part="link"
      aria-keyshortcuts={movable ? 'Alt+ArrowUp Alt+ArrowDown' : undefined}
      aria-describedby={movable ? 'nav-pinned-help' : undefined}
      {...intent}
      className={({ isActive }) => (isActive ? 'nav-link nav-link--active' : 'nav-link')}
    >
      {({ isActive }) => (
        <>
          {isActive && <NavPill id={pill} />}
          <Icon size={18} className="nav-link__icon" aria-hidden />
          <span className="nav-link__label">{item.label}</span>
          {item.isNew !== undefined && <NewBadge feature={item.isNew} className="nav-link__new" />}
          {item.badge !== undefined && item.badge.count > 0 && (
            <span className="nav-link__badge" title={item.badge.label} aria-label={item.badge.label}>
              {item.badge.count > 99 ? '99+' : item.badge.count}
            </span>
          )}
        </>
      )}
    </NavLink>
  )
}

/** The active link's pill, which glides from the link that was active. */
function NavPill({ id }: { id: string }) {
  const ref = useSlideBetween<HTMLSpanElement>(id)

  return <span ref={ref} className="nav-link__pill" />
}

/**
 * Pin or unpin a page. Shown when the row is pointed at or has keyboard focus,
 * and always, filled, on a pinned page in its own section, so what is pinned
 * can be read at a glance.
 */
function PinButton({
  item,
  pinned,
  quiet = false,
  onToggle,
}: {
  item: ShellNavItem
  pinned: boolean
  /** In the Pinned group, where every page is pinned: only on hover or focus. */
  quiet?: boolean
  onToggle: () => void
}) {
  const label = `${pinned ? 'Unpin' : 'Pin'} ${item.label}`

  return (
    <button
      type="button"
      className={pinned && !quiet ? 'nav-row__pin nav-row__pin--on' : 'nav-row__pin'}
      aria-label={label}
      title={label}
      data-pin-part="pin"
      onClick={onToggle}
    >
      <Pin size={14} aria-hidden fill={pinned ? 'currentColor' : 'none'} />
    </button>
  )
}

/**
 * The section the current page belongs to ("Operate", "Manage"…), handed to
 * the page as a custom property its header shows above the title. A string in
 * CSS `content` must be quoted; anything that would end the string is dropped.
 */
function sectionLabel(groups: ShellNavGroup[], current: ShellNavItem | undefined): CSSProperties | undefined {
  if (current === undefined) return undefined
  const group = groups.find((each) => each.items.some((item) => item.to === current.to))
  if (group === undefined) return undefined

  const text = group.section.replace(/["\\\n]/g, '')

  return { '--section-label': `"${text}"` } as CSSProperties
}
