import type { WhatsAppTemplate } from '@/api/types'

/**
 * Filling in an approved WhatsApp template: its body holds {{1}}, {{2}}...
 * placeholders, one value each, sent in order. Meta approved the words around
 * them, so only the values are ours to write.
 */

/** A piece of a template body: its own words, or a placeholder and the value typed for it. */
export type TemplatePiece = { kind: 'text'; text: string } | { kind: 'value'; number: number; value: string }

const PLACEHOLDER = /\{\{\s*(\d+)\s*\}\}/g

/** A template, told apart from the same name in another language. */
export function templateKey(template: Pick<WhatsAppTemplate, 'name' | 'language'>): string {
  return `${template.name}:${template.language}`
}

/** The body cut at its placeholders, each with the value typed for it (blank until typed). */
export function templatePieces(body: string, values: string[]): TemplatePiece[] {
  const pieces: TemplatePiece[] = []
  let last = 0

  for (const match of body.matchAll(PLACEHOLDER)) {
    const at = match.index ?? 0
    if (at > last) pieces.push({ kind: 'text', text: body.slice(last, at) })

    const number = Number(match[1])
    pieces.push({ kind: 'value', number, value: values[number - 1] ?? '' })
    last = at + match[0].length
  }

  if (last < body.length) pieces.push({ kind: 'text', text: body.slice(last) })

  return pieces
}

/** The body as the guest will read it. */
export function fillTemplate(body: string, values: string[]): string {
  return templatePieces(body, values)
    .map((piece) => (piece.kind === 'text' ? piece.text : piece.value.trim() !== '' ? piece.value : `{{${piece.number}}}`))
    .join('')
}

/** "Utility", "Marketing", "Authentication". */
export function categoryLabel(category: string): string {
  const lower = category.toLowerCase().replaceAll('_', ' ')

  return lower.charAt(0).toUpperCase() + lower.slice(1)
}
