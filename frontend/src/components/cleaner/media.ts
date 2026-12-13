import { useEffect, useState } from 'react'
import { fetchBlob } from '@/api/client'
import { downscalePhoto } from '@/components/turnovers/downscale'
import type { CleanerChecklistItem, MediaLimits, ProofKind } from '@/api/cleaner'

/**
 * Photos and videos from a cleaner's phone, checked before they are sent.
 *
 * The server judges a file by its contents and has the last word; these
 * checks only save a cleaner a long upload that would be refused. The words
 * match the server's.
 */

export const DEFAULT_LIMITS: MediaLimits = { image_max_mb: 12, video_max_mb: 100, video_max_seconds: 600 }

const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif']
const VIDEO_TYPES = ['video/mp4', 'video/quicktime', 'video/webm']
const IMAGE_EXTENSIONS = /\.(jpe?g|png|webp|heic|heif)$/i
const VIDEO_EXTENSIONS = /\.(mp4|m4v|mov|webm)$/i

/** What the file pickers offer. */
export const MEDIA_ACCEPT = 'image/*,video/mp4,video/quicktime,video/webm'
export const IMAGE_ACCEPT = 'image/*'
export const VIDEO_ACCEPT = 'video/mp4,video/quicktime,video/webm'

export type MediaKind = 'image' | 'video'

/** "image", "video", or null for a file the portal does not take. */
export function kindOf(file: File): MediaKind | null {
  const type = file.type.toLowerCase()
  if (IMAGE_TYPES.includes(type) || (type === '' && IMAGE_EXTENSIONS.test(file.name))) return 'image'
  if (VIDEO_TYPES.includes(type) || (type === '' && VIDEO_EXTENSIONS.test(file.name))) return 'video'
  // Some phones label a HEIC photo vaguely; its name still says what it is.
  if (type.startsWith('image/') && IMAGE_EXTENSIONS.test(file.name)) return 'image'
  if (type.startsWith('video/') && VIDEO_EXTENSIONS.test(file.name)) return 'video'
  return null
}

/**
 * Why a file cannot be sent, or null when it can. `duration` is the video's
 * length in seconds where the browser could read it.
 */
export function mediaProblem(
  file: File,
  limits: MediaLimits = DEFAULT_LIMITS,
  options: { duration?: number | null; only?: MediaKind } = {},
): string | null {
  const kind = kindOf(file)

  if (kind === null) return 'Only photos (JPEG, PNG, WebP, HEIC) and videos (MP4, MOV, WebM) can be added.'
  if (options.only === 'image' && kind !== 'image') return 'Choose a photo here, not a video.'
  if (options.only === 'video' && kind !== 'video') return 'Choose a video here, not a photo.'

  if (kind === 'image' && file.size > limits.image_max_mb * 1024 * 1024) {
    return `A photo can be at most ${limits.image_max_mb} MB.`
  }

  if (kind === 'video' && file.size > limits.video_max_mb * 1024 * 1024) {
    return `A video can be at most ${limits.video_max_mb} MB. Record a shorter clip, or in 1080p rather than 4K.`
  }

  if (kind === 'video' && options.duration != null && options.duration > limits.video_max_seconds) {
    return `A video can be at most ${Math.round(limits.video_max_seconds / 60)} minutes long.`
  }

  return null
}

/** Whether a file is what a checklist item's proof asks for. */
export function meetsProof(proof: ProofKind | null, kind: MediaKind): boolean {
  if (proof === 'photo') return kind === 'image'
  if (proof === 'video') return kind === 'video'
  return true
}

/** Whether an item has the proof it asks for, from the media on it now. */
export function proofMet(item: Pick<CleanerChecklistItem, 'proof' | 'media'>): boolean {
  if (item.proof === null) return true
  return item.media.some((media) => meetsProof(item.proof, media.type))
}

/** "a photo", "a video", "a photo or video". */
export function proofWords(proof: ProofKind | null): string {
  if (proof === 'video') return 'a video'
  if (proof === 'photo') return 'a photo'
  return 'a photo or video'
}

/** "0:42", "10:00". */
export function formatDuration(seconds: number | null | undefined): string {
  if (seconds == null || !Number.isFinite(seconds)) return ''
  const whole = Math.max(0, Math.round(seconds))
  return `${Math.floor(whole / 60)}:${String(whole % 60).padStart(2, '0')}`
}

export interface VideoFacts {
  duration: number | null
  poster: File | null
}

/**
 * A video's length and a still from it, read in the browser. Either may be
 * null (an older browser, a codec it cannot decode): the video is still sent,
 * and the server still caps its length when one is given.
 */
export function readVideo(file: File, timeoutMs = 4000): Promise<VideoFacts> {
  if (typeof document === 'undefined' || typeof URL.createObjectURL !== 'function') {
    return Promise.resolve({ duration: null, poster: null })
  }

  return new Promise((resolve) => {
    let url: string | null = null
    let settled = false
    const video = document.createElement('video')

    const finish = (facts: VideoFacts) => {
      if (settled) return
      settled = true
      window.clearTimeout(timer)
      video.removeAttribute('src')
      if (url !== null) URL.revokeObjectURL(url)
      resolve(facts)
    }

    const timer = window.setTimeout(() => finish({ duration: readDuration(video), poster: null }), timeoutMs)

    try {
      url = URL.createObjectURL(file)
    } catch {
      finish({ duration: null, poster: null })
      return
    }

    video.preload = 'metadata'
    video.muted = true
    video.playsInline = true
    video.onerror = () => finish({ duration: null, poster: null })
    video.onloadedmetadata = () => {
      const duration = readDuration(video)
      // A frame a little way in, rather than a black first one.
      try {
        video.currentTime = Math.min(1, (duration ?? 0) / 2)
      } catch {
        finish({ duration, poster: null })
      }
    }
    video.onseeked = () => {
      const duration = readDuration(video)
      void stillOf(video, file.name).then((poster) => finish({ duration, poster }))
    }
    video.src = url
  })
}

function readDuration(video: HTMLVideoElement): number | null {
  return Number.isFinite(video.duration) && video.duration > 0 ? video.duration : null
}

async function stillOf(video: HTMLVideoElement, name: string): Promise<File | null> {
  try {
    const scale = Math.min(1, 960 / Math.max(video.videoWidth || 1, video.videoHeight || 1))
    const canvas = document.createElement('canvas')
    canvas.width = Math.max(1, Math.round((video.videoWidth || 1) * scale))
    canvas.height = Math.max(1, Math.round((video.videoHeight || 1) * scale))
    const context = canvas.getContext('2d')
    if (context === null) return null
    context.drawImage(video, 0, 0, canvas.width, canvas.height)
    const blob = await new Promise<Blob | null>((done) => canvas.toBlob(done, 'image/jpeg', 0.8))
    if (blob === null) return null
    return new File([blob], `${name.replace(/\.[^.]+$/, '') || 'video'}-poster.jpg`, { type: 'image/jpeg' })
  } catch {
    return null
  }
}

/**
 * Where to read a stored photo or video from. A signed link is used as it
 * is (a video streams from it in ranges); the authorised API route needs this
 * session's credentials, so it is read into a blob.
 */
export function useMediaSource(url: string | null | undefined): string | null {
  const viaApi = url != null && /\/api\/v1\//.test(url)
  const [blob, setBlob] = useState<{ url: string; source: string } | null>(null)

  useEffect(() => {
    if (!viaApi || url == null) return
    const controller = new AbortController()
    let made: string | null = null
    const parsed = new URL(url, window.location.origin)
    const path = parsed.pathname.replace(/^.*\/api\/v1\//, '')

    fetchBlob(path, { signal: controller.signal, query: Object.fromEntries(parsed.searchParams) })
      .then((data) => {
        if (typeof URL.createObjectURL !== 'function') return
        made = URL.createObjectURL(data)
        setBlob({ url: made, source: url })
      })
      .catch(() => undefined)

    return () => {
      controller.abort()
      if (made !== null && typeof URL.revokeObjectURL === 'function') URL.revokeObjectURL(made)
    }
  }, [url, viaApi])

  if (url == null) return null
  if (!viaApi) return url
  return blob !== null && blob.source === url ? blob.url : null
}

export interface PickedMedia {
  file: File
  kind: MediaKind
  duration: number | null
  poster: File | null
}

/**
 * Files from the camera or the gallery, checked and made ready to send: a
 * photo made small for a weak signal, a video's length and a still read.
 * What cannot be sent is named with the reason, and left out.
 */
export async function prepareMedia(
  files: File[],
  limits: MediaLimits,
  only?: MediaKind,
): Promise<{ ready: PickedMedia[]; problems: string[] }> {
  const ready: PickedMedia[] = []
  const problems: string[] = []

  for (const file of files) {
    const kind = kindOf(file)
    const facts = kind === 'video' ? await readVideo(file) : { duration: null, poster: null }
    const problem = mediaProblem(file, limits, { duration: facts.duration, only })

    if (problem !== null || kind === null) {
      problems.push(files.length > 1 ? `${file.name}: ${problem}` : (problem ?? ''))
      continue
    }

    ready.push({ file: kind === 'image' ? await downscalePhoto(file) : file, kind, duration: facts.duration, poster: facts.poster })
  }

  return { ready, problems }
}
