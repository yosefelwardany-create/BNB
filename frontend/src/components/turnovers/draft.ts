import type { DraftPhoto, ReadyDraft } from '@/api/turnovers'

/** How the sheet changes a draft the page keeps: always from its latest state. */
export type DraftUpdate = (change: (current: ReadyDraft) => ReadyDraft) => void

/** A preview address for a chosen photo, where the browser can make one. */
export function previewOf(file: File): string | null {
  if (typeof URL.createObjectURL !== 'function') return null

  try {
    return URL.createObjectURL(file)
  } catch {
    return null
  }
}

/** Let a preview's memory go. */
export function forgetPreview(photo: DraftPhoto): void {
  if (photo.preview !== null && typeof URL.revokeObjectURL === 'function') URL.revokeObjectURL(photo.preview)
}
