import { useId, useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Pencil, Plus, Trash2 } from 'lucide-react'
import { Link } from 'react-router-dom'
import { ApiError } from '@/api/client'
import {
  addAngle,
  photoChecksKey,
  placeHistoryQuery,
  removeAngle,
  setStandardActive,
  standardQuery,
  updateAngle,
  type Angle,
  type AngleInput,
  type Standard,
} from '@/api/photoChecks'
import { CheckPhoto } from '@/components/photo-checks/CheckPhoto'
import { CHECK_COLOUR, KIND_LABEL } from '@/components/photo-checks/status'
import { QueryState } from '@/components/QueryState'
import { ConfirmDialog } from '@/components/turnovers/host/ConfirmDialog'
import { useAuth } from '@/lib/auth'
import { formatMoment } from '@/lib/datetime'
import { toast } from '@/lib/toast'

/** What one apartment should look like, and the checks made of it. */
export function StandardDetail({ id }: { id: string }) {
  const query = useQuery(standardQuery(id))

  return (
    <QueryState isLoading={query.isLoading} error={query.error}>
      {query.data !== undefined && <Body standard={query.data.data} />}
    </QueryState>
  )
}

function failed(title: string) {
  return (error: unknown) => toast(title, { tone: 'error', body: error instanceof ApiError ? error.message : undefined })
}

function Body({ standard }: { standard: Standard }) {
  const { can } = useAuth()
  const mayManage = can('inspections.manage')
  const queryClient = useQueryClient()
  const refresh = () => queryClient.invalidateQueries({ queryKey: photoChecksKey })
  const [adding, setAdding] = useState(standard.angles.length === 0)
  const ready = standard.angles.filter((angle) => angle.reference !== null).length

  const active = useMutation({
    mutationFn: (next: boolean) => setStandardActive(standard.id, next),
    onSuccess: refresh,
    onError: failed('Nothing was changed'),
  })
  const add = useMutation({
    mutationFn: (input: AngleInput) => addAngle(standard.id, input),
    onSuccess: () => {
      setAdding(false)
      void refresh()
    },
    onError: failed('The angle was not added'),
  })

  return (
    <div className="pc-standard">
      <header className="pc-check__header">
        <div>
          <h2>{standard.unit_name === null ? standard.name : `${standard.name}, ${standard.unit_name}`}</h2>
          <p className="small muted">
            {ready} of {standard.angles.length} {standard.angles.length === 1 ? 'angle has its' : 'angles have their'} reference photo. Photos are
            taken on site, in the Habitat Supervisor app.
          </p>
        </div>
        {mayManage && (
          <button
            type="button"
            className={`btn ${standard.is_active ? '' : 'btn--primary'}`}
            disabled={active.isPending || (!standard.is_active && ready === 0)}
            onClick={() => active.mutate(!standard.is_active)}
          >
            {standard.is_active ? 'Turn the check off' : 'Turn the check on'}
          </button>
        )}
      </header>
      <p className={`notice small ${standard.is_active ? 'notice--info' : 'notice--warning'}`}>
        {standard.is_active
          ? 'On: a clean here closes only after its photo check passes.'
          : 'Off: cleans here close as they always have. Turn it on once the reference photos are taken.'}
      </p>

      <ul className="pc-angles">
        {standard.angles.map((angle) => (
          <AngleCard key={angle.id} angle={angle} mayEdit={mayManage || !standard.is_active} mayRemove={mayManage} onChanged={refresh} />
        ))}
      </ul>

      {adding ? (
        <AngleForm busy={add.isPending} submitLabel="Add angle" onSubmit={(input) => add.mutate(input)} onCancel={() => setAdding(false)} />
      ) : (
        (mayManage || !standard.is_active) && (
          <button type="button" className="btn pc-standard__add" onClick={() => setAdding(true)}>
            <Plus size={15} aria-hidden /> Add an angle
          </button>
        )
      )}

      <History standard={standard} />
    </div>
  )
}

function AngleCard({ angle, mayEdit, mayRemove, onChanged }: { angle: Angle; mayEdit: boolean; mayRemove: boolean; onChanged: () => Promise<void> }) {
  const [editing, setEditing] = useState(false)
  const [removing, setRemoving] = useState(false)
  const label = `${angle.room}: ${angle.name}`
  const save = useMutation({
    mutationFn: (input: AngleInput) => updateAngle(angle.id, input),
    onSuccess: () => {
      setEditing(false)
      void onChanged()
    },
    onError: failed('The angle was not saved'),
  })
  const remove = useMutation({
    mutationFn: () => removeAngle(angle.id),
    onSuccess: () => {
      setRemoving(false)
      void onChanged()
    },
    onError: failed('The angle was not removed'),
  })

  if (editing) {
    return (
      <li className="pc-angle">
        <AngleForm angle={angle} busy={save.isPending} submitLabel="Save" onSubmit={(input) => save.mutate(input)} onCancel={() => setEditing(false)} />
      </li>
    )
  }

  return (
    <li className="pc-angle">
      <div className="pc-angle__title">
        <h3>{label}</h3>
        <div className="row">
          {mayEdit && (
            <button type="button" className="btn btn--sm btn--ghost" aria-label={`Edit ${label}`} onClick={() => setEditing(true)}>
              <Pencil size={14} aria-hidden />
            </button>
          )}
          {mayRemove && (
            <button type="button" className="btn btn--sm btn--ghost" aria-label={`Remove ${label}`} onClick={() => setRemoving(true)}>
              <Trash2 size={14} aria-hidden />
            </button>
          )}
        </div>
      </div>
      <CheckPhoto picture={angle.reference} alt={label} />
      {angle.reference === null && <p className="small muted">Not asked for in checks until its reference photo is taken in the app.</p>}
      {angle.guidance !== null && <p className="small">Where to stand: {angle.guidance}</p>}
      {angle.look_for !== null && <p className="small">Look for: {angle.look_for}</p>}
      {removing && (
        <ConfirmDialog title={`Remove “${label}”?`} confirmLabel="Remove" danger busy={remove.isPending} onConfirm={() => remove.mutate()} onCancel={() => setRemoving(false)}>
          <p>Checks no longer ask for it. Photos already taken stay with their checks.</p>
        </ConfirmDialog>
      )}
    </li>
  )
}

function AngleForm({
  angle,
  busy,
  submitLabel,
  onSubmit,
  onCancel,
}: {
  angle?: Angle
  busy: boolean
  submitLabel: string
  onSubmit: (input: AngleInput) => void
  onCancel: () => void
}) {
  const id = useId()
  const [draft, setDraft] = useState({ room: angle?.room ?? '', name: angle?.name ?? '', guidance: angle?.guidance ?? '', look_for: angle?.look_for ?? '' })
  const orNull = (value: string) => (value.trim() === '' ? null : value.trim())
  const field = (key: keyof typeof draft, label: string, max: number, placeholder: string, required = false) => (
    <div className="field">
      <label className="field__label" htmlFor={`${id}-${key}`}>
        {label}
      </label>
      <input
        id={`${id}-${key}`}
        value={draft[key]}
        maxLength={max}
        placeholder={placeholder}
        required={required}
        onChange={(event) => setDraft({ ...draft, [key]: event.target.value })}
      />
    </div>
  )

  return (
    <form
      className="pc-angle-form"
      onSubmit={(event: FormEvent) => {
        event.preventDefault()
        onSubmit({ room: draft.room.trim(), name: draft.name.trim(), guidance: orNull(draft.guidance), look_for: orNull(draft.look_for) })
      }}
    >
      {field('room', 'Room', 80, 'Kitchen', true)}
      {field('name', 'Angle', 120, 'From the door', true)}
      {field('guidance', 'Where to stand (optional)', 500, 'In the doorway, phone at chest height')}
      {field('look_for', 'What the check should look for (optional)', 500, 'Hob, sink, bin closed')}
      <div className="row">
        <button type="submit" className="btn btn--primary btn--sm" disabled={busy || draft.room.trim() === '' || draft.name.trim() === ''}>
          {submitLabel}
        </button>
        <button type="button" className="btn btn--sm" onClick={onCancel}>
          Cancel
        </button>
      </div>
    </form>
  )
}

function History({ standard }: { standard: Standard }) {
  const history = useQuery(placeHistoryQuery(standard.property_id, standard.unit_id))
  const checks = history.data?.data ?? []

  return (
    <section>
      <h3>Checks</h3>
      <QueryState isLoading={history.isLoading} error={history.error}>
        {checks.length === 0 ? (
          <p className="small muted">None yet.</p>
        ) : (
          <ul className="pc-history">
            {checks.map((check) => (
              <li key={check.id}>
                <Link to={`/turnovers/photo-checks?check=${check.id}`}>
                  {KIND_LABEL[check.kind]}
                  {check.started_at !== null && ` · ${formatMoment(check.started_at)}`}
                </Link>
                <span className={`chip chip--${CHECK_COLOUR[check.status]}`}>{check.status_label}</span>
              </li>
            ))}
          </ul>
        )}
      </QueryState>
    </section>
  )
}
