import { useId, useState, type ChangeEvent } from 'react'
import { Camera, ImagePlus } from 'lucide-react'
import type { MediaLimits } from '@/api/cleaner'
import { IMAGE_ACCEPT, MEDIA_ACCEPT, prepareMedia, VIDEO_ACCEPT, type MediaKind, type PickedMedia } from '@/components/cleaner/media'

/**
 * Two big buttons: the camera, or the gallery. `only` narrows them to photos
 * or videos where a checklist item asks for one.
 */
export function MediaPicker({
  limits,
  only,
  multiple = false,
  disabled = false,
  disabledReason,
  cameraLabel,
  onPicked,
  name,
}: {
  limits: MediaLimits
  only?: MediaKind
  multiple?: boolean
  disabled?: boolean
  disabledReason?: string
  cameraLabel?: string
  onPicked: (media: PickedMedia[]) => void
  /** For the inputs' accessible names: "Photo for Strip the beds". */
  name?: string
}) {
  const id = useId()
  const [problems, setProblems] = useState<string[]>([])
  const [busy, setBusy] = useState(false)
  const accept = only === 'image' ? IMAGE_ACCEPT : only === 'video' ? VIDEO_ACCEPT : MEDIA_ACCEPT
  const noun = only === 'image' ? 'photo' : only === 'video' ? 'video' : 'photo or video'

  async function choose(event: ChangeEvent<HTMLInputElement>) {
    const files = Array.from(event.target.files ?? [])
    event.target.value = ''
    if (files.length === 0) return

    setBusy(true)
    try {
      const { ready, problems: found } = await prepareMedia(files, limits, only)
      setProblems(found)
      if (ready.length > 0) onPicked(ready)
    } finally {
      setBusy(false)
    }
  }

  const off = disabled || busy

  return (
    <div className="cleaner-picker">
      <div className="cleaner-picker__buttons">
        <label className={`btn btn--secondary cleaner-picker__pick${off ? ' cleaner-picker__pick--off' : ''}`} title={disabled ? disabledReason : undefined}>
          <Camera size={16} aria-hidden />
          <span>{cameraLabel ?? `Take a ${noun}`}</span>
          <input
            className="cleaner-file"
            type="file"
            accept={accept}
            capture="environment"
            multiple={multiple}
            disabled={off}
            aria-label={name !== undefined ? `Take a ${noun} for ${name}` : undefined}
            aria-describedby={problems.length > 0 ? `${id}-problems` : undefined}
            onChange={(event) => void choose(event)}
          />
        </label>
        <label className={`btn btn--ghost cleaner-picker__pick${off ? ' cleaner-picker__pick--off' : ''}`} title={disabled ? disabledReason : undefined}>
          <ImagePlus size={16} aria-hidden />
          <span>Gallery</span>
          <input
            className="cleaner-file"
            type="file"
            accept={accept}
            multiple={multiple}
            disabled={off}
            aria-label={name !== undefined ? `Choose a ${noun} for ${name}` : `Choose a ${noun} from the gallery`}
            aria-describedby={problems.length > 0 ? `${id}-problems` : undefined}
            onChange={(event) => void choose(event)}
          />
        </label>
      </div>
      {busy && (
        <p className="small muted" role="status">
          Preparing…
        </p>
      )}
      {problems.length > 0 && (
        <ul id={`${id}-problems`} className="cleaner-problems small" role="alert">
          {problems.map((problem) => (
            <li key={problem}>{problem}</li>
          ))}
        </ul>
      )}
    </div>
  )
}
