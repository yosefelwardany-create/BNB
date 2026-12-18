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
 *
 * It never moves under somebody who is acting in the list. Moving the list
 * between a press and its release sends the release to whatever is now under
 * the pointer, and the browser then fires no click at all: the learning
 * card's "Save to knowledge base" saved nothing and the thread jumped to the
 * reply above it, because the press ripple added to the button counted as
 * "something new arrived". So it ignores
 *   - the press ripple (lib/interactions) and other purely decorative nodes,
 *   - changes inside an element marked `data-keep-scroll` (a card somebody is
 *     filling in: its "Saving…", its error, its saved confirmation),
 *   - anything at all while a pointer is pressed inside the list.
 */
export function useStickToBottom<T extends HTMLElement>(latest = '.bubble') {
  return useCallback(
    (element: T | null) => {
      if (element === null) return

      let pinned = true
      let pressing = false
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

      // A press inside the list: hold still until it is over, so the click
      // lands where it was aimed.
      const press = () => {
        pressing = true
      }
      const unpress = () => {
        pressing = false
      }
      element.addEventListener('pointerdown', press, { passive: true })
      element.addEventListener('pointerup', unpress, { passive: true })
      element.addEventListener('pointercancel', unpress, { passive: true })
      element.addEventListener('pointerleave', unpress, { passive: true })

      // New messages, ghosts and cards are added to the list's tree; a reader
      // who has not scrolled away is kept at the latest.
      const observer =
        typeof MutationObserver === 'function'
          ? new MutationObserver((records) => {
              if (!pinned || pressing) return
              if (records.every(isIncidental)) return
              toLatest()
            })
          : null
      observer?.observe(element, { childList: true, subtree: true })

      // The list itself changing height moves its end out of view without a
      // scroll: the keyboard opening under the composer on a phone, a long
      // draft growing the composer. A reader at the latest is kept there.
      let height = element.clientHeight
      const resizes =
        typeof ResizeObserver === 'function'
          ? new ResizeObserver(() => {
              if (element.clientHeight === height) return
              height = element.clientHeight
              if (!pinned || pressing) return
              toLatest()
            })
          : null
      resizes?.observe(element)

      return () => {
        element.removeEventListener('scroll', onScroll)
        element.removeEventListener(RELEASE_EVENT, release)
        element.removeEventListener('pointerdown', press)
        element.removeEventListener('pointerup', unpress)
        element.removeEventListener('pointercancel', unpress)
        element.removeEventListener('pointerleave', unpress)
        observer?.disconnect()
        resizes?.disconnect()
      }
    },
    [latest],
  )
}

/** Nodes that decorate a control rather than add to the conversation. */
const DECORATION = '.ripple'

/** Inside this, changes belong to a card somebody is working in. */
const KEEP_SCROLL = '[data-keep-scroll]'

/**
 * A change that is not something new in the conversation: inside a card that
 * is being worked in, or only the press ripple coming and going.
 */
function isIncidental(record: MutationRecord): boolean {
  const target = record.target instanceof Element ? record.target : record.target.parentElement
  if (target?.closest(KEEP_SCROLL) != null) return true

  const nodes = [...Array.from(record.addedNodes), ...Array.from(record.removedNodes)]

  return nodes.length > 0 && nodes.every((node) => node instanceof Element && node.matches(DECORATION))
}
