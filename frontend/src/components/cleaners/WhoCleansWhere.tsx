import { useId, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowDown, ArrowUp, MapPinned, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import {
  cleanerAssignmentsQuery,
  cleanerOptionsQuery,
  saveCleanerAssignments,
  type AssignedCleaner,
  type CleanerOption,
  type PropertyCleaners,
} from '@/api/cleaners'
import { CollapsibleCard } from '@/components/CollapsibleCard'
import { QueryState } from '@/components/QueryState'
import { toast } from '@/lib/toast'

/**
 * Who cleans where: per property, a primary cleaner, backups in order, and
 * the access notes cleaners read on their turnovers. Each property saves on
 * its own.
 *
 * The rule the scheduler follows, said once here: a new turnover goes to the
 * primary if they can take work, else the first backup who can, else nobody
 * (it shows as Unassigned). Numbers on file without a login are listed but
 * never given work.
 */
export function WhoCleansWhere() {
  const assignments = useQuery(cleanerAssignmentsQuery())
  const options = useQuery(cleanerOptionsQuery())
  const rows = assignments.data?.data ?? []
  const withPrimary = rows.filter((row) => row.primary !== null).length

  return (
    <CollapsibleCard
      icon={<MapPinned size={18} aria-hidden />}
      title="Who cleans where"
      defaultOpen
      summary={
        assignments.data === undefined
          ? undefined
          : `${withPrimary} of ${rows.length} ${rows.length === 1 ? 'property has' : 'properties have'} a primary cleaner`
      }
      className="who-cleans"
    >
      <p className="small muted who-cleans__rule">
        Each new turnover goes to the property&rsquo;s primary cleaner. If they are switched off, it goes to the first
        backup who can take it; if nobody can, it waits as Unassigned. Changing this never moves a turnover somebody
        already has.
      </p>
      <QueryState
        isLoading={assignments.isLoading || options.isLoading}
        error={assignments.error ?? options.error}
        isEmpty={rows.length === 0}
        emptyTitle="No properties to staff yet"
        emptyBody="Properties you look after appear here."
      >
        <ul className="who-cleans__list">
          {rows.map((row) => (
            <li key={`${row.id}:${signature(row)}`}>
              <PropertyRow row={row} cleaners={options.data?.data ?? []} />
            </li>
          ))}
        </ul>
      </QueryState>
    </CollapsibleCard>
  )
}

function signature(row: PropertyCleaners): string {
  return [row.primary?.id ?? '', ...row.backups.map((backup) => backup.id), row.cleaner_access_notes ?? ''].join('|')
}

function PropertyRow({ row, cleaners }: { row: PropertyCleaners; cleaners: CleanerOption[] }) {
  const queryClient = useQueryClient()
  const uid = useId()
  const [primary, setPrimary] = useState<string>(row.primary?.id ?? '')
  const [backups, setBackups] = useState<string[]>(row.backups.map((backup) => backup.id))
  const [notes, setNotes] = useState(row.cleaner_access_notes ?? '')

  // Everybody this row can name: today's active cleaners, and anyone already
  // on it who is switched off (shown as such, so the list explains itself).
  const known = new Map<string, { name: string; active: boolean }>()
  for (const cleaner of cleaners) known.set(cleaner.id, { name: cleaner.name, active: cleaner.active })
  for (const person of [row.primary, ...row.backups].filter((p): p is AssignedCleaner => p !== null)) {
    if (!known.has(person.id)) known.set(person.id, { name: person.name, active: person.active })
  }
  const label = (id: string) => {
    const person = known.get(id)
    if (person === undefined) return 'Unknown'
    return person.active ? person.name : `${person.name} (switched off)`
  }

  const dirty =
    primary !== (row.primary?.id ?? '') ||
    backups.join(',') !== row.backups.map((backup) => backup.id).join(',') ||
    notes.trim() !== (row.cleaner_access_notes ?? '')

  const save = useMutation({
    mutationFn: () =>
      saveCleanerAssignments(row.id, {
        primary_id: primary === '' ? null : primary,
        backup_ids: backups,
        cleaner_access_notes: notes.trim() === '' ? null : notes.trim(),
      }),
    onSuccess: (result) => {
      queryClient.setQueryData(cleanerAssignmentsQuery().queryKey, (current) =>
        current === undefined ? current : { data: current.data.map((each) => (each.id === row.id ? result.data : each)) },
      )
      void queryClient.invalidateQueries({ queryKey: ['cleaners'], exact: true })
      void queryClient.invalidateQueries({ queryKey: ['cleaners', 'options'] })
      toast(`Saved ${row.name}`)
    },
  })

  const error = save.error instanceof ApiError ? save.error : save.error !== null ? new ApiError(0, 'That did not save. Try again.') : null
  const addable = [...known.entries()].filter(([id, person]) => person.active && id !== primary && !backups.includes(id))

  function choosePrimary(id: string) {
    setPrimary(id)
    setBackups((list) => list.filter((each) => each !== id))
  }

  function move(index: number, step: -1 | 1) {
    setBackups((list) => {
      const target = index + step
      const moving = list[index]
      const other = list[target]
      if (moving === undefined || other === undefined) return list

      const next = [...list]
      next[index] = other
      next[target] = moving
      return next
    })
  }

  return (
    <section className="who-cleans__row" aria-labelledby={`${uid}-name`}>
      <h3 id={`${uid}-name`} className="who-cleans__property">
        {row.name}
      </h3>

      <div className="who-cleans__fields">
        <div className="field">
          <label className="field__label" htmlFor={`${uid}-primary`}>
            Primary
          </label>
          <select id={`${uid}-primary`} value={primary} onChange={(event) => choosePrimary(event.target.value)}>
            <option value="">Nobody: turnovers wait as Unassigned</option>
            {[...known.entries()]
              .filter(([id, person]) => person.active || id === primary)
              .map(([id]) => (
                <option key={id} value={id}>
                  {label(id)}
                </option>
              ))}
          </select>
        </div>

        <div className="field">
          <span className="field__label" id={`${uid}-backups`}>
            Backups, in order
          </span>
          {backups.length === 0 ? (
            <p className="small faint who-cleans__none">No backups.</p>
          ) : (
            <ol className="who-cleans__backups" aria-labelledby={`${uid}-backups`}>
              {backups.map((id, index) => (
                <li key={id} className="who-cleans__backup">
                  <span className="who-cleans__order" aria-hidden>
                    {index + 1}
                  </span>
                  <span className="truncate">{label(id)}</span>
                  <span className="who-cleans__tools">
                    <button
                      type="button"
                      className="btn btn--ghost btn--sm"
                      aria-label={`Move ${label(id)} up`}
                      disabled={index === 0}
                      onClick={() => move(index, -1)}
                    >
                      <ArrowUp size={14} aria-hidden />
                    </button>
                    <button
                      type="button"
                      className="btn btn--ghost btn--sm"
                      aria-label={`Move ${label(id)} down`}
                      disabled={index === backups.length - 1}
                      onClick={() => move(index, 1)}
                    >
                      <ArrowDown size={14} aria-hidden />
                    </button>
                    <button
                      type="button"
                      className="btn btn--ghost btn--sm"
                      aria-label={`Remove ${label(id)} as backup`}
                      onClick={() => setBackups((list) => list.filter((each) => each !== id))}
                    >
                      <X size={14} aria-hidden />
                    </button>
                  </span>
                </li>
              ))}
            </ol>
          )}
          {addable.length > 0 && (
            <select
              aria-label={`Add a backup for ${row.name}`}
              value=""
              onChange={(event) => {
                const id = event.target.value
                if (id !== '') setBackups((list) => [...list, id])
              }}
            >
              <option value="">Add a backup…</option>
              {addable.map(([id, person]) => (
                <option key={id} value={id}>
                  {person.name}
                </option>
              ))}
            </select>
          )}
        </div>
      </div>

      {row.contacts.length > 0 && (
        <p className="small muted who-cleans__contacts">
          Also on file, without a login (never given turnovers automatically):{' '}
          {row.contacts.map((contact) => (contact.phone !== null ? `${contact.name} · ${contact.phone}` : contact.name)).join('; ')}
        </p>
      )}

      <div className="field">
        <label className="field__label" htmlFor={`${uid}-notes`}>
          Access notes for cleaners
        </label>
        <textarea
          id={`${uid}-notes`}
          rows={2}
          maxLength={2000}
          value={notes}
          placeholder="Where the key is, parking, bins, anything a cleaner needs to get in and out."
          onChange={(event) => setNotes(event.target.value)}
        />
        <p className="field__hint">Shown to the cleaner on each turnover here.</p>
      </div>

      {error !== null && (
        <div className="notice notice--error small" role="alert">
          {error.fieldError('primary_id') ?? error.fieldError('backup_ids') ?? error.fieldError('cleaner_access_notes') ?? error.message}
        </div>
      )}

      <div className="who-cleans__save">
        <button type="button" className="btn btn--primary btn--sm" disabled={!dirty || save.isPending} onClick={() => save.mutate()}>
          {save.isPending ? 'Saving…' : `Save ${row.name}`}
        </button>
        {dirty && !save.isPending && <span className="small faint">Not saved yet</span>}
      </div>
    </section>
  )
}
