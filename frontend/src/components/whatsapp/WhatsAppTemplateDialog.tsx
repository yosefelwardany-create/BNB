import { useEffect, useId, useState } from 'react'
import { createPortal } from 'react-dom'
import { useQuery } from '@tanstack/react-query'
import { X } from 'lucide-react'
import { ApiError } from '@/api/client'
import type { Message } from '@/api/types'
import { useSendWhatsAppTemplate, whatsappTemplatesQuery } from '@/api/whatsapp'
import { Chip } from '@/components/Chip'
import { ListSkeleton } from '@/components/QueryState'
import { toast } from '@/lib/toast'
import { categoryLabel, templateKey, templatePieces } from './templates'

/**
 * Sending an approved template on a WhatsApp conversation: the one kind of
 * message WhatsApp lets through once the 24-hour window has closed, and
 * allowed while it is open too.
 *
 * Pick the template, type a value for each {{n}}, read the preview, send.
 * Nothing goes until "Send template" is pressed.
 */
export function WhatsAppTemplateDialog({
  conversationId,
  onSent,
  onClose,
}: {
  conversationId: string
  /** The template went: the message it became. */
  onSent: (message: Message) => void
  onClose: () => void
}) {
  const uid = useId()
  const templates = useQuery(whatsappTemplatesQuery())
  const send = useSendWhatsAppTemplate(conversationId)
  const [chosen, setChosen] = useState('')
  const [values, setValues] = useState<string[]>([])

  const list = templates.data?.data ?? []
  const template = list.find((candidate) => templateKey(candidate) === chosen) ?? null
  const slots = Array.from({ length: template?.parameters ?? 0 }, (_, index) => values[index] ?? '')
  const ready = template !== null && slots.every((value) => value.trim() !== '')
  const busy = send.isPending

  useEffect(() => {
    function onKey(event: KeyboardEvent) {
      if (event.key === 'Escape' && !busy) onClose()
    }

    window.addEventListener('keydown', onKey)

    return () => window.removeEventListener('keydown', onKey)
  }, [busy, onClose])

  function submit() {
    if (template === null || !ready || busy) return

    send.mutate(
      { name: template.name, language: template.language, parameters: slots.map((value) => value.trim()) },
      {
        onSuccess: (result) => {
          toast('Template sent.')
          onSent(result.data)
          onClose()
        },
      },
    )
  }

  const apiError = send.error instanceof ApiError ? send.error : null

  return createPortal(
    <div
      className="dialog-backdrop"
      role="presentation"
      onClick={() => {
        if (!busy) onClose()
      }}
    >
      <div
        className="dialog wa-template"
        role="dialog"
        aria-modal="true"
        aria-labelledby={`${uid}-title`}
        onClick={(event) => event.stopPropagation()}
      >
        <header className="dialog__header row row--between">
          <div>
            <h2 id={`${uid}-title`}>Send a WhatsApp template</h2>
            <p className="small muted">Approved in WhatsApp Manager. It goes to the guest as soon as you send it.</p>
          </div>
          <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close" disabled={busy}>
            <X size={16} aria-hidden />
          </button>
        </header>

        <form
          className="dialog__body stack"
          onSubmit={(event) => {
            event.preventDefault()
            submit()
          }}
        >
          {templates.isLoading ? (
            <ListSkeleton rows={3} />
          ) : templates.error !== null ? (
            <div className="notice notice--error" role="alert">
              {templates.error instanceof ApiError ? templates.error.message : 'The templates could not be loaded.'}
            </div>
          ) : list.length === 0 ? (
            <p className="small muted">
              No approved templates yet. Write one in WhatsApp Manager; it shows here once Meta approves it.
            </p>
          ) : (
            <>
              <div className="field">
                <label className="field__label" htmlFor={`${uid}-template`}>
                  Template
                </label>
                <select
                  id={`${uid}-template`}
                  value={chosen}
                  onChange={(event) => {
                    setChosen(event.target.value)
                    setValues([])
                    send.reset()
                  }}
                >
                  <option value="">Choose a template</option>
                  {list.map((candidate) => (
                    <option key={templateKey(candidate)} value={templateKey(candidate)}>
                      {candidate.name} ({candidate.language})
                    </option>
                  ))}
                </select>
              </div>

              {template !== null && (
                <>
                  <div className="row wrap small">
                    <Chip label={categoryLabel(template.category)} colour="slate" />
                    <span className="faint">
                      {slots.length === 0
                        ? 'Nothing to fill in.'
                        : slots.length === 1
                          ? 'One value to fill in.'
                          : `${slots.length} values to fill in.`}
                    </span>
                  </div>

                  {slots.map((value, index) => (
                    <div key={index} className="field wa-template__field">
                      <label className="field__label" htmlFor={`${uid}-value-${index + 1}`}>
                        {`Value for {{${index + 1}}}`}
                      </label>
                      <input
                        id={`${uid}-value-${index + 1}`}
                        type="text"
                        autoComplete="off"
                        value={value}
                        aria-invalid={apiError?.fieldError(`parameters.${index}`) !== undefined ? true : undefined}
                        onChange={(event) => {
                          const next = [...slots]
                          next[index] = event.target.value
                          setValues(next)
                        }}
                      />
                      {apiError?.fieldError(`parameters.${index}`) !== undefined && (
                        <span className="field__error">{apiError.fieldError(`parameters.${index}`)}</span>
                      )}
                    </div>
                  ))}

                  {/* What the guest will read, as it will read, while the values are typed. */}
                  <div className="wa-template__preview">
                    <div className="small faint">Preview</div>
                    <div className="wa-template__bubble" data-testid="wa-template-preview">
                      {template.header !== null && template.header !== '' && (
                        <div className="strong wa-template__header">{template.header}</div>
                      )}
                      <div className="wa-template__body">
                        {templatePieces(template.body, slots).map((piece, index) =>
                          piece.kind === 'text' ? (
                            <span key={index}>{piece.text}</span>
                          ) : piece.value.trim() !== '' ? (
                            <mark key={index} className="wa-template__value">
                              {piece.value}
                            </mark>
                          ) : (
                            <span key={index} className="wa-template__slot">{`{{${piece.number}}}`}</span>
                          ),
                        )}
                      </div>
                      {template.footer !== null && template.footer !== '' && (
                        <div className="small faint wa-template__footer">{template.footer}</div>
                      )}
                    </div>
                  </div>
                </>
              )}
            </>
          )}

          {send.error !== null && (
            <div className="notice notice--error" role="alert">
              {apiError !== null ? apiError.message : 'The template could not be sent.'}
            </div>
          )}

          <div className="row row--between">
            <button type="button" className="btn" onClick={onClose} disabled={busy}>
              Cancel
            </button>
            <button type="submit" className="btn btn--primary" disabled={!ready || busy}>
              {busy ? 'Sending...' : 'Send template'}
            </button>
          </div>
        </form>
      </div>
    </div>,
    document.body,
  )
}
