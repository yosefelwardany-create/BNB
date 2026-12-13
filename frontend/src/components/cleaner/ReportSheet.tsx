import { useEffect, useId, useMemo, useState } from 'react'
import { createPortal } from 'react-dom'
import { useMutation } from '@tanstack/react-query'
import { Send, X } from 'lucide-react'
import { ApiError } from '@/api/client'
import { clientKey, sendReport, type MediaLimits, type ReportKind, type ReportResponse, type ReportSeverity } from '@/api/cleaner'
import { Segmented } from '@/components/Segmented'
import { MediaPicker } from '@/components/cleaner/MediaPicker'
import { formatDuration, type PickedMedia } from '@/components/cleaner/media'

const KINDS: { value: ReportKind; label: string }[] = [
  { value: 'issue', label: 'Issue' },
  { value: 'damage', label: 'Damage' },
  { value: 'left_behind', label: 'Left behind' },
]

const SEVERITIES: { value: ReportSeverity; label: string }[] = [
  { value: 'minor', label: 'Minor' },
  { value: 'moderate', label: 'Moderate' },
  { value: 'major', label: 'Major' },
  { value: 'critical', label: 'Critical' },
]

const MAX_MEDIA = 6

/**
 * Report an issue, damage or something a guest left behind, with photos or
 * a video. The coordinator is told in Habitat; nothing reaches the guest. A
 * retry after a lost signal is the same report, never two.
 */
export function ReportSheet({
  turnoverId,
  initialKind,
  limits,
  onClose,
  onDone,
}: {
  turnoverId: string
  initialKind: ReportKind
  limits: MediaLimits
  onClose: () => void
  onDone: (result: ReportResponse) => void
}) {
  const titleId = useId()
  const [kind, setKind] = useState<ReportKind>(initialKind)
  const [severity, setSeverity] = useState<ReportSeverity>('moderate')
  const [summary, setSummary] = useState('')
  const [details, setDetails] = useState('')
  const [media, setMedia] = useState<PickedMedia[]>([])
  // One key for this report, whatever happens to the signal.
  const key = useMemo(() => clientKey(), [])

  const send = useMutation({
    mutationFn: () =>
      sendReport(turnoverId, {
        kind,
        severity: kind === 'left_behind' ? null : severity,
        summary,
        details,
        media: media.map((each) => ({ file: each.file, durationSeconds: each.duration })),
        clientKey: key,
      }),
    onSuccess: onDone,
  })

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape' && !send.isPending) onClose()
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [onClose, send.isPending])

  const error = send.error instanceof ApiError ? send.error : null
  const failed = send.error !== null && !send.isPending
  const placeholder =
    kind === 'left_behind' ? 'What, and where: a blue scarf on the coat hook' : kind === 'damage' ? 'What is damaged: a cracked mirror in the bathroom' : 'What is wrong: the shower drains slowly'

  return createPortal(
    <div className="dialog-backdrop cleaner-sheet__backdrop" role="presentation" onClick={() => !send.isPending && onClose()}>
      <div className="dialog cleaner-report" role="dialog" aria-modal="true" aria-labelledby={titleId} onClick={(event) => event.stopPropagation()}>
        <header className="dialog__header cleaner-sheet__header">
          <h2 id={titleId}>Report</h2>
          <button type="button" className="btn btn--ghost btn--sm" aria-label="Close" onClick={onClose} disabled={send.isPending}>
            <X size={16} aria-hidden />
          </button>
        </header>

        <form
          className="dialog__body cleaner-report__body"
          onSubmit={(event) => {
            event.preventDefault()
            if (summary.trim() !== '') send.mutate()
          }}
        >
          <Segmented label="What to report" value={kind} options={KINDS} onChange={setKind} />

          {kind !== 'left_behind' && (
            <div className="field">
              <label className="field__label" htmlFor={`${titleId}-severity`}>
                How bad
              </label>
              <select id={`${titleId}-severity`} value={severity} onChange={(event) => setSeverity(event.target.value as ReportSeverity)}>
                {SEVERITIES.map((option) => (
                  <option key={option.value} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </select>
            </div>
          )}

          <div className="field">
            <label className="field__label" htmlFor={`${titleId}-summary`}>
              In a line
            </label>
            <input
              id={`${titleId}-summary`}
              value={summary}
              maxLength={280}
              placeholder={placeholder}
              onChange={(event) => setSummary(event.target.value)}
              aria-invalid={error?.fieldError('summary') !== undefined}
            />
            {error?.fieldError('summary') !== undefined && <p className="field__error">{error.fieldError('summary')}</p>}
          </div>

          <div className="field">
            <label className="field__label" htmlFor={`${titleId}-details`}>
              More detail <span className="faint">(optional)</span>
            </label>
            <textarea id={`${titleId}-details`} rows={3} maxLength={2000} value={details} onChange={(event) => setDetails(event.target.value)} />
          </div>

          <div className="field">
            <span className="field__label">Photos or a video ({media.length}/{MAX_MEDIA})</span>
            {media.length > 0 && (
              <ul className="cleaner-report__files small">
                {media.map((each, index) => (
                  <li key={`${each.file.name}-${index}`}>
                    {each.kind === 'video' ? 'Video' : 'Photo'}: {each.file.name}
                    {each.duration !== null && ` · ${formatDuration(each.duration)}`}
                    <button
                      type="button"
                      className="btn btn--ghost btn--sm"
                      aria-label={`Remove ${each.file.name}`}
                      onClick={() => setMedia((current) => current.filter((_, position) => position !== index))}
                    >
                      <X size={14} aria-hidden />
                    </button>
                  </li>
                ))}
              </ul>
            )}
            {media.length < MAX_MEDIA && (
              <MediaPicker
                limits={limits}
                multiple
                disabled={send.isPending}
                onPicked={(picked) => setMedia((current) => [...current, ...picked].slice(0, MAX_MEDIA))}
              />
            )}
          </div>

          {failed && (
            <div className="notice notice--error small" role="alert">
              {error === null ? 'The report did not go through: check the signal. It is kept here; tap Send again.' : error.message}
            </div>
          )}

          <button type="submit" className="btn btn--primary btn--lg cleaner-report__send" disabled={summary.trim() === '' || send.isPending}>
            <Send size={16} aria-hidden /> {send.isPending ? 'Sending…' : failed ? 'Send again' : 'Send report'}
          </button>
        </form>
      </div>
    </div>,
    document.body,
  )
}
