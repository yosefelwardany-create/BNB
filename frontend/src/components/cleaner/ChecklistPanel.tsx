import { useId, useState } from 'react'
import { Check, CircleAlert, X } from 'lucide-react'
import type { ChecklistStatus, CleanerChecklistItem, CleanerMedia, MediaLimits } from '@/api/cleaner'
import { proofMet, proofWords, type PickedMedia } from '@/components/cleaner/media'
import { MediaPicker } from '@/components/cleaner/MediaPicker'
import { MediaTile } from '@/components/cleaner/MediaTile'

export interface ChecklistActions {
  /** Tick, untick or flag one item; saved as it is tapped. */
  set: (item: CleanerChecklistItem, status: ChecklistStatus, note?: string | null) => void
  upload: (item: CleanerChecklistItem, media: PickedMedia) => void
  remove: (media: CleanerMedia) => void
  replace: (media: CleanerMedia, replacement: PickedMedia) => void
}

/**
 * The checklist, room by room. Each tap is saved at once; an item that needs
 * proof takes its photo or video right here, and cannot be ticked without.
 */
export function ChecklistPanel({
  sections,
  statusOf,
  canTick,
  tickReason,
  canAddMedia,
  limits,
  busy,
  refusals,
  actions,
}: {
  sections: { name: string; items: CleanerChecklistItem[] }[]
  statusOf: (item: CleanerChecklistItem) => ChecklistStatus
  canTick: boolean
  /** Why ticking is off, when it is. */
  tickReason: string | null
  canAddMedia: boolean
  limits: MediaLimits
  /** Items with an upload on its way. */
  busy: string[]
  /** What the server (or the proof rule) said no to, by item. */
  refusals: Record<string, string>
  actions: ChecklistActions
}) {
  const items = sections.flatMap((section) => section.items)
  const done = items.filter((item) => statusOf(item) !== 'pending').length

  if (items.length === 0) {
    return <p className="small muted">No checklist on this clean.</p>
  }

  return (
    <div className="cleaner-checklist">
      <p className="cleaner-checklist__count small" aria-live="polite">
        {done}/{items.length} done
      </p>
      {tickReason !== null && <p className="cleaner-note small">{tickReason}</p>}
      {sections.map((section) => (
        <section key={section.name} className="cleaner-room" aria-label={section.name}>
          <h4 className="cleaner-room__name">
            {section.name}{' '}
            <span className="muted small">
              {section.items.filter((item) => statusOf(item) !== 'pending').length}/{section.items.length}
            </span>
          </h4>
          <ul className="cleaner-room__items">
            {section.items.map((item) => (
              <ChecklistRow
                key={item.id}
                item={item}
                status={statusOf(item)}
                canTick={canTick}
                canAddMedia={canAddMedia}
                limits={limits}
                busy={busy.includes(item.id)}
                refusal={refusals[item.id] ?? null}
                actions={actions}
              />
            ))}
          </ul>
        </section>
      ))}
    </div>
  )
}

function ChecklistRow({
  item,
  status,
  canTick,
  canAddMedia,
  limits,
  busy,
  refusal,
  actions,
}: {
  item: CleanerChecklistItem
  status: ChecklistStatus
  canTick: boolean
  canAddMedia: boolean
  limits: MediaLimits
  busy: boolean
  refusal: string | null
  actions: ChecklistActions
}) {
  const noteId = useId()
  const [noting, setNoting] = useState(false)
  const [note, setNote] = useState(item.note ?? '')
  const passed = status === 'passed'
  const failed = status === 'failed'
  const met = proofMet(item)
  const only = item.proof === 'photo' ? 'image' : item.proof === 'video' ? 'video' : undefined

  return (
    <li className={`cleaner-item cleaner-item--${status}`} data-testid="checklist-item">
      <div className="cleaner-item__row">
        <button
          type="button"
          role="checkbox"
          aria-checked={passed}
          className="cleaner-item__tick"
          disabled={!canTick}
          onClick={() => actions.set(item, passed || failed ? 'pending' : 'passed')}
        >
          <span className="cleaner-item__box" aria-hidden>
            {passed && <Check size={16} />}
            {failed && <X size={16} />}
          </span>
          <span className="cleaner-item__label">{item.label}</span>
        </button>
        {canTick && !passed && (
          <button
            type="button"
            className="btn btn--ghost btn--sm cleaner-item__problem"
            aria-expanded={noting}
            aria-controls={noteId}
            onClick={() => setNoting((open) => !open)}
          >
            <CircleAlert size={14} aria-hidden /> Problem
          </button>
        )}
      </div>

      {item.proof !== null && (
        <p className={`cleaner-item__proof small${met ? ' cleaner-item__proof--met' : ''}`}>
          {met ? `Proof added: ${proofWords(item.proof)}` : `Needs ${proofWords(item.proof)} before it can be ticked`}
        </p>
      )}

      {failed && item.note !== null && item.note !== '' && <p className="cleaner-item__note small">Problem: {item.note}</p>}

      {item.media.length > 0 && (
        <ul className="cleaner-media-grid" aria-label={`Photos and videos for ${item.label}`}>
          {item.media.map((media) => (
            <MediaTile
              key={media.id}
              media={media}
              editable={canAddMedia && media.can_delete}
              limits={limits}
              only={only}
              busy={busy}
              onDelete={actions.remove}
              onReplace={actions.replace}
            />
          ))}
        </ul>
      )}

      {item.proof !== null && canAddMedia && !passed && (
        <MediaPicker
          limits={limits}
          only={only}
          name={item.label}
          disabled={busy}
          onPicked={(picked) => picked.forEach((media) => actions.upload(item, media))}
        />
      )}
      {busy && (
        <p className="small muted" role="status">
          Uploading…
        </p>
      )}

      {noting && (
        <div className="cleaner-item__noting" id={noteId}>
          <label className="field__label" htmlFor={`${noteId}-text`}>
            What is wrong with “{item.label}”?
          </label>
          <textarea id={`${noteId}-text`} rows={2} maxLength={1000} value={note} onChange={(event) => setNote(event.target.value)} />
          <button
            type="button"
            className="btn btn--secondary btn--sm"
            disabled={note.trim() === ''}
            onClick={() => {
              actions.set(item, 'failed', note.trim())
              setNoting(false)
            }}
          >
            Save as a problem
          </button>
        </div>
      )}

      {refusal !== null && (
        <p className="cleaner-problems small" role="alert">
          {refusal}
        </p>
      )}
    </li>
  )
}
