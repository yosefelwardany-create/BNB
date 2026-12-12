import { useId, useRef } from 'react'
import { File, FileImage, LoaderCircle, Paperclip, X } from 'lucide-react'
import { acceptFor, formatBytes, isPicture } from '@/lib/attachments'
import type { ComposerFiles } from '@/lib/useComposerFiles'
import { NewBadge } from '@/components/NewBadge'

/**
 * The composer's attach button and its file picker.
 *
 * Where this kind of message cannot carry files (a channel that takes none,
 * a message recorded as sent elsewhere, a scheduled one), the button stays,
 * and pressing it says why rather than opening a picker for files that could
 * not go.
 */
export function AttachButton({ files, disabled = false }: { files: ComposerFiles; disabled?: boolean }) {
  const input = useRef<HTMLInputElement>(null)
  const full = files.files.length >= files.maxFiles

  return (
    <>
      <button
        type="button"
        className="btn btn--sm btn--ghost composer-attach"
        aria-disabled={!files.rule.allowed || full || disabled}
        title={
          !files.rule.allowed
            ? (files.rule.reason ?? undefined)
            : full
              ? `A message can carry up to ${files.maxFiles} files.`
              : 'Attach photos or files'
        }
        onClick={() => {
          if (disabled) return
          if (!files.rule.allowed || full) {
            files.explain()
            return
          }
          input.current?.click()
        }}
      >
        <Paperclip size={14} aria-hidden /> <span className="composer-tool__text">Attach</span>
        <NewBadge feature="inbox-attachments" />
      </button>
      <input
        ref={input}
        type="file"
        multiple
        hidden
        accept={acceptFor(files.rule.types)}
        aria-label="Attach photos or files"
        data-testid="composer-file-input"
        onChange={(event) => {
          files.add(Array.from(event.target.files ?? []))
          // The same file can be chosen again after it is removed.
          event.target.value = ''
        }}
      />
    </>
  )
}

/**
 * What waits to go with the message: each file as a chip with its picture
 * or kind, its name and size, and a button to take it off. Under them, why
 * something was refused, and a warning when files do not outlast a deploy.
 */
export function PendingFiles({ files }: { files: ComposerFiles }) {
  const listId = useId()

  return (
    <>
      {files.files.length > 0 && (
        <ul className="composer-files" id={listId} aria-label="Files to send">
          {files.files.map((file) => (
            <li
              key={file.key}
              className={`composer-file${file.status === 'failed' ? ' composer-file--failed' : ''}`}
            >
              {file.preview !== null ? (
                <img className="composer-file__picture" src={file.preview} alt="" />
              ) : (
                <span className="composer-file__icon" aria-hidden>
                  {isPicture(file.type) ? <FileImage size={18} /> : <File size={18} />}
                </span>
              )}
              <span className="composer-file__text">
                <span className="composer-file__name">{file.name}</span>
                <span className="composer-file__meta">
                  {file.status === 'uploading' ? (
                    <>
                      <LoaderCircle size={12} aria-hidden className="composer-file__spinner" /> Uploading…
                    </>
                  ) : file.status === 'failed' ? (
                    (file.error ?? 'Not uploaded')
                  ) : (
                    formatBytes(file.size)
                  )}
                </span>
              </span>
              <button
                type="button"
                className="composer-file__remove"
                aria-label={`Remove ${file.name}`}
                onClick={() => files.remove(file.key)}
              >
                <X size={14} aria-hidden />
              </button>
            </li>
          ))}
        </ul>
      )}

      {files.problem !== null && (
        <div className="notice notice--warning composer-files__problem" role="alert">
          <span>{files.problem}</span>
          <button type="button" className="composer-files__dismiss" aria-label="Dismiss" onClick={files.dismiss}>
            <X size={14} aria-hidden />
          </button>
        </div>
      )}

      {files.blocked !== null && files.problem === null && (
        <div className="small composer-files__blocked" role="status">
          {files.blocked}
        </div>
      )}

      {files.notice !== null && files.files.length > 0 && (
        <div className="small faint composer-files__notice">{files.notice}</div>
      )}
    </>
  )
}
