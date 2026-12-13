import { useId, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Copy, Eye, ListChecks } from 'lucide-react'
import { ApiError } from '@/api/client'
import {
  applyChecklist,
  cleaningChecklistsQuery,
  saveChecklist,
  starterRoomsQuery,
  upcomingCountQuery,
  type ChecklistTemplate,
  type StarterRoom,
} from '@/api/checklists'
import { QueryState } from '@/components/QueryState'
import { ChecklistBuilder } from '@/components/turnovers/host/ChecklistBuilder'
import { fromRooms, starterRoom, toRooms, type DraftRoom } from '@/components/turnovers/host/checklistDraft'
import { ConfirmDialog } from '@/components/turnovers/host/ConfirmDialog'
import { DuplicateDialog } from '@/components/turnovers/host/DuplicateDialog'
import { usePropertyOptions, type Option } from '@/lib/options'
import { toast } from '@/lib/toast'
import { TurnoversTabs } from '@/pages/turnovers/TurnoversTabs'

const GENERAL = ''

/**
 * Room-by-room cleaning checklists, per listing.
 *
 * A listing uses its own checklist when it has one, and the general one when
 * it does not. Saving here never changes a clean already issued; "Apply to
 * upcoming turnovers" re-issues it on cleans nobody has started.
 */
export function ChecklistsTab() {
  const id = useId()
  const { options: properties, isLoading: loadingProperties } = usePropertyOptions()
  const templates = useQuery(cleaningChecklistsQuery())
  const starters = useQuery(starterRoomsQuery())
  const [propertyId, setPropertyId] = useState<string>(GENERAL)

  const active = (templates.data?.data ?? []).filter((template) => template.is_active)
  const general = active.find((template) => template.property_id === null && template.is_default) ?? active.find((template) => template.property_id === null) ?? null
  const own = propertyId === GENERAL ? general : (active.find((template) => template.property_id === propertyId) ?? null)
  const property = properties.find((each) => each.value === propertyId) ?? null

  return (
    <>
      <TurnoversTabs />
      <div className="th-page th-checklists">
        <div className="page-header th-page__header">
          <div>
            <h1>Checklists</h1>
            <div className="page-header__subtitle">What “clean” means, room by room, and the proof each step asks for.</div>
          </div>
          <Link className="btn btn--sm" to="/turnovers?view_as=sample">
            <Eye size={15} aria-hidden /> Try it as a cleaner
          </Link>
        </div>

        <div className="th-checklists__picker">
          <label className="field__label" htmlFor={`${id}-property`}>
            Checklist for
          </label>
          <select id={`${id}-property`} value={propertyId} onChange={(event) => setPropertyId(event.target.value)} disabled={loadingProperties}>
            <option value={GENERAL}>Every listing (the general checklist)</option>
            {properties.map((each) => (
              <option key={each.value} value={each.value}>
                {each.label}
                {active.some((template) => template.property_id === each.value) ? ' · own checklist' : ''}
              </option>
            ))}
          </select>
        </div>

        <QueryState isLoading={templates.isLoading || starters.isLoading} error={templates.error ?? starters.error}>
          <Editor
            key={`${propertyId}:${own?.id ?? 'new'}`}
            propertyId={propertyId === GENERAL ? null : propertyId}
            propertyName={property?.label ?? null}
            template={own}
            base={own ?? general}
            starters={starters.data?.data ?? []}
            properties={properties}
          />
        </QueryState>
      </div>
    </>
  )
}

function Editor({
  propertyId,
  propertyName,
  template,
  base,
  starters,
  properties,
}: {
  propertyId: string | null
  propertyName: string | null
  /** This listing's own checklist (or the general one), when there is one. */
  template: ChecklistTemplate | null
  /** What the editor starts from: its own, or the general one it uses today. */
  base: ChecklistTemplate | null
  starters: StarterRoom[]
  properties: Option[]
}) {
  const queryClient = useQueryClient()
  const [rooms, setRooms] = useState<DraftRoom[]>(() => toRooms(base?.items ?? []))
  const [saved, setSaved] = useState(() => JSON.stringify(fromRooms(toRooms(template?.items ?? []))))
  const [duplicating, setDuplicating] = useState(false)
  const [applying, setApplying] = useState<number | null>(null)

  const items = fromRooms(rooms)
  const dirty = template === null ? items.length > 0 : JSON.stringify(items) !== saved
  const blank = rooms.some((room) => room.steps.some((step) => step.label.trim() === ''))
  const usesGeneral = propertyId !== null && template === null

  const save = useMutation({
    mutationFn: () =>
      saveChecklist(template?.id ?? null, {
        name: template?.name ?? (propertyName === null ? 'Turnover clean' : `${propertyName} cleaning checklist`),
        property_id: propertyId,
        items,
      }),
    onSuccess: () => {
      setSaved(JSON.stringify(items))
      toast('Checklist saved', { body: 'New cleans use it. Cleans already issued keep theirs until you apply it.' })
      void queryClient.invalidateQueries({ queryKey: ['checklist-templates'] })
    },
  })

  const upcoming = useMutation({
    mutationFn: (templateId: string) => queryClient.fetchQuery(upcomingCountQuery(templateId)),
    onSuccess: (result) => setApplying(result.data.count),
    onError: (error) => toast('Upcoming cleans could not be counted', { tone: 'error', body: error instanceof ApiError ? error.message : undefined }),
  })

  const apply = useMutation({
    mutationFn: (templateId: string) => applyChecklist(templateId),
    onSuccess: (result) => {
      setApplying(null)
      const count = result.data.updated
      toast(count === 0 ? 'No upcoming clean was changed' : `Updated ${count} upcoming ${count === 1 ? 'clean' : 'cleans'}`, {
        body: 'Cleans already started or finished were left as they are.',
      })
      void queryClient.invalidateQueries({ queryKey: ['turnover-schedule'] })
    },
    onError: (error) => toast('The checklist was not applied', { tone: 'error', body: error instanceof ApiError ? error.message : undefined }),
  })

  const saveError = save.error instanceof ApiError ? save.error.message : save.error !== null ? 'The checklist could not be saved.' : null
  const stepCount = items.length

  return (
    <div className="th-editor">
      {usesGeneral && (
        <p className="notice notice--info small">
          {propertyName} uses the general checklist{base === null ? ', and there is none yet' : ''}. What you save here becomes{' '}
          {propertyName}’s own.
        </p>
      )}

      {rooms.length === 0 && starters.length > 0 && (
        <button type="button" className="btn btn--sm th-editor__start" onClick={() => setRooms(starters.map(starterRoom))}>
          <ListChecks size={15} aria-hidden /> Start from all {starters.length} starter rooms
        </button>
      )}

      <ChecklistBuilder rooms={rooms} starters={starters} onChange={setRooms} />

      {saveError !== null && (
        <p className="notice notice--error small" role="alert">
          {saveError}
        </p>
      )}

      <div className="th-editor__actions">
        <button
          type="button"
          className="btn btn--primary"
          disabled={!dirty || stepCount === 0 || blank || save.isPending}
          aria-busy={save.isPending}
          onClick={() => save.mutate()}
        >
          {save.isPending ? 'Saving…' : 'Save checklist'}
        </button>
        <button type="button" className="btn" disabled={template === null || dirty} onClick={() => setDuplicating(true)}>
          <Copy size={15} aria-hidden /> Duplicate to listings
        </button>
        <button
          type="button"
          className="btn"
          disabled={template === null || dirty || upcoming.isPending}
          aria-busy={upcoming.isPending}
          onClick={() => template !== null && upcoming.mutate(template.id)}
        >
          Apply to upcoming turnovers
        </button>
        <span className="small muted th-editor__hint" aria-live="polite">
          {blank
            ? 'Every step needs a few words.'
            : dirty
              ? 'Unsaved changes. Save before copying or applying.'
              : template === null
                ? 'Save to copy or apply it.'
                : `${stepCount} ${stepCount === 1 ? 'step' : 'steps'}, saved.`}
        </span>
      </div>

      {duplicating && template !== null && (
        <DuplicateDialog
          templateId={template.id}
          templateName={template.name}
          properties={properties}
          excludePropertyId={propertyId}
          onClose={() => setDuplicating(false)}
        />
      )}

      {applying !== null && template !== null && (
        <ConfirmDialog
          title="Apply to upcoming turnovers?"
          confirmLabel={applying === 0 ? 'Nothing to update' : `Update ${applying} ${applying === 1 ? 'clean' : 'cleans'}`}
          disabled={applying === 0}
          busy={apply.isPending}
          onConfirm={() => apply.mutate(template.id)}
          onCancel={() => setApplying(null)}
        >
          <p>
            {applying === 0
              ? 'There is no upcoming clean this checklist would change.'
              : `${applying} upcoming ${applying === 1 ? 'clean' : 'cleans'} at ${propertyName ?? 'listings that use the general checklist'} will get this checklist in place of the one ${applying === 1 ? 'it was' : 'they were'} issued with.`}
          </p>
          <p className="small muted">Only cleans nobody has started, with nothing ticked and no photos yet. Work in progress and finished cleans are never touched.</p>
        </ConfirmDialog>
      )}
    </div>
  )
}
