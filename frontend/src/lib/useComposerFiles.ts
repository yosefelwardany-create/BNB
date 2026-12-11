import { useCallback, useEffect, useRef, useState } from 'react'
import { api, ApiError } from '@/api/client'
import type { AttachmentsSupport, MessageAttachment } from '@/api/types'
import {
  attachRule,
  describeTypes,
  formatBytes,
  isPicture,
  typeOf,
  type ComposerMode,
} from '@/lib/attachments'

/** A file in the composer, before the message it goes with is sent. */
export interface PendingFile {
  key: string
  name: string
  size: number
  type: string | null
  /** The picture itself, from the person's own device, for its chip. */
  preview: string | null
  status: 'uploading' | 'ready' | 'failed'
  /** The server's id once uploaded: what the send names. */
  id: string | null
  error: string | null
}

const DEFAULT_MAX_FILES = 5
const DEFAULT_MAX_BYTES = 10 * 1024 * 1024

function previewOf(file: File, type: string | null): string | null {
  if (!isPicture(type) || typeof URL.createObjectURL !== 'function') return null

  try {
    return URL.createObjectURL(file)
  } catch {
    return null
  }
}

function forget(preview: string | null): void {
  if (preview !== null && typeof URL.revokeObjectURL === 'function') URL.revokeObjectURL(preview)
}

/**
 * The files a person attaches in the composer: checked here first (count,
 * size, type, and whether this kind of message can carry files at all), then
 * uploaded to private storage at once, so the send only names them.
 *
 * Files waiting for one conversation are removed when another is opened: an
 * upload belongs to the thread it was made in and cannot be sent elsewhere.
 */
export function useComposerFiles(
  conversationId: string | null,
  support: AttachmentsSupport | undefined,
  mode: ComposerMode,
) {
  const [files, setFiles] = useState<PendingFile[]>([])
  const [problem, setProblem] = useState<string | null>(null)
  // The files as the last event left them, for handlers and the clean-up
  // that run between renders.
  const current = useRef<PendingFile[]>([])
  const counter = useRef(0)

  useEffect(() => {
    current.current = files
  }, [files])

  const rule = attachRule(support, mode)
  const maxFiles = support?.max_files ?? DEFAULT_MAX_FILES
  const maxBytes = support?.max_bytes ?? DEFAULT_MAX_BYTES
  // A reply narrower than a note: the channel, not the platform, is the limit.
  const channelLimited =
    mode === 'reply' && support !== undefined && (support.reply.types ?? []).length < (support.note.types ?? []).length

  // Another conversation: what waited for this one is let go, here and on the server.
  useEffect(() => {
    const id = conversationId

    return () => {
      for (const file of current.current) {
        forget(file.preview)
        if (id !== null && file.id !== null) {
          void api.delete(`conversations/${id}/attachments/${file.id}`).catch(() => undefined)
        }
      }
      current.current = []
      setFiles([])
      setProblem(null)
    }
  }, [conversationId])

  const update = useCallback((key: string, change: Partial<PendingFile>) => {
    setFiles((list) => list.map((file) => (file.key === key ? { ...file, ...change } : file)))
  }, [])

  function refusal(name: string, type: string | null, size: number): string | null {
    if (type === null || !rule.types.includes(type)) {
      return channelLimited
        ? `${name} cannot go to this guest: this conversation's channel carries ${describeTypes(rule.types)} only. Attach it to an internal note instead.`
        : `${name} is not a file that can be attached. Attach photos (JPEG, PNG, GIF, WebP, HEIC), PDFs or office documents.`
    }

    if (size === 0) return `${name} is empty.`
    if (size > maxBytes) return `${name} is ${formatBytes(size)}. Files can be up to ${formatBytes(maxBytes)} each.`

    return null
  }

  function add(picked: File[]) {
    if (picked.length === 0 || conversationId === null) return

    if (!rule.allowed) {
      setProblem(rule.reason ?? 'Files cannot be attached to this message.')
      return
    }

    const room = maxFiles - current.current.length
    const errors: string[] = []
    const accepted: PendingFile[] = []
    const sources: File[] = []

    for (const file of picked) {
      if (accepted.length >= room) {
        errors.push(`A message can carry up to ${maxFiles} files, so ${file.name} was left out.`)
        continue
      }

      const type = typeOf(file)
      const refused = refusal(file.name, type, file.size)

      if (refused !== null) {
        errors.push(refused)
        continue
      }

      counter.current += 1
      accepted.push({
        key: `pending-${counter.current}`,
        name: file.name,
        size: file.size,
        type,
        preview: previewOf(file, type),
        status: 'uploading',
        id: null,
        error: null,
      })
      sources.push(file)
    }

    setProblem(errors.length > 0 ? errors.join(' ') : null)

    if (accepted.length === 0) return

    current.current = [...current.current, ...accepted]
    setFiles((list) => [...list, ...accepted])

    accepted.forEach((pending, index) => {
      const source = sources[index]
      if (source === undefined) return

      const body = new FormData()
      body.append('file', source)

      api
        .post<{ data: MessageAttachment }>(`conversations/${conversationId}/attachments`, body)
        .then((result) => update(pending.key, { status: 'ready', id: result.data.id }))
        .catch((error: unknown) => {
          update(pending.key, {
            status: 'failed',
            error:
              error instanceof ApiError
                ? (error.fieldError('file') ?? error.message)
                : `${pending.name} could not be uploaded. Try again.`,
          })
        })
    })
  }

  function remove(key: string) {
    const file = current.current.find((item) => item.key === key)
    if (file === undefined) return

    forget(file.preview)
    current.current = current.current.filter((item) => item.key !== key)
    setFiles((list) => list.filter((item) => item.key !== key))
    setProblem(null)

    if (file.id !== null && conversationId !== null) {
      void api.delete(`conversations/${conversationId}/attachments/${file.id}`).catch(() => undefined)
    }
  }

  /** After the send: the files went with the message, so nothing is removed on the server. */
  function clear() {
    for (const file of current.current) forget(file.preview)
    current.current = []
    setFiles([])
    setProblem(null)
  }

  const ready = files.filter((file) => file.status === 'ready' && file.id !== null).map((file) => file.id as string)
  const uploading = files.some((file) => file.status === 'uploading')
  const failed = files.some((file) => file.status === 'failed')

  /*
   * Why the files waiting cannot go with this message as it now is: the
   * person attached them to a note and then chose a reply, say. Null when
   * they can.
   */
  let blocked: string | null = null

  if (files.length > 0) {
    if (!rule.allowed) {
      blocked = rule.reason
    } else if (failed) {
      blocked = 'Remove the file that could not be uploaded, or attach it again.'
    } else {
      const misfits = files.filter((file) => file.type === null || !rule.types.includes(file.type))
      if (misfits.length > 0) {
        blocked = `${misfits.map((file) => file.name).join(', ')} cannot go with this message: this conversation's channel carries ${describeTypes(rule.types)} only. Remove ${misfits.length === 1 ? 'it' : 'them'}, or make this an internal note.`
      }
    }
  }

  return {
    files,
    problem,
    rule,
    maxFiles,
    notice: support?.notice ?? null,
    ready,
    uploading,
    blocked,
    add,
    remove,
    clear,
    /** Why the attach button does nothing just now. */
    explain: () =>
      setProblem(
        !rule.allowed
          ? (rule.reason ?? 'Files cannot be attached to this message.')
          : `A message can carry up to ${maxFiles} files. Remove one to attach another.`,
      ),
    dismiss: () => setProblem(null),
  }
}

export type ComposerFiles = ReturnType<typeof useComposerFiles>
