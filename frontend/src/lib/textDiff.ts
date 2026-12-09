/**
 * A word-level diff of two texts, for showing what an approval would change.
 *
 * Words and the whitespace between them are separate tokens, so the pieces
 * joined back together are exactly the two inputs: the "before" side is every
 * `same` and `removed` piece, the "after" side every `same` and `added` piece.
 * That matters here more than prettiness, because what the reviewer reads has
 * to be exactly what is replaced and exactly what is written.
 *
 * A plain longest-common-subsequence table. Knowledge-base entries are short;
 * past a size where the table would be slow, the whole before is shown removed
 * and the whole after added, which is still exact, just less helpful.
 */

export interface DiffPiece {
  type: 'same' | 'removed' | 'added'
  text: string
}

const MAX_CELLS = 400_000

function tokens(text: string): string[] {
  return text.split(/(\s+)/).filter((token) => token !== '')
}

export function diffWords(before: string, after: string): DiffPiece[] {
  const a = tokens(before)
  const b = tokens(after)

  if (a.length * b.length > MAX_CELLS) {
    return merge([
      ...(before === '' ? [] : [{ type: 'removed' as const, text: before }]),
      ...(after === '' ? [] : [{ type: 'added' as const, text: after }]),
    ])
  }

  // lengths[i][j]: the longest common run of a[i..] and b[j..].
  const lengths: number[][] = Array.from({ length: a.length + 1 }, () => new Array<number>(b.length + 1).fill(0))

  for (let i = a.length - 1; i >= 0; i--) {
    for (let j = b.length - 1; j >= 0; j--) {
      lengths[i]![j] = a[i] === b[j] ? lengths[i + 1]![j + 1]! + 1 : Math.max(lengths[i + 1]![j]!, lengths[i]![j + 1]!)
    }
  }

  const pieces: DiffPiece[] = []
  let i = 0
  let j = 0

  while (i < a.length && j < b.length) {
    if (a[i] === b[j]) {
      pieces.push({ type: 'same', text: a[i]! })
      i++
      j++
    } else if (lengths[i + 1]![j]! >= lengths[i]![j + 1]!) {
      pieces.push({ type: 'removed', text: a[i]! })
      i++
    } else {
      pieces.push({ type: 'added', text: b[j]! })
      j++
    }
  }

  for (; i < a.length; i++) pieces.push({ type: 'removed', text: a[i]! })
  for (; j < b.length; j++) pieces.push({ type: 'added', text: b[j]! })

  return merge(pieces)
}

/** Adjacent pieces of the same kind as one, so a changed sentence is one mark. */
function merge(pieces: DiffPiece[]): DiffPiece[] {
  const merged: DiffPiece[] = []

  for (const piece of pieces) {
    const last = merged[merged.length - 1]

    if (last !== undefined && last.type === piece.type) {
      last.text += piece.text
    } else {
      merged.push({ ...piece })
    }
  }

  return merged
}
