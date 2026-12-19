import { useState } from 'react'
import {
  failureText,
  pricingConflict,
  useUndoSuggestionBatch,
  type PricingConflict,
  type SuggestionBatch,
} from '@/api/pricingAssistant'

/** Where Undo was pressed, so what the server says back appears there and only there. */
export type UndoOrigin = 'notice' | 'history'

export interface UndoAttempt {
  batchId: string
  origin: UndoOrigin
  /** This attempt already asked to overwrite changes made by hand. */
  forced: boolean
  conflict: PricingConflict | null
  error: string | null
}

export interface UndoFlow {
  run: (batchId: string, origin: UndoOrigin, force?: boolean) => void
  /** The batch being undone right now, if any. */
  pendingId: string | null
  attemptFor: (batchId: string, origin: UndoOrigin) => UndoAttempt | null
  dismiss: () => void
}

/**
 * Undoing a batch, from the notice after Accept or from the history.
 *
 * The server refuses (409) when what the batch changed has moved since: a
 * later batch touched the same nights or settings, or somebody changed them
 * by hand. The refusal is shown where Undo was pressed, with what moved, and
 * "Undo anyway" is offered to overwrite the changes made by hand. A later
 * batch still blocks even then; the server says so, and it is not offered
 * twice.
 */
export function useUndoFlow({ onUndone }: { onUndone: (batch: SuggestionBatch) => void }): UndoFlow {
  const mutation = useUndoSuggestionBatch()
  const [attempt, setAttempt] = useState<UndoAttempt | null>(null)

  const run = (batchId: string, origin: UndoOrigin, force = false) => {
    setAttempt({ batchId, origin, forced: force, conflict: null, error: null })
    mutation.mutate(
      { batchId, force },
      {
        onSuccess: (result) => {
          setAttempt(null)
          onUndone(result.data)
        },
        onError: (failure) => {
          const conflict = pricingConflict(failure)
          setAttempt({
            batchId,
            origin,
            forced: force,
            conflict,
            error: conflict === null ? failureText(failure, 'It could not be undone.') : null,
          })
        },
      },
    )
  }

  return {
    run,
    pendingId: mutation.isPending ? (mutation.variables?.batchId ?? null) : null,
    attemptFor: (batchId, origin) =>
      attempt !== null && attempt.batchId === batchId && attempt.origin === origin ? attempt : null,
    dismiss: () => setAttempt(null),
  }
}
