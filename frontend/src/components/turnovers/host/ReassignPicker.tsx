import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check } from 'lucide-react'
import { ApiError } from '@/api/client'
import {
  assignCleaner,
  cleanerOptionsQuery,
  patchTurnover,
  refreshSchedule,
  type CleanerOption,
  type TurnoverDetail,
} from '@/api/turnoverSchedule'
import { TURNOVER_STATE_COLOURS, TURNOVER_STATE_LABELS } from '@/api/turnoverState'
import { toast } from '@/lib/toast'

const RANKS: Record<'primary' | 'backup', string> = { primary: 'Primary', backup: 'Backup' }

/**
 * One click gives the clean to somebody else. The schedule shows the change
 * at once and puts it back if the server refuses.
 */
export function ReassignPicker({ turnover }: { turnover: TurnoverDetail }) {
  const queryClient = useQueryClient()
  const cleaners = useQuery(cleanerOptionsQuery(turnover.property.id))
  const list = (cleaners.data?.data ?? []).filter((cleaner) => cleaner.active)

  const reassign = useMutation({
    mutationFn: (cleaner: CleanerOption) => assignCleaner(turnover.id, cleaner.id),
    onMutate: async (cleaner) => {
      await queryClient.cancelQueries({ queryKey: ['turnover-schedule'] })
      const rollback = patchTurnover(queryClient, turnover.id, (row) => {
        const state = row.state === 'unassigned' ? 'scheduled' : row.state

        return {
          ...row,
          assignee: { id: cleaner.id, name: cleaner.name, initials: cleaner.initials },
          state,
          state_label: TURNOVER_STATE_LABELS[state],
          state_colour: TURNOVER_STATE_COLOURS[state],
        }
      })

      return { rollback }
    },
    onError: (error, cleaner, context) => {
      context?.rollback()
      toast(`${cleaner.name} was not given this clean`, {
        tone: 'error',
        body: error instanceof ApiError ? error.message : 'Nothing was changed.',
      })
    },
    onSuccess: (_result, cleaner) => toast(`Given to ${cleaner.name}`, { body: 'They have been told in Habitat.' }),
    onSettled: () => refreshSchedule(queryClient),
  })

  if (cleaners.isLoading) return <p className="small muted">Loading cleaners…</p>

  if (cleaners.isError) {
    return (
      <p className="small muted" role="status">
        The cleaner list could not be loaded, so the clean cannot be reassigned from here right now.
      </p>
    )
  }

  if (list.length === 0) {
    return <p className="small muted">Nobody is set up to clean this property yet. Add cleaners under Cleaners.</p>
  }

  return (
    <ul className="th-reassign" aria-label="Give this clean to">
      {list.map((cleaner) => {
        const current = turnover.assignee?.id === cleaner.id

        return (
          <li key={cleaner.id}>
            <button
              type="button"
              className={`th-reassign__option${current ? ' th-reassign__option--current' : ''}`}
              aria-pressed={current}
              disabled={current || reassign.isPending}
              onClick={() => reassign.mutate(cleaner)}
            >
              <span className="th-avatar th-avatar--sm" aria-hidden>
                {cleaner.initials}
              </span>
              <span className="th-reassign__name">{cleaner.name}</span>
              {cleaner.rank !== null && <span className={`th-rank th-rank--${cleaner.rank}`}>{RANKS[cleaner.rank]}</span>}
              {current && <Check size={14} aria-label="On it now" />}
            </button>
          </li>
        )
      })}
    </ul>
  )
}
