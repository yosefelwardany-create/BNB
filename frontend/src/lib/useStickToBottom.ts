import { useCallback } from 'react'

/**
 * Sent to the list to stop it holding itself at the latest message, until
 * the reader scrolls back to the end.
 */
export const RELEASE_EVENT = 'stick-to-bottom:release'

/** Within this many pixels of the end counts as reading the latest. */
const NEAR_END = 48

/** Room left above the latest message when it is brought to the top. */
const AIR = 16

/**
 * A ref for a chat's scrolling list: it opens at the latest message and stays
 * there as messages and cards arrive, unless the reader has scrolled up to
 * read something older, in which case nothing moves under them.
 *
 * "At the latest message" is usually the end of the list. When what follows
 * the last message (the cards to act on) is taller than the view, the end
 * would show only the cards; the last message is put at the top instead, with
 * the cards under it.
 *
 * Attached with a callback ref, so it starts the moment the list exists (a
 * thread that was still loading has no list yet) and stops when it goes.
 */
export function useStickToBottom<T extends HTMLElement>(latest = '.bubble') {
  return useCallback(
    (element: T | null) => {
      if (element === null) return

      let pinned = true
      const toLatest = () => {
        const end = element.scrollHeight - element.clientHeight
        const items = element.querySelectorAll<HTMLElement>(latest)
        const last = items[items.length - 1]
        const box = last?.getBoundingClientRect()

        // Not laid out yet (or nothing to anchor to): the end.
        if (last === undefined || box === undefined || box.height === 0) {
          element.scrollTop = element.scrollHeight

          return
        }

        const top = box.top - element.getBoundingClientRect().top + element.scrollTop

        element.scrollTop = top < end ? Math.max(0, top - AIR) : end
      }

      toLatest()

      const onScroll = () => {
        pinned = element.scrollHeight - element.scrollTop - element.clientHeight < NEAR_END
      }
      element.addEventListener('scroll', onScroll, { passive: true })

      // Something is taking the reader up the thread on purpose (a flag's
      // chip going to its words): let it, until they are back at the end.
      const release = () => {
        pinned = false
      }
      element.addEventListener(RELEASE_EVENT, release)

      // New messages, ghosts and cards are added to the list's tree; a reader
      // who has not scrolled away is kept at the latest.
      const observer =
        typeof MutationObserver === 'function'
          ? new MutationObserver(() => {
              if (pinned) toLatest()
            })
          : null
      observer?.observe(element, { childList: true, subtree: true })

      return () => {
        element.removeEventListener('scroll', onScroll)
        element.removeEventListener(RELEASE_EVENT, release)
        observer?.disconnect()
      }
    },
    [latest],
  )
}
