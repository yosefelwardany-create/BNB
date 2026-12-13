import { useEffect, useId, useRef, useState, type ChangeEvent } from 'react'
import { createPortal } from 'react-dom'
import { useMutation } from '@tanstack/react-query'
import { Camera, CircleCheck, ImagePlus, RotateCcw, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import type { MediaLimits } from '@/api/cleaner'
import {
  markUnitReady,
  type DraftPhoto,
  type MarkReadyResponse,
  type ReadyDraft,
  type Turnover,
  type TurnoverTask,
} from '@/api/turnovers'
import { DEFAULT_LIMITS, kindOf, MEDIA_ACCEPT, mediaProblem, readVideo } from '@/components/cleaner/media'
import { downscalePhoto } from '@/components/turnovers/downscale'
import { forgetPreview, previewOf, type DraftUpdate } from '@/components/turnovers/draft'

/** Where the clean is, as the sheet's heading names it. */
type ReadyPlace = { property: Pick<Turnover['property'], 'name'>; unit: { name: string } | null }

/** What the sheet needs of the clean. */
type ReadyTask = Pick<TurnoverTask, 'id' | 'reference' | 'checklist' | 'checklist_items'>

/**
 * "Mark unit ready": photos first, then confirm.
 *
 * At least one photo of the finished unit, always; a note for the team if
 * there is something to say. A checklist the clean still has open is shown
 * here and ticked here, so finishing it does not mean another screen.
 *
 * The draft (photos, note, ticks) belongs to the page, not to this sheet: a
 * failed upload on a basement's signal leaves every photo where it was, and
 * so does closing the sheet and coming back. Retry sends the same photos
 * again, and the server answers a repeat with what it already recorded.
 *
 * Nothing here reaches the guest. Staff are told in Habitat.
 *
 * The cleaner portal (round 9) opens the same sheet with `allowVideo`: a
 * walkthrough video counts as proof, photos and videos already taken during
 * the clean count too (`proofOnFile`), and `submit` sends them its own way.
 */
export function MarkReadySheet<R extends { already_ready: boolean } = MarkReadyResponse>({
  turnover,
  task,
  draft,
  onDraftChange,
  photosNotice,
  onClose,
  onDone,
  allowVideo = false,
  limits = DEFAULT_LIMITS,
  proofOnFile = 0,
  submit: send,
}: {
  turnover: ReadyPlace
  task: ReadyTask
  draft: ReadyDraft
  onDraftChange: DraftUpdate
  photosNotice: string | null
  onClose: () => void
  onDone: (result: R) => void
  /** Videos as well as photos (the cleaner portal). */
  allowVideo?: boolean
  limits?: MediaLimits
  /** Photos and videos of the finished unit already on the clean. */
  proofOnFile?: number
  /** How the draft is sent; round 8's ready endpoint when absent. */
  submit?: (draft: ReadyDraft) => Promise<R>
}) {
  const titleId = useId()
  const [preparing, setPreparing] = useState(0)
  const [refused, setRefused] = useState<string[]>([])
  const takeInput = useRef<HTMLInputElement>(null)

  const submit = useMutation({
    mutationFn: () => (send !== undefined ? send(draft) : (markUnitReady(task.id, draft) as unknown as Promise<R>)),
    onSuccess: onDone,
  })

  useEffect(() => {
    takeInput.current?.focus()
  }, [])

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape' && !submit.isPending) onClose()
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [onClose, submit.isPending])

  async function addPhotos(event: ChangeEvent<HTMLInputElement>) {
    const files = Array.from(event.target.files ?? [])
    event.target.value = ''
    if (files.length === 0) return

    setPreparing((count) => count + files.length)
    try {
      if (!allowVideo) {
        const small = await Promise.all(files.map((file) => downscalePhoto(file)))
        const chosen = small.map((file) => ({ file, preview: previewOf(file) }))
        onDraftChange((current) => ({ ...current, photos: [...current.photos, ...chosen] }))
        return
      }

      const problems: string[] = []
      const chosen: DraftPhoto[] = []

      for (const file of files) {
        const kind = kindOf(file)
        const facts = kind === 'video' ? await readVideo(file) : { duration: null, poster: null }
        const problem = mediaProblem(file, limits, { duration: facts.duration })

        if (problem !== null) {
          problems.push(`${file.name}: ${problem}`)
          continue
        }

        const ready = kind === 'image' ? await downscalePhoto(file) : file
        chosen.push({ file: ready, preview: previewOf(ready), kind: kind ?? 'image', duration: facts.duration, poster: facts.poster })
      }

      setRefused(problems)
      if (chosen.length > 0) onDraftChange((current) => ({ ...current, photos: [...current.photos, ...chosen] }))
    } finally {
      setPreparing((count) => count - files.length)
    }
  }

  async function addItemPhoto(itemId: string, event: ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0]
    event.target.value = ''
    if (file === undefined) return

    setPreparing((count) => count + 1)
    try {
      const small = await downscalePhoto(file)
      onDraftChange((current) => ({
        ...current,
        itemPhotos: { ...current.itemPhotos, [itemId]: small },
        ticked: current.ticked.includes(itemId) ? current.ticked : [...current.ticked, itemId],
      }))
    } finally {
      setPreparing((count) => count - 1)
    }
  }

  function toggle(itemId: string, checked: boolean) {
    onDraftChange((current) => ({
      ...current,
      ticked: checked ? [...current.ticked.filter((id) => id !== itemId), itemId] : current.ticked.filter((id) => id !== itemId),
    }))
  }

  function removePhoto(index: number) {
    const photo = draft.photos[index]
    if (photo !== undefined) forgetPreview(photo)
    onDraftChange((current) => ({ ...current, photos: current.photos.filter((_, position) => position !== index) }))
  }

  const open = task.checklist_items.filter((item) => item.status === 'pending')
  const unticked = open.filter(
    (item) => !draft.ticked.includes(item.id) || (item.requires_photo && draft.itemPhotos[item.id] === undefined),
  )

  const noun = allowVideo ? 'photo or video' : 'photo'
  const why =
    draft.photos.length === 0 && proofOnFile === 0
      ? `Add at least one ${noun} of the finished unit to confirm.`
      : unticked.length > 0
        ? `Tick every checklist item to confirm (${unticked.length} left).`
        : preparing > 0
          ? 'Preparing the photos…'
          : null

  const failed = submit.error !== null && !submit.isPending
  const place = turnover.unit === null ? turnover.property.name : `${turnover.property.name} · ${turnover.unit.name}`
  const count = draft.photos.length

  return createPortal(
    <div className="dialog-backdrop ready-sheet__backdrop" role="presentation" onClick={() => !submit.isPending && onClose()}>
      <div
        className="dialog ready-sheet"
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        onClick={(event) => event.stopPropagation()}
      >
        <header className="dialog__header ready-sheet__header">
          <div className="ready-sheet__heading">
            <h2 id={titleId}>Mark unit ready</h2>
            <p className="small muted">
              {place} · {task.reference}
            </p>
          </div>
          <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close" disabled={submit.isPending}>
            <X size={16} aria-hidden />
          </button>
        </header>

        <div className="dialog__body ready-sheet__body">
          <section className="ready-sheet__section" aria-label="Photos">
            <p className="ready-sheet__lede">
              At least one {noun} of the finished unit. The team sees them on the task.
              {proofOnFile > 0 &&
                ` ${proofOnFile} already taken during the clean ${proofOnFile === 1 ? 'counts' : 'count'}: add more, or confirm.`}
            </p>

            <div className="ready-sheet__pickers">
              <label className="btn btn--secondary ready-sheet__pick">
                <Camera size={16} aria-hidden />
                <span>{allowVideo ? 'Take a photo or video' : 'Take photos'}</span>
                <input
                  ref={takeInput}
                  className="ready-sheet__file"
                  type="file"
                  accept={allowVideo ? MEDIA_ACCEPT : 'image/*'}
                  capture="environment"
                  multiple
                  onChange={(event) => void addPhotos(event)}
                  disabled={submit.isPending}
                />
              </label>
              <label className="btn btn--ghost ready-sheet__pick">
                <ImagePlus size={16} aria-hidden />
                <span>Choose from library</span>
                <input
                  className="ready-sheet__file"
                  type="file"
                  accept={allowVideo ? MEDIA_ACCEPT : 'image/*'}
                  multiple
                  onChange={(event) => void addPhotos(event)}
                  disabled={submit.isPending}
                />
              </label>
            </div>

            {count > 0 && (
              <ul className="ready-sheet__previews" aria-label={`${count} ${allowVideo ? 'file' : 'photo'}${count === 1 ? '' : 's'} chosen`}>
                {draft.photos.map((photo, index) => (
                  <li key={photo.preview ?? `${photo.file.name}-${index}`} className="ready-sheet__preview">
                    {photo.preview === null ? (
                      <span className="ready-sheet__thumb ready-sheet__thumb--name">{photo.file.name}</span>
                    ) : photo.kind === 'video' ? (
                      <video
                        className="ready-sheet__thumb"
                        src={photo.preview}
                        preload="metadata"
                        muted
                        playsInline
                        aria-label={`Video ${index + 1}`}
                      />
                    ) : (
                      <img className="ready-sheet__thumb" src={photo.preview} alt={`Photo ${index + 1}`} />
                    )}
                    <button
                      type="button"
                      className="ready-sheet__remove"
                      aria-label={`Remove ${photo.kind === 'video' ? 'video' : 'photo'} ${index + 1}`}
                      onClick={() => removePhoto(index)}
                      disabled={submit.isPending}
                    >
                      <X size={14} aria-hidden />
                    </button>
                  </li>
                ))}
              </ul>
            )}
            {preparing > 0 && (
              <p className="small muted" role="status">
                Preparing {preparing} {allowVideo ? 'file' : 'photo'}{preparing === 1 ? '' : 's'}…
              </p>
            )}
            {refused.length > 0 && (
              <ul className="notice notice--error small ready-sheet__blockers" role="alert">
                {refused.map((problem) => (
                  <li key={problem}>{problem}</li>
                ))}
              </ul>
            )}
          </section>

          {open.length > 0 && (
            <fieldset className="ready-sheet__section ready-sheet__checklist">
              <legend>
                Checklist · {task.checklist.done + open.length - unticked.length}/{task.checklist.total}
              </legend>
              {open.map((item) =>
                item.requires_photo ? (
                  <div key={item.id} className="ready-sheet__item">
                    <span className="ready-sheet__item-label">
                      {draft.itemPhotos[item.id] !== undefined && (
                        <CircleCheck size={16} aria-hidden className="ready-sheet__tick" />
                      )}
                      {item.label}
                      <span className="small muted"> · needs its own photo</span>
                    </span>
                    <label className="btn btn--ghost btn--sm ready-sheet__pick">
                      <Camera size={14} aria-hidden />
                      <span>{draft.itemPhotos[item.id] === undefined ? 'Add photo' : 'Replace photo'}</span>
                      <input
                        className="ready-sheet__file"
                        type="file"
                        accept="image/*"
                        capture="environment"
                        aria-label={`Photo for ${item.label}`}
                        onChange={(event) => void addItemPhoto(item.id, event)}
                        disabled={submit.isPending}
                      />
                    </label>
                  </div>
                ) : (
                  <label key={item.id} className="ready-sheet__item ready-sheet__item--check">
                    <input
                      type="checkbox"
                      checked={draft.ticked.includes(item.id)}
                      onChange={(event) => toggle(item.id, event.target.checked)}
                      disabled={submit.isPending}
                    />
                    <span className="ready-sheet__item-label">{item.label}</span>
                  </label>
                ),
              )}
            </fieldset>
          )}

          <div className="field ready-sheet__section">
            <label className="field__label" htmlFor={`${titleId}-note`}>
              Note for the team <span className="faint">(optional)</span>
            </label>
            <textarea
              id={`${titleId}-note`}
              rows={3}
              maxLength={1000}
              value={draft.note}
              placeholder="Anything they should know: a broken glass, a spare key, low on towels…"
              onChange={(event) => {
                const note = event.target.value
                onDraftChange((current) => ({ ...current, note }))
              }}
              disabled={submit.isPending}
            />
          </div>

          {photosNotice !== null && <p className="notice notice--warning small">{photosNotice}</p>}

          {failed && <Failure error={submit.error} />}
        </div>

        <footer className="ready-sheet__footer">
          {why !== null && <p className="small muted ready-sheet__why">{why}</p>}
          <button
            type="button"
            className="btn btn--primary btn--lg ready-sheet__confirm"
            disabled={why !== null || submit.isPending}
            onClick={() => submit.mutate()}
          >
            {submit.isPending ? (
              'Uploading…'
            ) : failed ? (
              <>
                <RotateCcw size={16} aria-hidden /> Retry
              </>
            ) : (
              <>
                <CircleCheck size={16} aria-hidden /> Confirm: unit ready
              </>
            )}
          </button>
        </footer>
      </div>
    </div>,
    document.body,
  )
}

/** What went wrong, and that the photos are still here. */
function Failure({ error }: { error: Error | null }) {
  const api = error instanceof ApiError ? error : null
  const raw = (api?.payload as { blockers?: unknown } | null)?.blockers
  const blockers = Array.isArray(raw) ? raw.filter((item): item is string => typeof item === 'string') : []

  const message =
    api === null
      ? 'The upload did not go through: check the signal.'
      : api.status === 413
        ? 'The photos are too large to send together. Remove one or two and try again.'
        : api.message

  return (
    <div className="notice notice--error small" role="alert">
      <p className="ready-sheet__error">{message}</p>
      {blockers.length > 0 && (
        <ul className="ready-sheet__blockers">
          {blockers.map((blocker) => (
            <li key={blocker}>{blocker}</li>
          ))}
        </ul>
      )}
      <p className="ready-sheet__error">Your photos and note are kept here. Tap Retry when you are ready.</p>
    </div>
  )
}
