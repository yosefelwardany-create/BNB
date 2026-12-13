import { useCallback, useEffect, useId, useMemo, useRef, useState, useSyncExternalStore } from 'react'
import { createPortal } from 'react-dom'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Gift, X } from 'lucide-react'
import {
  changelogQuery,
  markChangelogSeen,
  type ChangelogCategory,
  type ChangelogRelease,
  type ChangelogState,
} from '@/api/changelog'
import { useAuth } from '@/lib/auth'
import { formatDay } from '@/lib/datetime'
import { EMPTY, OPEN_EVENT, readSeen, rememberSeen, subscribe } from '@/lib/whatsNew'

/**
 * "What's New".
 *
 * The first visit after a deploy that brought something for this person opens
 * a popup with what changed. "Got it", the ×, Escape or a click outside puts
 * it away for good: on the account (POST changelog/seen), and at once in this
 * browser, so a reload while that request is on its way, or one that failed,
 * never opens it again. The sidebar's "What's new" reopens every past release,
 * with a dot while something is unseen.
 *
 * Only public releases for this person's role ever reach the browser: the
 * server leaves out internal ones, so a deploy with nothing to tell anybody
 * opens nothing.
 */

const CATEGORY: Record<ChangelogCategory, { emoji: string; label: string }> = {
  new: { emoji: '✨', label: 'New' },
  improved: { emoji: '🔧', label: 'Improved' },
  fixed: { emoji: '🐛', label: 'Fixed' },
}

const NO_RELEASES: ChangelogRelease[] = []

/** At most this many releases in the popup; the rest are one click away. */
const POPUP_RELEASES = 3

type Mode = 'closed' | 'popup' | 'history'

/**
 * The sidebar's "What's new" button and the dialog it opens. Draws nothing
 * until there is at least one release for this person.
 */
export function WhatsNew() {
  const { session } = useAuth()
  const userId = session?.user.id ?? ''
  const client = useQueryClient()
  const changelog = useQuery({ ...changelogQuery(), enabled: session !== null })
  const data = changelog.data

  const seenHere = useSyncExternalStore(
    subscribe,
    () => (userId === '' ? EMPTY : readSeen(userId)),
    () => EMPTY,
  )

  const [mode, setMode] = useState<Mode>('closed')
  const autoOpened = useRef<string | null>(null)
  const synced = useRef<string | null>(null)

  const unseen = useMemo(
    () => (data?.has_unseen === true && Array.isArray(data.unseen_releases) ? data.unseen_releases : NO_RELEASES),
    [data],
  )
  // Unseen on the server and not already put away in this browser.
  const fresh = unseen.filter((release) => !seenHere.has(release.id))
  const latestUnseen = unseen[0]?.id ?? null

  // Opens by itself once per new release, never over another of its own.
  useEffect(() => {
    if (fresh.length === 0 || mode !== 'closed' || latestUnseen === null) return
    if (autoOpened.current === latestUnseen) return

    autoOpened.current = latestUnseen
    setMode('popup')
  }, [fresh.length, latestUnseen, mode])

  // Put away here but not on the account (the request failed, or the page
  // was closed first): tell the account now, quietly.
  useEffect(() => {
    if (latestUnseen === null || fresh.length > 0 || synced.current === latestUnseen) return

    synced.current = latestUnseen
    void markChangelogSeen(latestUnseen).catch(() => undefined)
  }, [fresh.length, latestUnseen])

  // The command palette's "What's new".
  useEffect(() => {
    const open = () => setMode('history')
    window.addEventListener(OPEN_EVENT, open)

    return () => window.removeEventListener(OPEN_EVENT, open)
  }, [])

  const close = useCallback(() => {
    setMode('closed')

    if (data === undefined || !data.has_unseen || latestUnseen === null) return

    rememberSeen(userId, unseen.map((release) => release.id))
    synced.current = latestUnseen

    // Seen at once, whatever the request does.
    client.setQueryData<ChangelogState>(changelogQuery().queryKey, {
      ...data,
      has_unseen: false,
      unseen_releases: [],
      last_seen_id: latestUnseen,
    })

    markChangelogSeen(latestUnseen)
      .then((answer) => {
        // Only a whole answer replaces what is shown; anything else keeps
        // the state set above rather than drawing from half a reply.
        if (!Array.isArray(answer?.releases) || !Array.isArray(answer.unseen_releases)) return

        client.setQueryData<ChangelogState>(changelogQuery().queryKey, {
          releases: answer.releases,
          latest_id: answer.latest_id,
          last_seen_id: answer.last_seen_id,
          has_unseen: answer.has_unseen,
          unseen_releases: answer.unseen_releases,
        })
      })
      .catch(() => {
        // Remembered in this browser; the next visit tells the account.
      })
  }, [client, data, latestUnseen, unseen, userId])

  if (data === undefined || !Array.isArray(data.releases) || data.releases.length === 0) return null

  const dot = fresh.length > 0

  return (
    <>
      <button
        type="button"
        className="btn btn--ghost btn--sm whats-new-trigger"
        onClick={() => setMode('history')}
        aria-haspopup="dialog"
        aria-label={dot ? "What's new, unread updates" : "What's new"}
        title="What's new"
      >
        <span className="whats-new-trigger__icon">
          <Gift size={16} className="nav-link__icon" aria-hidden />
          {dot && <span className="whats-new-trigger__dot" data-testid="whats-new-dot" aria-hidden="true" />}
        </span>
        <span className="btn__label">What&apos;s new</span>
      </button>

      {mode !== 'closed' && (
        <WhatsNewDialog
          mode={mode}
          releases={mode === 'popup' && unseen.length > 0 ? unseen : data.releases}
          unseenIds={new Set(unseen.map((release) => release.id))}
          onShowAll={() => setMode('history')}
          onClose={close}
        />
      )}
    </>
  )
}

function WhatsNewDialog({
  mode,
  releases,
  unseenIds,
  onShowAll,
  onClose,
}: {
  mode: Exclude<Mode, 'closed'>
  releases: ChangelogRelease[]
  unseenIds: ReadonlySet<string>
  onShowAll: () => void
  onClose: () => void
}) {
  const id = useId()
  const done = useRef<HTMLButtonElement>(null)
  const body = useRef<HTMLDivElement>(null)

  // The focus goes to "Got it" and comes back to wherever it was.
  useEffect(() => {
    const before = document.activeElement instanceof HTMLElement ? document.activeElement : null
    done.current?.focus()

    return () => before?.focus()
  }, [])

  // A new list (the popup becoming the history) starts at its top.
  useEffect(() => {
    body.current?.scrollTo?.({ top: 0 })
  }, [mode])

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        event.stopPropagation()
        onClose()
      }
    }
    document.addEventListener('keydown', onKey)

    return () => document.removeEventListener('keydown', onKey)
  }, [onClose])

  const shown = mode === 'popup' ? releases.slice(0, POPUP_RELEASES) : releases
  const more = mode === 'popup' ? releases.length - shown.length : 0

  return createPortal(
    <div
      className="dialog-backdrop whats-new-backdrop"
      role="presentation"
      onMouseDown={(event) => {
        if (event.target === event.currentTarget) onClose()
      }}
    >
      <div className="dialog whats-new" role="dialog" aria-modal="true" aria-labelledby={`${id}-title`}>
        <header className="whats-new__header">
          <span className="whats-new__glyph" aria-hidden="true">
            <Gift size={20} />
          </span>
          <div className="whats-new__heading">
            <p className="whats-new__eyebrow">{mode === 'popup' ? 'Since your last visit' : 'All updates'}</p>
            <h2 id={`${id}-title`}>What&apos;s new in Habitat</h2>
          </div>
          <button type="button" className="icon-btn whats-new__close" aria-label="Close" onClick={onClose}>
            <X size={16} aria-hidden />
          </button>
        </header>

        <div className="whats-new__body" ref={body}>
          {shown.map((release) => (
            <section key={release.id} className="whats-new__release" aria-labelledby={`${id}-${release.id}`}>
              <div className="whats-new__meta">
                <time dateTime={release.date}>{formatDay(release.date)}</time>
                {mode === 'history' && unseenIds.has(release.id) && <span className="new-badge">New</span>}
              </div>
              <h3 id={`${id}-${release.id}`}>{release.title}</h3>
              <ul className="whats-new__items">
                {release.items.map((item, index) => {
                  const category = CATEGORY[item.category] ?? CATEGORY.improved

                  return (
                    <li key={index} className="whats-new__item">
                      <span className={`whats-new__badge whats-new__badge--${item.category}`}>
                        <span aria-hidden="true">{category.emoji}</span> {category.label}
                      </span>
                      <div className="whats-new__text">
                        <strong>{item.title}</strong>
                        <p>{item.description}</p>
                      </div>
                    </li>
                  )
                })}
              </ul>
            </section>
          ))}
        </div>

        <footer className="whats-new__footer">
          {mode === 'popup' && (
            <button type="button" className="btn btn--ghost btn--sm" onClick={onShowAll}>
              {more > 0 ? `See ${more} earlier update${more === 1 ? '' : 's'}` : 'See all updates'}
            </button>
          )}
          <button ref={done} type="button" className="btn btn--primary" onClick={onClose}>
            Got it
          </button>
        </footer>
      </div>
    </div>,
    document.body,
  )
}
