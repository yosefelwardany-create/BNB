import { useCallback, useState, type ReactNode } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Copy, UserPlus, Wand2 } from 'lucide-react'
import {
  assignUnassignedTurnovers,
  cleanerAssignmentsQuery,
  cleanersQuery,
  createCleaner,
  renewCleanerInvitation,
  setCleanerActive,
  updateCleaner,
  withdrawCleanerInvitation,
  type Cleaner,
  type CleanerInput,
  type CleanerSaved,
  type CleanerStatus,
} from '@/api/cleaners'
import { CleanerCard, type CleanerAction } from '@/components/cleaners/CleanerCard'
import { CleanerDialog } from '@/components/cleaners/CleanerDialog'
import { ConfirmAction } from '@/components/cleaners/ConfirmAction'
import { WhoCleansWhere } from '@/components/cleaners/WhoCleansWhere'
import { QueryState } from '@/components/QueryState'
import { Segmented } from '@/components/Segmented'
import { useAuth } from '@/lib/auth'
import { copyText } from '@/lib/clipboard'
import { toast } from '@/lib/toast'
import { TurnoversTabs } from '@/pages/turnovers/TurnoversTabs'

type Filter = 'all' | CleanerStatus
type Confirming = { action: Exclude<CleanerAction, 'edit'>; cleaner: Cleaner } | { action: 'assign' }

const FILTERS: { value: Filter; label: string }[] = [
  { value: 'all', label: 'All' },
  { value: 'active', label: 'Active' },
  { value: 'invited', label: 'Invited' },
  { value: 'deactivated', label: 'Switched off' },
]

/**
 * Cleaners: the host's list of cleaner logins and who cleans where.
 *
 * Cards for every cleaner (active, invited, switched off), adding one by
 * invitation link or with a password set now, and the per-property primary
 * and backups the turnover scheduler hands work to. "Assign unassigned
 * turnovers" fills the gaps for upcoming cleans nobody holds, once confirmed.
 */
export function CleanersTab() {
  const { can, canAny } = useAuth()
  const queryClient = useQueryClient()
  const cleaners = useQuery(cleanersQuery())
  const managesCoverage = canAny(['tasks.assign', 'properties.update'])
  const assignments = useQuery({ ...cleanerAssignmentsQuery(), enabled: managesCoverage })

  const [filter, setFilter] = useState<Filter>('all')
  const [dialog, setDialog] = useState<{ cleaner?: Cleaner } | null>(null)
  const [confirming, setConfirming] = useState<Confirming | null>(null)
  const [link, setLink] = useState<{ name: string; url: string } | null>(null)
  const [assignResult, setAssignResult] = useState<string | null>(null)

  const meta = cleaners.data?.meta
  const rows = cleaners.data?.data ?? []
  const shown = filter === 'all' ? rows : rows.filter((row) => row.status === filter)
  const counts = rows.reduce<Record<CleanerStatus, number>>(
    (all, row) => ({ ...all, [row.status]: all[row.status] + 1 }),
    { active: 0, invited: 0, deactivated: 0 },
  )
  const allowed = meta?.can ?? { create: false, update: false, deactivate: false, assign: false }
  const properties = managesCoverage ? (assignments.data?.data.map((row) => ({ id: row.id, name: row.name })) ?? null) : null

  const refresh = useCallback(() => {
    void queryClient.invalidateQueries({ queryKey: ['cleaners'] })
    void queryClient.invalidateQueries({ queryKey: ['turnovers'] })
  }, [queryClient])

  const saved = (result: CleanerSaved) => {
    refresh()
    toast(result.message)
    if (result.meta?.accept_url != null) setLink({ name: result.data.name, url: result.meta.accept_url })
  }

  const save = useMutation({
    mutationFn: ({ cleaner, input }: { cleaner?: Cleaner; input: CleanerInput }) =>
      cleaner === undefined ? createCleaner(input) : updateCleaner(cleaner.id, input),
    onSuccess: (result) => {
      setDialog(null)
      saved(result)
    },
  })

  const act = useMutation({
    mutationFn: async (what: Confirming) => {
      switch (what.action) {
        case 'deactivate':
          return setCleanerActive(what.cleaner.id, false)
        case 'reactivate':
          return setCleanerActive(what.cleaner.id, true)
        case 'renew':
          return renewCleanerInvitation(what.cleaner.id)
        case 'withdraw':
          return withdrawCleanerInvitation(what.cleaner.id)
        case 'assign':
          return assignUnassignedTurnovers()
      }
    },
    onSuccess: (result, what) => {
      setConfirming(null)

      if (what.action === 'assign') {
        refresh()
        setAssignResult(result.message)
        return
      }

      if (what.action === 'withdraw') {
        refresh()
        toast(result.message)
        return
      }

      saved(result as CleanerSaved)
    },
  })

  const closeDialog = useCallback(() => {
    setDialog(null)
    save.reset()
  }, [save])

  const closeConfirm = useCallback(() => {
    setConfirming(null)
    act.reset()
  }, [act])

  function onAction(action: CleanerAction, cleaner: Cleaner) {
    if (action === 'edit') {
      save.reset()
      setDialog({ cleaner })
      return
    }

    act.reset()
    setConfirming({ action, cleaner })
  }

  async function copyLink(url: string) {
    const copied = await copyText(url)
    toast(copied ? 'Link copied' : 'Copy did not work: select the link and copy it yourself', { tone: copied ? 'success' : 'error' })
  }

  return (
    <>
      <TurnoversTabs />

      <div className="cleaners-page">
        <div className="page-header">
          <div>
            <h1>Cleaners</h1>
            <div className="page-header__subtitle">
              Who cleans for you, and where. Cleaners sign in to see only the turnovers given to them.
            </div>
          </div>
          <div className="cleaners-page__actions">
            {can('tasks.assign') && (
              <button
                type="button"
                className="btn btn--sm"
                onClick={() => {
                  act.reset()
                  setAssignResult(null)
                  setConfirming({ action: 'assign' })
                }}
              >
                <Wand2 size={15} aria-hidden />
                <span>Assign unassigned turnovers</span>
              </button>
            )}
            {allowed.create && (
              <button
                type="button"
                className="btn btn--primary btn--sm"
                disabled={meta === undefined}
                onClick={() => {
                  save.reset()
                  setDialog({})
                }}
              >
                <UserPlus size={15} aria-hidden />
                <span>Add cleaner</span>
              </button>
            )}
          </div>
        </div>

        {link !== null && (
          <div className="notice notice--warning cleaners-page__link" role="status">
            <div className="strong">Send {link.name} this link to set up their login</div>
            <div className="small">
              It is shown once and works for 14 days. Email may not reach them, so pass it on yourself, by message or
              however you usually reach them.
            </div>
            <pre className="secret">{link.url}</pre>
            <div className="row">
              <button type="button" className="btn btn--sm" onClick={() => void copyLink(link.url)}>
                <Copy size={14} aria-hidden />
                <span>Copy link</span>
              </button>
              <button type="button" className="btn btn--ghost btn--sm" onClick={() => setLink(null)}>
                I have sent it
              </button>
            </div>
          </div>
        )}

        {assignResult !== null && (
          <div className="notice notice--info cleaners-page__result" role="status">
            <span>{assignResult}</span>
            <button type="button" className="btn btn--ghost btn--sm" onClick={() => setAssignResult(null)}>
              Dismiss
            </button>
          </div>
        )}

        <section className="cleaners-page__people" aria-labelledby="cleaners-heading">
          <div className="cleaners-page__toolbar">
            <h2 id="cleaners-heading" className="cleaners-page__heading">
              {rows.length === 0 ? 'Your cleaners' : `${counts.active} active · ${counts.invited} invited · ${counts.deactivated} switched off`}
            </h2>
            {rows.length > 0 && <Segmented label="Show" value={filter} options={FILTERS} onChange={setFilter} />}
          </div>

          <QueryState
            isLoading={cleaners.isLoading}
            error={cleaners.error}
            isEmpty={shown.length === 0}
            emptyTitle={rows.length === 0 ? 'No cleaners yet' : 'Nobody here'}
            emptyBody={
              rows.length === 0
                ? allowed.create
                  ? 'Add your first cleaner: send them an invitation link, or set a password now and tell them in person.'
                  : 'Somebody who manages the team can add cleaners.'
                : 'No cleaner has this status.'
            }
          >
            <div className="cleaners-grid">
              {shown.map((cleaner) => (
                <CleanerCard key={cleaner.id} cleaner={cleaner} can={allowed} onAction={onAction} />
              ))}
            </div>
          </QueryState>
        </section>

        {managesCoverage && <WhoCleansWhere />}
      </div>

      {dialog !== null && meta !== undefined && (
        <CleanerDialog
          cleaner={dialog.cleaner}
          properties={properties}
          currencies={meta.currencies}
          defaultCurrency={meta.default_currency}
          units={meta.pay_rate_units}
          pending={save.isPending}
          error={save.error}
          onSubmit={(input) => save.mutate({ cleaner: dialog.cleaner, input })}
          onClose={closeDialog}
        />
      )}

      {confirming !== null && (
        <ConfirmAction
          {...confirmCopy(confirming)}
          busy={act.isPending}
          error={act.error}
          onConfirm={() => act.mutate(confirming)}
          onClose={closeConfirm}
        />
      )}
    </>
  )
}

function confirmCopy(what: Confirming): { title: string; confirmLabel: string; danger?: boolean; children: ReactNode } {
  switch (what.action) {
    case 'assign':
      return {
        title: 'Assign unassigned turnovers?',
        confirmLabel: 'Assign them',
        children: (
          <p>
            Every upcoming turnover nobody has yet goes to its property&rsquo;s primary cleaner, or the first backup who
            can take it. Turnovers that already have someone, or have started, are not touched. Each cleaner is notified.
          </p>
        ),
      }
    case 'deactivate': {
      const count = what.cleaner.upcoming_turnovers
      return {
        title: `Switch ${what.cleaner.name} off?`,
        confirmLabel: 'Switch off',
        danger: true,
        children: (
          <>
            <p>They can no longer sign in, and get no new turnovers.</p>
            {count > 0 && (
              <p>
                Their {count} upcoming {count === 1 ? 'turnover goes' : 'turnovers go'} to each property&rsquo;s next
                cleaner. Any with nobody to take {count === 1 ? 'it is' : 'them are'} left unassigned, and you are
                notified.
              </p>
            )}
          </>
        ),
      }
    }
    case 'reactivate':
      return {
        title: `Switch ${what.cleaner.name} back on?`,
        confirmLabel: 'Switch back on',
        children: (
          <p>
            They can sign in again, and new turnovers at their properties go to them. Turnovers handed to somebody else
            while they were off stay where they are.
          </p>
        ),
      }
    case 'renew':
      return {
        title: `New invitation link for ${what.cleaner.name}?`,
        confirmLabel: 'Make a new link',
        children: <p>You get a fresh link to send them. The old link stops working.</p>,
      }
    case 'withdraw':
      return {
        title: `Withdraw ${what.cleaner.name}'s invitation?`,
        confirmLabel: 'Withdraw',
        danger: true,
        children: <p>The link stops working and they are taken off the list. You can invite them again later.</p>,
      }
  }
}
