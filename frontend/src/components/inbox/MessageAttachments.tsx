import { useEffect, useRef, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { createPortal } from 'react-dom'
import {
  ChevronLeft,
  ChevronRight,
  Download,
  File,
  FileImage,
  FileSpreadsheet,
  FileText,
  ImageOff,
  Presentation,
  X,
} from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { MessageAttachment } from '@/api/types'
import { AttachmentInsight } from '@/components/inbox/AttachmentInsight'
import { extensionOf, formatBytes, useAttachmentBlob, useInView } from '@/lib/attachments'
import { toast } from '@/lib/toast'

/**
 * The photos and files on one message: photos as thumbnails that open a
 * lightbox, everything else as a chip with its name, size and a download.
 *
 * Never the channel's link, and never a link of its own: each is read
 * through the conversation's endpoint with the signed-in person's
 * credentials.
 */
export function MessageAttachments({ attachments }: { attachments: MessageAttachment[] }) {
  const [open, setOpen] = useState<number | null>(null)
  const opener = useRef<HTMLElement | null>(null)
  // What a file whose link said nothing turned out to be, once read.
  const [resolved, setResolved] = useState<Record<string, MessageAttachment>>({})

  if (attachments.length === 0) return null

  const items = attachments.map((item) => resolved[item.id] ?? item)
  const pictures = items.filter((item) => item.kind === 'image')

  function show(item: MessageAttachment, from: HTMLElement) {
    opener.current = from
    setOpen(pictures.findIndex((picture) => picture.id === item.id))
  }

  return (
    <div className="attachments">
      {pictures.length > 0 && (
        <div className="attachments__pictures">
          {pictures.map((item) => (
            <Thumbnail key={item.id} item={item} onOpen={(from) => show(item, from)} />
          ))}
        </div>
      )}

      {items.some((item) => item.kind !== 'image') && (
        <ul className="attachments__files">
          {items
            .filter((item) => item.kind !== 'image')
            .map((item) =>
              item.kind === 'unknown' ? (
                <Unresolved
                  key={item.id}
                  item={item}
                  onResolved={(found) =>
                    setResolved((known) => (known[item.id] === found ? known : { ...known, [item.id]: found }))
                  }
                />
              ) : (
                <li key={item.id}>
                  <FileChip item={item} />
                  <AttachmentInsight item={item} />
                </li>
              ),
            )}
        </ul>
      )}

      {open !== null && pictures[open] !== undefined && (
        <Lightbox
          pictures={pictures}
          index={open}
          onMove={setOpen}
          onClose={() => {
            setOpen(null)
            // Back where the person was, for the keyboard and the screen reader.
            opener.current?.focus()
          }}
        />
      )}
    </div>
  )
}

/** A photo, small, read once it scrolls into view. */
function Thumbnail({ item, onOpen }: { item: MessageAttachment; onOpen: (from: HTMLElement) => void }) {
  const [ref, inView] = useInView<HTMLButtonElement>()
  const picture = useAttachmentBlob(item.thumbnail_href ?? item.href, inView)

  if (picture.status === 'failed') {
    return (
      <div className="attachment-thumb__wrap">
        <div className="attachment-thumb attachment-thumb--failed" role="img" aria-label={`${item.name}: ${picture.message}`}>
          <ImageOff size={18} aria-hidden />
          <span className="small">{picture.message}</span>
          <Failure item={item} />
        </div>
        <AttachmentInsight item={item} />
      </div>
    )
  }

  return (
    <div className="attachment-thumb__wrap">
      <button
        ref={ref}
        type="button"
        className="attachment-thumb"
        aria-label={`Open ${item.name}`}
        onClick={(event) => onOpen(event.currentTarget)}
      >
        {picture.status === 'ready' ? (
          <img src={picture.url} alt={item.name} loading="lazy" decoding="async" />
        ) : (
          <span className="attachment-thumb__placeholder" aria-hidden />
        )}
      </button>
      <Failure item={item} />
      <AttachmentInsight item={item} />
    </div>
  )
}

/** A file to download: its kind as an icon, its name and size. */
function FileChip({ item }: { item: MessageAttachment }) {
  const [busy, setBusy] = useState(false)
  const size = formatBytes(item.size)

  async function save() {
    setBusy(true)
    try {
      await api.download(item.href, item.name, { query: { download: 1 }, failureMessage: `${item.name} could not be downloaded.` })
    } catch (error) {
      toast(error instanceof ApiError ? error.message : `${item.name} could not be downloaded.`)
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      <button
        type="button"
        className="attachment-chip"
        onClick={() => void save()}
        disabled={busy}
        aria-label={`Download ${item.name}${size !== '' ? `, ${size}` : ''}`}
      >
        {fileIcon(item)}
        <span className="attachment-chip__text">
          <span className="attachment-chip__name">{item.name}</span>
          {size !== '' && <span className="attachment-chip__size">{size}</span>}
        </span>
        <Download size={15} aria-hidden className="attachment-chip__action" />
      </button>
      <Failure item={item} />
    </>
  )
}

/**
 * A channel's file whose link said nothing about what it is: read once it
 * scrolls into view, then shown as the photo or file it turned out to be.
 */
function Unresolved({ item, onResolved }: { item: MessageAttachment; onResolved: (found: MessageAttachment) => void }) {
  const [ref, inView] = useInView<HTMLLIElement>()
  const details = useQuery({
    queryKey: ['attachment-details', item.href],
    queryFn: () => api.get<{ data: MessageAttachment }>(`${item.href}/details`),
    enabled: inView,
    staleTime: Infinity,
    retry: false,
  })

  const found = details.data?.data

  useEffect(() => {
    if (found !== undefined && found.kind !== 'unknown') onResolved(found)
  }, [found, onResolved])

  return (
    <li ref={ref}>
      {details.isError ? (
        <div className="attachment-chip attachment-chip--failed" role="note">
          <ImageOff size={18} aria-hidden className="attachment-chip__icon" />
          <span className="attachment-chip__text">
            <span className="attachment-chip__name">{item.name}</span>
            <span className="attachment-chip__size">
              {details.error instanceof ApiError ? details.error.message : 'This file could not be opened.'}
            </span>
          </span>
        </div>
      ) : found !== undefined && found.kind === 'unknown' ? (
        <FileChip item={found} />
      ) : (
        <div className="attachment-chip attachment-chip--loading" aria-busy="true">
          <File size={18} aria-hidden className="attachment-chip__icon" />
          <span className="attachment-chip__text">
            <span className="attachment-chip__name">{item.name}</span>
            <span className="attachment-chip__size">Opening…</span>
          </span>
        </div>
      )}
    </li>
  )
}

/** A file sent from here that the channel did not pass on, and why. */
function Failure({ item }: { item: MessageAttachment }) {
  if (item.failure_reason === null) return null

  return <div className="attachment-failure small">{item.failure_reason}</div>
}

/** The file's kind, as an icon: a picture, a document, a spreadsheet, slides. */
function fileIcon(item: MessageAttachment) {
  const type = item.mime_type ?? ''
  const extension = extensionOf(item.name)
  const props = { size: 18, 'aria-hidden': true, className: 'attachment-chip__icon' } as const

  if (type.startsWith('image/')) return <FileImage {...props} />
  if (type === 'application/pdf' || ['doc', 'docx', 'odt', 'txt'].includes(extension)) return <FileText {...props} />
  if (['xls', 'xlsx', 'ods', 'csv'].includes(extension) || type.includes('spreadsheet')) return <FileSpreadsheet {...props} />
  if (['ppt', 'pptx'].includes(extension) || type.includes('presentation')) return <Presentation {...props} />

  return <File {...props} />
}

/**
 * The photos of one message, one at a time, over everything.
 *
 * Esc closes, the arrow keys move, a swipe moves on a phone, and Tab stays
 * inside until it closes; the thumbnail that opened it has the focus back.
 */
export function Lightbox({
  pictures,
  index,
  onMove,
  onClose,
}: {
  pictures: MessageAttachment[]
  index: number
  onMove: (index: number) => void
  onClose: () => void
}) {
  const dialog = useRef<HTMLDivElement>(null)
  const closeButton = useRef<HTMLButtonElement>(null)
  const touch = useRef<number | null>(null)
  const item = pictures[index]
  const picture = useAttachmentBlob(item?.href ?? null)
  const many = pictures.length > 1

  function step(by: number) {
    if (!many) return
    onMove((index + by + pictures.length) % pictures.length)
  }

  useEffect(() => {
    closeButton.current?.focus()

    // The page behind does not scroll while a photo is open.
    const overflow = document.body.style.overflow
    document.body.style.overflow = 'hidden'

    return () => {
      document.body.style.overflow = overflow
    }
  }, [])

  if (item === undefined) return null

  function onKeyDown(event: React.KeyboardEvent<HTMLDivElement>) {
    if (event.key === 'Escape') {
      event.preventDefault()
      event.stopPropagation()
      onClose()
    } else if (event.key === 'ArrowRight') {
      event.preventDefault()
      step(1)
    } else if (event.key === 'ArrowLeft') {
      event.preventDefault()
      step(-1)
    } else if (event.key === 'Tab' && dialog.current !== null) {
      const focusable = Array.from(
        dialog.current.querySelectorAll<HTMLElement>('button:not([disabled]), [href], [tabindex]:not([tabindex="-1"])'),
      )

      const first = focusable[0]
      const last = focusable[focusable.length - 1]

      if (first === undefined || last === undefined) return

      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault()
        last.focus()
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault()
        first.focus()
      }
    }
  }

  const shown = item

  async function save() {
    try {
      await api.download(shown.href, shown.name, { query: { download: 1 }, failureMessage: `${shown.name} could not be downloaded.` })
    } catch (error) {
      toast(error instanceof ApiError ? error.message : `${shown.name} could not be downloaded.`)
    }
  }

  return createPortal(
    <div className="lightbox" role="presentation" onClick={onClose}>
      <div
        ref={dialog}
        className="lightbox__dialog"
        role="dialog"
        aria-modal="true"
        aria-label={many ? `${item.name}, photo ${index + 1} of ${pictures.length}` : item.name}
        onKeyDown={onKeyDown}
        onClick={(event) => event.stopPropagation()}
        onTouchStart={(event) => {
          touch.current = event.touches[0]?.clientX ?? null
        }}
        onTouchEnd={(event) => {
          const start = touch.current
          const end = event.changedTouches[0]?.clientX
          touch.current = null
          if (start === null || end === undefined || Math.abs(end - start) < 50) return
          step(end < start ? 1 : -1)
        }}
      >
        <header className="lightbox__bar">
          <div className="lightbox__title">
            <span className="lightbox__name">{item.name}</span>
            {many && (
              <span className="lightbox__count">
                {index + 1} of {pictures.length}
              </span>
            )}
          </div>
          <div className="lightbox__actions">
            <button type="button" className="lightbox__button" onClick={() => void save()} aria-label={`Download ${item.name}`}>
              <Download size={18} aria-hidden />
            </button>
            <button ref={closeButton} type="button" className="lightbox__button" onClick={onClose} aria-label="Close">
              <X size={20} aria-hidden />
            </button>
          </div>
        </header>

        <div className="lightbox__stage" onClick={onClose}>
          {picture.status === 'ready' ? (
            <img
              className="lightbox__image"
              src={picture.url}
              alt={item.name}
              onClick={(event) => event.stopPropagation()}
            />
          ) : picture.status === 'failed' ? (
            <div className="lightbox__message" role="alert">
              <ImageOff size={28} aria-hidden />
              <span>{picture.message}</span>
            </div>
          ) : (
            <div className="lightbox__message" aria-busy="true">
              <span className="lightbox__spinner" aria-hidden />
              <span>Opening…</span>
            </div>
          )}
        </div>

        {many && (
          <>
            <button
              type="button"
              className="lightbox__nav lightbox__nav--prev"
              onClick={() => step(-1)}
              aria-label="Previous photo"
            >
              <ChevronLeft size={24} aria-hidden />
            </button>
            <button
              type="button"
              className="lightbox__nav lightbox__nav--next"
              onClick={() => step(1)}
              aria-label="Next photo"
            >
              <ChevronRight size={24} aria-hidden />
            </button>
          </>
        )}
      </div>
    </div>,
    document.body,
  )
}
