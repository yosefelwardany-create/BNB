import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { api, ApiError } from '@/api/client'
import type { SessionUser } from '@/api/types'
import { NewBadge } from '@/components/NewBadge'
import { HEADER_DETAILS, useInboxDisplay, type HeaderDetail } from '@/components/inbox/inboxDisplay'
import { useAuth } from '@/lib/auth'

type Change = { inbox_hide_held_replies: boolean } | { inbox_header_details: HeaderDetail[] }

/**
 * Settings > Display, the inbox's card: whether chats start with the
 * agent's held replies folded away, and which extra details the thread header
 * always shows beside the essentials.
 *
 * Each control saves as it is changed and sends only its own key, so the
 * other display choices are left as they are. Kept on the account, like
 * them, so the inbox looks the same on another device.
 */
export function InboxDisplayPanel() {
  const { refresh } = useAuth()
  const stored = useInboxDisplay()
  const [hideHeld, setHideHeld] = useState(stored.hideHeldReplies)
  const [details, setDetails] = useState<HeaderDetail[]>(stored.headerDetails)

  // What the account holds, until somebody changes it here; a session that
  // arrives or changes later (signing in, a save elsewhere) is the truth again.
  const storedKey = `${stored.hideHeldReplies}:${stored.headerDetails.join(',')}`
  const [from, setFrom] = useState(storedKey)
  if (from !== storedKey) {
    setFrom(storedKey)
    setHideHeld(stored.hideHeldReplies)
    setDetails(stored.headerDetails)
  }

  const save = useMutation({
    mutationFn: (change: Change) => api.patch<{ data: SessionUser }>('auth/profile', { display: change }),
    onSuccess: () => refresh(),
    onError: (_error, change) => {
      // Put the control back where the account still has it.
      if ('inbox_hide_held_replies' in change) setHideHeld(stored.hideHeldReplies)
      else setDetails(stored.headerDetails)
    },
  })

  const error = save.error instanceof ApiError ? save.error : null

  return (
    <section className="card mb-3">
      <header className="card__header">
        <h2>
          Inbox <NewBadge feature="inbox-header-details" />
        </h2>
      </header>
      <div className="card__body stack">
        {error !== null && (
          <div className="notice notice--error" role="alert">
            {error.message}
          </div>
        )}

        <label className="toggle-row">
          <span className="toggle-row__text">
            <span className="toggle-row__title">Hide held bot replies</span>
            <span className="small faint">
              Replies the agent wrote but held back for review, and did not send, start folded away in
              every chat. Each chat can still show them, and an X on a held reply dismisses it for good.
            </span>
          </span>
          <input
            type="checkbox"
            role="switch"
            className="switch"
            aria-label="Hide held bot replies"
            checked={hideHeld}
            onChange={(event) => {
              setHideHeld(event.target.checked)
              save.mutate({ inbox_hide_held_replies: event.target.checked })
            }}
          />
        </label>

        <fieldset className="field">
          <legend className="field__label">Chat header: always show</legend>
          <p className="field__hint">
            The header always shows the guest, the booking&apos;s status, the dates and the room. Tick
            anything else you want there too; all of it is also in the guest details beside the chat.
          </p>
          <div className="inbox-display__details">
            {HEADER_DETAILS.map((detail) => (
              <label key={detail.value} className="row small inbox-display__detail">
                <input
                  type="checkbox"
                  checked={details.includes(detail.value)}
                  onChange={(event) => {
                    const on = event.target.checked
                    // In the header's own order, whatever order they were ticked in.
                    const next = HEADER_DETAILS.map((option) => option.value).filter((key) =>
                      key === detail.value ? on : details.includes(key),
                    )
                    setDetails(next)
                    save.mutate({ inbox_header_details: next })
                  }}
                />
                <span>
                  <strong>{detail.label}</strong>
                  <span className="faint block">{detail.hint}</span>
                </span>
              </label>
            ))}
          </div>
        </fieldset>
      </div>
    </section>
  )
}
