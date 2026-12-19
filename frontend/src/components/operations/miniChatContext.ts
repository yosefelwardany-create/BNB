import { createContext, useContext } from 'react'
import type { AgentRef, BoardCard } from '@/api/operationsBoard'

/**
 * The mini chat's moving parts, apart from its components.
 *
 * One chat is open at a time, for one bot about one card. The bot's face on a
 * card opens it: pointing at the face for a moment opens a preview, pressing
 * or tapping it opens it with the focus in its box. A face is told apart from
 * the same bot's face elsewhere (a card, the card's detail panel) by its key.
 */

/** How long the pointer rests on a face before the chat opens. */
export const OPEN_DELAY = 450

/** How long the chat waits after the pointer leaves, so it can be reached. */
export const CLOSE_DELAY = 300

export interface ChatTarget {
  card: BoardCard
  agent: AgentRef
}

export interface MiniChatControls {
  /** The face whose chat is open, if any. */
  openKey: string | null
  /** The pointer came to rest on a face: open a preview after a moment. */
  hoverStart: (target: ChatTarget, key: string) => void
  /** The pointer left a face: close its preview after a moment. */
  hoverEnd: (key: string) => void
  /** A face was focused from the keyboard: open a preview after a moment. */
  focusStart: (target: ChatTarget, key: string) => void
  /** A face lost the focus, to `next`. */
  blur: (key: string, next: EventTarget | null) => void
  /** Pressed or tapped: open now with the focus inside, or close if already open. */
  openNow: (target: ChatTarget, key: string) => void
  /** Close the chat, giving the focus back to its face when asked. */
  close: (returnFocus: boolean) => void
}

export const MiniChatContext = createContext<MiniChatControls | null>(null)

/** The board's mini chat; null outside a MiniChatProvider. */
export function useMiniChat(): MiniChatControls | null {
  return useContext(MiniChatContext)
}

/** A face's key: where it is drawn, which card, which bot. */
export function chatKey(slot: string, cardId: string, agentId: string): string {
  return `${slot}:${cardId}:${agentId}`
}

/** The face a chat belongs to, as drawn now. */
export function findAnchor(key: string): HTMLElement | null {
  if (typeof document === 'undefined') return null

  return (
    Array.from(document.querySelectorAll<HTMLElement>('[data-chat-key]')).find(
      (element) => element.getAttribute('data-chat-key') === key,
    ) ?? null
  )
}

export interface Box {
  left: number
  top: number
  width: number
  height: number
}

export interface Spot {
  left: number
  top: number
  /** Which side of the face it opened on. */
  side: 'below' | 'above'
}

/** The gap kept from the face, and from the window's edges. */
const GAP = 8
const EDGE = 8

/**
 * Where the chat goes for a face: below it when it fits (or fits better than
 * above), above it otherwise, and shifted along so it never leaves the window.
 */
export function placePopover(anchor: Box, size: { width: number; height: number }, viewport: { width: number; height: number }): Spot {
  const below = viewport.height - (anchor.top + anchor.height) - GAP - EDGE
  const above = anchor.top - GAP - EDGE
  const side: Spot['side'] = below >= size.height || below >= above ? 'below' : 'above'

  const top = side === 'below' ? anchor.top + anchor.height + GAP : anchor.top - GAP - size.height
  const left = anchor.left + anchor.width / 2 - size.width / 2

  return {
    side,
    top: clamp(top, EDGE, viewport.height - size.height - EDGE),
    left: clamp(left, EDGE, viewport.width - size.width - EDGE),
  }
}

function clamp(value: number, min: number, max: number): number {
  // A window smaller than the chat keeps its top left corner in view.
  return Math.max(min, Math.min(value, Math.max(min, max)))
}
