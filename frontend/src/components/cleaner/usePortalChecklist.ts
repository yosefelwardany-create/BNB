import { useCallback, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import {
  saveChecklistItem,
  type ChecklistSaveResponse,
  type ChecklistStatus,
  type CleanerChecklistItem,
  type CleanerTurnoverResponse,
} from '@/api/cleaner'
import { proofMet, proofWords } from '@/components/cleaner/media'
import { useAutosave, type SyncState } from '@/components/cleaner/autosave'

interface Change {
  turnoverId: string
  itemId: string
  status: ChecklistStatus
  note: string | null
}

export interface PortalChecklist {
  statusOf: (turnoverId: string, item: CleanerChecklistItem) => ChecklistStatus
  /** A tap: shown at once, saved in the background (or, in the sample, kept here only). */
  set: (turnoverId: string, item: CleanerChecklistItem, status: ChecklistStatus, note: string | null, local: boolean) => void
  refuse: (itemId: string, message: string | null) => void
  refusals: Record<string, string>
  sync: SyncState
}

/**
 * The checklist as the cleaner has tapped it, ahead of the server.
 *
 * A tap shows at once and is queued for saving ({@see useAutosave}). Once
 * saved, the turnover in the cache takes the server's answer; a refusal puts
 * the item back and says why. Ticking an item that needs proof it does not
 * have is refused here, before anything is sent, with the same words the
 * server would use.
 */
export function usePortalChecklist(): PortalChecklist {
  const queryClient = useQueryClient()
  const [overrides, setOverrides] = useState<Record<string, { status: ChecklistStatus; note: string | null }>>({})
  const [refusals, setRefusals] = useState<Record<string, string>>({})

  const refuse = useCallback((itemId: string, message: string | null) => {
    setRefusals((current) => {
      if (message === null) {
        if (!(itemId in current)) return current
        const rest = { ...current }
        delete rest[itemId]
        return rest
      }
      return { ...current, [itemId]: message }
    })
  }, [])

  const autosave = useAutosave<Change, ChecklistSaveResponse>({
    send: (_key, change) => saveChecklistItem(change.turnoverId, change.itemId, { status: change.status, note: change.note }),
    onSaved: (key, change, result) => {
      queryClient.setQueryData<CleanerTurnoverResponse>(['cleaner-turnover', change.turnoverId, null], (current) =>
        current === undefined
          ? current
          : {
              ...current,
              data: {
                ...current.data,
                checklist: {
                  ...current.data.checklist,
                  done: result.checklist.done,
                  total: result.checklist.total,
                  sections: current.data.checklist.sections.map((section) => ({
                    ...section,
                    items: section.items.map((item) => (item.id === result.data.id ? result.data : item)),
                  })),
                },
              },
            },
      )
      // The server has the tap: its answer is what shows, unless another tap on
      // the same item is still on its way.
      setOverrides((current) => {
        const latest = current[key]
        if (latest === undefined || latest.status !== change.status || latest.note !== change.note) return current
        const rest = { ...current }
        delete rest[key]
        return rest
      })
      void queryClient.invalidateQueries({ queryKey: ['cleaner-turnovers'] })
    },
    onRefused: (key, change, error) => {
      setOverrides((current) => {
        const rest = { ...current }
        delete rest[key]
        return rest
      })
      refuse(change.itemId, error.message)
      void queryClient.invalidateQueries({ queryKey: ['cleaner-turnover', change.turnoverId] })
    },
  })

  const statusOf = useCallback(
    (turnoverId: string, item: CleanerChecklistItem) => overrides[`${turnoverId}:${item.id}`]?.status ?? item.status,
    [overrides],
  )

  const { save } = autosave
  const set = useCallback(
    (turnoverId: string, item: CleanerChecklistItem, status: ChecklistStatus, note: string | null, local: boolean) => {
      if (status === 'passed' && item.proof !== null && !proofMet(item)) {
        refuse(item.id, `Add ${proofWords(item.proof)} to "${item.label}" before ticking it.`)
        return
      }

      const key = `${turnoverId}:${item.id}`
      refuse(item.id, null)
      setOverrides((current) => ({ ...current, [key]: { status, note } }))
      if (!local) save(key, { turnoverId, itemId: item.id, status, note })
    },
    [refuse, save],
  )

  return { statusOf, set, refuse, refusals, sync: autosave.state }
}
