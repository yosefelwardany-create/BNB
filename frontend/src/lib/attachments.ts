import { useEffect, useRef, useState } from 'react'
import { api } from '@/api/client'
import type { AttachmentsSupport } from '@/api/types'

/**
 * Photos and files on messages: reading them through the API, and what the
 * composer may attach.
 *
 * A file is only ever read through the conversation's endpoint, with the
 * signed-in person's credentials, never by a link of its own: a guest's
 * passport must not be one copied address away from anybody. So a picture is
 * fetched as a blob and shown from a `blob:` address that lives only in this
 * tab.
 */

/** The type of each extension the composer may attach, as the server serves it. */
const TYPES_BY_EXTENSION: Record<string, string> = {
  jpg: 'image/jpeg',
  jpeg: 'image/jpeg',
  png: 'image/png',
  gif: 'image/gif',
  webp: 'image/webp',
  heic: 'image/heic',
  heif: 'image/heif',
  pdf: 'application/pdf',
  txt: 'text/plain',
  csv: 'text/csv',
  doc: 'application/msword',
  docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  xls: 'application/vnd.ms-excel',
  xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  ppt: 'application/vnd.ms-powerpoint',
  pptx: 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
  odt: 'application/vnd.oasis.opendocument.text',
  ods: 'application/vnd.oasis.opendocument.spreadsheet',
}

/** Drawn as a picture in the composer; anything else is a file chip. */
const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp']

export function extensionOf(name: string): string {
  const dot = name.lastIndexOf('.')

  return dot === -1 ? '' : name.slice(dot + 1).toLowerCase()
}

/** What a picked file is, by what the browser says or else by its name. */
export function typeOf(file: { name: string; type: string }): string | null {
  const byName = TYPES_BY_EXTENSION[extensionOf(file.name)] ?? null

  // Browsers call a .csv "application/vnd.ms-excel" on Windows and say
  // nothing at all for a .heic: the name is the better guide for both.
  if (file.type === '' || file.type === 'application/octet-stream' || byName !== null) return byName

  return file.type.toLowerCase()
}

export function isPicture(type: string | null): boolean {
  return type !== null && IMAGE_TYPES.includes(type)
}

/** "2.4 MB", "340 KB", "812 bytes". */
export function formatBytes(size: number | null | undefined): string {
  if (size === null || size === undefined || Number.isNaN(size)) return ''
  if (size < 1024) return `${size} bytes`
  if (size < 1024 * 1024) return `${Math.round(size / 1024)} KB`

  const megabytes = size / (1024 * 1024)

  return `${megabytes < 10 ? megabytes.toFixed(1) : Math.round(megabytes)} MB`
}

/** "photos (JPEG or PNG) and PDFs", from a list of types, as the server says it. */
export function describeTypes(types: string[]): string {
  const pictures = types.filter((type) => type.startsWith('image/')).map((type) => type.slice(6).toUpperCase())
  const parts: string[] = []

  if (pictures.length > 0) parts.push(`photos (${joined(pictures, 'or')})`)

  if (types.includes('application/pdf')) parts.push('PDFs')
  if (types.some((type) => !type.startsWith('image/') && type !== 'application/pdf')) parts.push('office documents')

  return parts.length === 0 ? 'no files' : joined(parts, 'and')
}

/** "a", "a or b", "a, b or c". */
function joined(items: string[], word: string): string {
  if (items.length <= 1) return items.join('')

  return `${items.slice(0, -1).join(', ')} ${word} ${items.slice(-1).join('')}`
}

/** The picker's `accept` list for these types: the extensions, which every browser honours. */
export function acceptFor(types: string[]): string {
  return Object.entries(TYPES_BY_EXTENSION)
    .filter(([, type]) => types.includes(type))
    .map(([extension]) => `.${extension}`)
    .join(',')
}

/** Where the composer is sending to, for the purpose of what it may carry. */
export type ComposerMode = 'reply' | 'note' | 'elsewhere' | 'scheduling'

/**
 * Whether files can go with this kind of message, and if not, why, in words
 * for the person holding the file.
 */
export function attachRule(
  support: AttachmentsSupport | undefined,
  mode: ComposerMode,
): { allowed: boolean; reason: string | null; types: string[] } {
  if (support === undefined) {
    return { allowed: false, reason: 'Files cannot be attached here yet.', types: [] }
  }

  if (mode === 'elsewhere') {
    return {
      allowed: false,
      reason:
        'A message you send yourself is recorded as words only, so files are not kept with it. Attach them to an internal note instead.',
      types: [],
    }
  }

  if (mode === 'scheduling') {
    return {
      allowed: false,
      reason: 'A scheduled message is words only. Send it now to include files, or attach them to an internal note.',
      types: [],
    }
  }

  const rule = mode === 'note' ? support.note : support.reply

  return { allowed: rule.allowed, reason: rule.reason, types: rule.types ?? [] }
}

/** A path and its query, as the API client takes them. */
function split(href: string): { path: string; query: Record<string, string> } {
  const [path = '', search = ''] = href.split('?')

  return { path, query: Object.fromEntries(new URLSearchParams(search)) }
}

/*
 * Pictures already read in this tab, by address: a thread opened twice, or a
 * thumbnail opened in the lightbox and closed, is not read again. Kept to the
 * most recent few dozen, the rest let go.
 */
const KEEP = 60
const cache = new Map<string, Promise<string>>()

function remember(href: string): Promise<string> {
  const known = cache.get(href)

  if (known !== undefined) {
    // Most recently used last, so the oldest is the one let go.
    cache.delete(href)
    cache.set(href, known)

    return known
  }

  const { path, query } = split(href)
  const reading = api.blob(path, { query, failureMessage: 'This file could not be opened.' }).then((blob) => URL.createObjectURL(blob))

  cache.set(href, reading)
  // A failure is not kept: the next look tries again.
  reading.catch(() => {
    if (cache.get(href) === reading) cache.delete(href)
  })

  while (cache.size > KEEP) {
    const [oldest, url] = cache.entries().next().value as [string, Promise<string>]
    cache.delete(oldest)
    void url.then((address) => URL.revokeObjectURL(address)).catch(() => undefined)
  }

  return reading
}

/** For tests: forget every picture read so far. */
export function forgetAttachmentBlobs(): void {
  cache.clear()
}

export type BlobState =
  | { status: 'idle' }
  | { status: 'loading' }
  | { status: 'ready'; url: string }
  | { status: 'failed'; message: string }

/**
 * A picture's `blob:` address, read once `enabled` (when it scrolls into
 * view, for a thumbnail).
 */
export function useAttachmentBlob(href: string | null, enabled = true): BlobState {
  // The answer, with the address it answers: a different address is loading.
  const [result, setResult] = useState<{ href: string; state: BlobState } | null>(null)

  useEffect(() => {
    if (href === null || !enabled) return

    let current = true

    remember(href).then(
      (url) => {
        if (current) setResult({ href, state: { status: 'ready', url } })
      },
      (error: unknown) => {
        if (current) {
          setResult({
            href,
            state: {
              status: 'failed',
              message: error instanceof Error && error.message !== '' ? error.message : 'This file could not be opened.',
            },
          })
        }
      },
    )

    return () => {
      current = false
    }
  }, [href, enabled])

  if (href === null || !enabled) return { status: 'idle' }
  if (result === null || result.href !== href) return { status: 'loading' }

  return result.state
}

/**
 * Whether an element has come into view (or near it), once. Without an
 * IntersectionObserver (old browsers, tests) everything counts as in view.
 */
export function useInView<T extends Element>(): [React.RefObject<T | null>, boolean] {
  const ref = useRef<T | null>(null)
  const [seen, setSeen] = useState(() => typeof IntersectionObserver === 'undefined')

  useEffect(() => {
    if (seen || ref.current === null || typeof IntersectionObserver === 'undefined') return

    const observer = new IntersectionObserver(
      (entries) => {
        if (entries.some((entry) => entry.isIntersecting)) {
          setSeen(true)
          observer.disconnect()
        }
      },
      { rootMargin: '200px' },
    )

    observer.observe(ref.current)

    return () => observer.disconnect()
  }, [seen])

  return [ref, seen]
}
