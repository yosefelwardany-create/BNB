import { useState, type ChangeEvent } from 'react'
import { RefreshCw, Trash2 } from 'lucide-react'
import type { CleanerMedia, MediaLimits } from '@/api/cleaner'
import { formatDuration, prepareMedia, useMediaSource, type MediaKind, type PickedMedia } from '@/components/cleaner/media'
import { stageLabel } from '@/components/cleaner/portal'

/**
 * A photo, or a video that loads only its first frame until played. Whoever
 * took it may remove or replace it while the clean is open.
 */
export function MediaTile({
  media,
  editable,
  limits,
  only,
  busy = false,
  onDelete,
  onReplace,
}: {
  media: CleanerMedia
  editable: boolean
  limits: MediaLimits
  only?: MediaKind
  busy?: boolean
  onDelete?: (media: CleanerMedia) => void
  onReplace?: (media: CleanerMedia, replacement: PickedMedia) => void
}) {
  const source = useMediaSource(media.url)
  const poster = useMediaSource(media.poster_url)
  const [problem, setProblem] = useState<string | null>(null)
  const [confirming, setConfirming] = useState(false)
  const label = `${media.type === 'video' ? 'Video' : 'Photo'} · ${stageLabel(media.stage)}`

  async function replace(event: ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0]
    event.target.value = ''
    if (file === undefined || onReplace === undefined) return

    const { ready, problems } = await prepareMedia([file], limits, only)
    setProblem(problems[0] ?? null)
    if (ready[0] !== undefined) onReplace(media, ready[0])
  }

  return (
    <li className="cleaner-media" data-testid="cleaner-media">
      {media.type === 'video' ? (
        <span className="cleaner-media__frame">
          <video
            className="cleaner-media__view"
            src={source ?? undefined}
            poster={poster ?? undefined}
            preload="metadata"
            controls
            playsInline
            aria-label={label}
          />
          {media.duration_seconds !== null && <span className="cleaner-media__length">{formatDuration(media.duration_seconds)}</span>}
        </span>
      ) : (
        <span className="cleaner-media__frame">
          {source === null ? (
            <span className="cleaner-media__view cleaner-media__view--empty" aria-label={label} role="img" />
          ) : (
            <img className="cleaner-media__view" src={source} alt={label} loading="lazy" />
          )}
        </span>
      )}
      <span className="cleaner-media__stage small">{stageLabel(media.stage)}</span>
      {editable && (
        <span className="cleaner-media__tools">
          <label className="cleaner-media__tool" aria-label={`Replace ${label.toLowerCase()}`} title="Replace">
            <RefreshCw size={14} aria-hidden />
            <input
              className="cleaner-file"
              type="file"
              accept={only === 'video' ? 'video/*' : only === 'image' ? 'image/*' : 'image/*,video/*'}
              disabled={busy}
              onChange={(event) => void replace(event)}
            />
          </label>
          <button
            type="button"
            className="cleaner-media__tool"
            aria-label={`Remove ${label.toLowerCase()}`}
            title="Remove"
            disabled={busy}
            onClick={() => setConfirming(true)}
          >
            <Trash2 size={14} aria-hidden />
          </button>
        </span>
      )}
      {editable && confirming && (
        <span className="cleaner-media__confirm notice notice--warning small" role="group" aria-label={`Remove this ${media.type === 'video' ? 'video' : 'photo'}?`}>
          <span>Remove it?</span>
          <button
            type="button"
            className="btn btn--danger btn--sm"
            onClick={() => {
              setConfirming(false)
              onDelete?.(media)
            }}
          >
            Remove
          </button>
          <button type="button" className="btn btn--ghost btn--sm" onClick={() => setConfirming(false)}>
            Keep
          </button>
        </span>
      )}
      {problem !== null && (
        <span className="cleaner-problems small" role="alert">
          {problem}
        </span>
      )}
    </li>
  )
}
