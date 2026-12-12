import {
  useCallback,
  useEffect,
  useId,
  useLayoutEffect,
  useMemo,
  useRef,
  useState,
  type CSSProperties,
  type RefObject,
} from 'react'
import { createPortal } from 'react-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Braces, MessageSquareText, Pencil, Plus, TriangleAlert, X } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import { NewBadge } from '@/components/NewBadge'
import type { PickerTemplate, RenderedSnippet, SavedReply, Vocabulary } from '@/api/snippets'
import { useAuth } from '@/lib/auth'
import { PLACEHOLDER, placeholdersIn, rememberUnfilled, useUnfilledReasons } from '@/lib/snippets'
import { toast } from '@/lib/toast'

/**
 * Quick replies and templates in the composer, filled in for this
 * conversation's booking by the server — the unit's name, its Wi-Fi, the
 * door code, parking, the booking's own check-in and check-out times — and
 * put into the reply, where the person reads it and sends it or not. Nothing
 * is sent from here.
 *
 * What could not be filled in stays in the text as `{{ name }}` and is listed
 * under the reply with why (a door code withheld for this booking, Wi-Fi not
 * recorded, a login that may not see access details), so nothing goes to a
 * guest with a gap in it.
 */

// --- The picker --------------------------------------------------------------

interface Page<T> {
  data: T[]
}

export function SnippetPicker({
  conversationId,
  onInsert,
}: {
  conversationId: string
  onInsert: (text: string) => void
}) {
  const [open, setOpen] = useState(false)
  const [editing, setEditing] = useState<SavedReply | 'new' | null>(null)
  const button = useRef<HTMLButtonElement>(null)
  const panel = useRef<HTMLDivElement>(null)
  const [place, setPlace] = useState<CSSProperties | null>(null)

  const close = useCallback((refocus: boolean) => {
    setOpen(false)
    setPlace(null)
    if (refocus) button.current?.focus()
  }, [])

  // Above the button, inside the window: the composer would cut a panel drawn inside it.
  useLayoutEffect(() => {
    if (!open) return
    const measure = () => {
      const rect = button.current?.getBoundingClientRect()
      if (rect === undefined) return
      const width = Math.min(400, window.innerWidth - 16)
      setPlace({
        width,
        left: Math.max(8, Math.min(rect.left, window.innerWidth - width - 8)),
        bottom: Math.max(8, window.innerHeight - rect.top + 6),
      })
    }
    measure()
    window.addEventListener('resize', measure)
    return () => window.removeEventListener('resize', measure)
  }, [open])

  const placed = place !== null
  useEffect(() => {
    if (open && placed) panel.current?.querySelector<HTMLElement>('input, button')?.focus()
  }, [open, placed])

  useEffect(() => {
    if (!open || editing !== null) return
    const onDown = (event: MouseEvent) => {
      const target = event.target as Node | null
      if (panel.current?.contains(target) || button.current?.contains(target)) return
      close(false)
    }
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') close(true)
    }
    document.addEventListener('mousedown', onDown)
    document.addEventListener('keydown', onKey)
    return () => {
      document.removeEventListener('mousedown', onDown)
      document.removeEventListener('keydown', onKey)
    }
  }, [open, editing, close])

  return (
    <>
      <button
        ref={button}
        type="button"
        className={open ? 'btn btn--sm' : 'btn btn--sm btn--ghost'}
        aria-expanded={open}
        aria-controls={open ? 'composer-snippets' : undefined}
        onClick={() => (open ? close(false) : setOpen(true))}
        title="Put a quick reply or a template into the reply, filled in for this booking"
      >
        <MessageSquareText size={14} aria-hidden /> <span className="composer-tool__text composer-snippets__label">Snippets</span>
        <NewBadge feature="composer-snippets" />
      </button>
      {open &&
        createPortal(
          <div ref={panel} className="composer-snippets" style={place ?? { visibility: 'hidden' }}>
            <SnippetPanel
              conversationId={conversationId}
              onInsert={(text) => {
                onInsert(text)
                close(false)
              }}
              onEdit={setEditing}
            />
          </div>,
          document.body,
        )}
      {editing !== null && (
        <SnippetEditor reply={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />
      )}
    </>
  )
}

function SnippetPanel({
  conversationId,
  onInsert,
  onEdit,
}: {
  conversationId: string
  onInsert: (text: string) => void
  onEdit: (reply: SavedReply | 'new') => void
}) {
  const { can } = useAuth()
  const [search, setSearch] = useState('')
  const searchId = useId()

  const replies = useQuery({
    queryKey: ['saved-replies'],
    queryFn: () => api.get<Page<SavedReply>>('saved-replies', { per_page: 100 }),
  })
  const templates = useQuery({
    queryKey: ['message-templates', 'picker'],
    queryFn: () => api.get<Page<PickerTemplate>>('message-templates', { per_page: 100 }),
  })

  const fill = useMutation({
    mutationFn: (source: { saved_reply_id: string } | { template_id: string }) =>
      api.post<{ data: RenderedSnippet }>(`conversations/${conversationId}/render-template`, source),
    onSuccess: (result) => {
      rememberUnfilled(conversationId, result.data.unfilled)
      onInsert(result.data.text)
    },
    onError: (error) => toast(error instanceof ApiError ? error.message : 'It could not be filled in just now.'),
  })

  const term = search.trim().toLowerCase()
  const matches = (...parts: (string | null)[]) =>
    term === '' || parts.some((part) => (part ?? '').toLowerCase().includes(term))
  const shownReplies = (replies.data?.data ?? []).filter((reply) => matches(reply.name, reply.shortcut, reply.body))
  const shownTemplates = (templates.data?.data ?? []).filter((template) => matches(template.name, template.body))
  const loading = replies.isLoading || templates.isLoading
  const mayWrite = can('messages.send')

  return (
    <div id="composer-snippets" className="composer-snippets__panel" role="group" aria-label="Snippets">
      <label htmlFor={searchId} className="sr-only">
        Find a snippet
      </label>
      <input
        id={searchId}
        type="search"
        placeholder="Find a quick reply or template…"
        value={search}
        onChange={(event) => setSearch(event.target.value)}
      />
      <p className="small faint">
        Filled in for this booking when you pick one. You read it in the reply before anything is sent.
      </p>

      {loading ? (
        <p className="small faint">Loading…</p>
      ) : (
        <>
          <SnippetGroup title="Quick replies" empty={term === '' ? 'No quick replies yet.' : 'None match.'}>
            {shownReplies.map((reply) => (
              <li key={reply.id} className="composer-snippets__item">
                <button
                  type="button"
                  className="composer-snippets__pick"
                  disabled={fill.isPending}
                  onClick={() => fill.mutate({ saved_reply_id: reply.id })}
                >
                  <span className="composer-snippets__name">
                    {reply.name}
                    {reply.shortcut !== null && reply.shortcut !== '' && (
                      <span className="faint"> /{reply.shortcut}</span>
                    )}
                  </span>
                  <span className="composer-snippets__body small muted">{reply.body}</span>
                </button>
                {mayWrite && (
                  <button
                    type="button"
                    className="btn btn--ghost btn--sm"
                    aria-label={`Edit ${reply.name}`}
                    title="Edit"
                    onClick={() => onEdit(reply)}
                  >
                    <Pencil size={13} aria-hidden />
                  </button>
                )}
              </li>
            ))}
          </SnippetGroup>

          <SnippetGroup title="Templates" empty={term === '' ? 'No templates yet.' : 'None match.'}>
            {shownTemplates.map((template) => (
              <li key={template.id} className="composer-snippets__item">
                <button
                  type="button"
                  className="composer-snippets__pick"
                  disabled={fill.isPending}
                  onClick={() => fill.mutate({ template_id: template.id })}
                >
                  <span className="composer-snippets__name">{template.name}</span>
                  <span className="composer-snippets__body small muted">{template.body}</span>
                </button>
              </li>
            ))}
          </SnippetGroup>
        </>
      )}

      {fill.isPending && (
        <p className="small faint" role="status">
          Filling in for this booking…
        </p>
      )}

      {mayWrite && (
        <div className="row">
          <button type="button" className="btn btn--sm" onClick={() => onEdit('new')}>
            <Plus size={14} aria-hidden /> New quick reply
          </button>
        </div>
      )}
    </div>
  )
}

function SnippetGroup({ title, empty, children }: { title: string; empty: string; children: React.ReactNode[] }) {
  return (
    <section className="composer-snippets__group" aria-label={title}>
      <h3 className="composer-snippets__heading">{title}</h3>
      {children.length === 0 ? <p className="small faint">{empty}</p> : <ul>{children}</ul>}
    </section>
  )
}

// --- Writing a quick reply ---------------------------------------------------

/** The Unit group first: it is what a quick reply most often reaches for. */
function orderedGroups(vocabulary: Vocabulary): [string, Record<string, string>][] {
  return Object.entries(vocabulary).sort(([a], [b]) => (a === 'Unit' ? -1 : b === 'Unit' ? 1 : 0))
}

export function SnippetEditor({ reply, onClose }: { reply: SavedReply | null; onClose: () => void }) {
  const queryClient = useQueryClient()
  const uid = useId()
  const body = useRef<HTMLTextAreaElement>(null)
  const [name, setName] = useState(reply?.name ?? '')
  const [shortcut, setShortcut] = useState(reply?.shortcut ?? '')
  const [text, setText] = useState(reply?.body ?? 'Hi {{ guest.first_name }}, ')
  const [group, setGroup] = useState('Unit')

  const vocabulary = useQuery({
    queryKey: ['message-templates', 'vocabulary'],
    queryFn: () => api.get<{ data: Vocabulary }>('message-templates/vocabulary'),
    staleTime: 10 * 60_000,
  })
  const groups = useMemo(() => orderedGroups(vocabulary.data?.data ?? {}), [vocabulary.data])
  const variables = groups.find(([title]) => title === group)?.[1] ?? groups[0]?.[1] ?? {}

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') onClose()
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [onClose])

  const save = useMutation({
    mutationFn: () => {
      const payload = { name, shortcut: shortcut.trim() === '' ? null : shortcut.trim(), body: text }
      return reply === null
        ? api.post<{ data: SavedReply }>('saved-replies', payload)
        : api.patch<{ data: SavedReply }>(`saved-replies/${reply.id}`, payload)
    },
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['saved-replies'] })
      toast(reply === null ? 'Quick reply saved.' : 'Quick reply updated.')
      onClose()
    },
  })

  /** At the cursor, so a variable lands where the person is writing. */
  function insertVariable(variable: string) {
    const field = body.current
    const token = `{{ ${variable} }}`
    if (field === null) {
      setText((current) => `${current}${token}`)
      return
    }
    const start = field.selectionStart ?? text.length
    const end = field.selectionEnd ?? text.length
    const next = `${text.slice(0, start)}${token}${text.slice(end)}`
    setText(next)
    window.requestAnimationFrame(() => {
      field.focus()
      field.setSelectionRange(start + token.length, start + token.length)
    })
  }

  const error = save.error instanceof ApiError ? save.error : null

  return createPortal(
    <div className="dialog-backdrop" role="presentation" onClick={onClose}>
      <div
        className="dialog snippet-editor"
        role="dialog"
        aria-modal="true"
        aria-label={reply === null ? 'New quick reply' : 'Edit quick reply'}
        onClick={(event) => event.stopPropagation()}
      >
        <header className="dialog__header row row--between">
          <div>
            <h2>{reply === null ? 'New quick reply' : 'Edit quick reply'}</h2>
            <p className="small muted">
              Variables are filled in for each booking when the reply is picked. Anything that cannot be is shown,
              with why, before the reply is sent.
            </p>
          </div>
          <button type="button" className="btn btn--ghost btn--sm" onClick={onClose} aria-label="Close">
            <X size={16} aria-hidden />
          </button>
        </header>

        <form
          className="dialog__body stack"
          onSubmit={(event) => {
            event.preventDefault()
            save.mutate()
          }}
        >
          {error !== null && Object.keys(error.errors).length === 0 && (
            <div className="notice notice--error" role="alert">
              {error.message}
            </div>
          )}

          <div className="field">
            <label className="field__label" htmlFor={`${uid}-name`}>
              Name
            </label>
            <input id={`${uid}-name`} value={name} required onChange={(event) => setName(event.target.value)} />
            {error?.fieldError('name') && <div className="field__error">{error.fieldError('name')}</div>}
          </div>

          <div className="field">
            <label className="field__label" htmlFor={`${uid}-shortcut`}>
              Shortcut
            </label>
            <input
              id={`${uid}-shortcut`}
              value={shortcut}
              placeholder="wifi"
              onChange={(event) => setShortcut(event.target.value)}
            />
          </div>

          <div className="field">
            <label className="field__label" htmlFor={`${uid}-body`}>
              Text
            </label>
            <textarea
              id={`${uid}-body`}
              ref={body}
              rows={6}
              value={text}
              required
              onChange={(event) => setText(event.target.value)}
            />
            {error?.fieldError('body') && <div className="field__error">{error.fieldError('body')}</div>}
          </div>

          <div className="snippet-editor__variables" role="group" aria-label="Variables">
            <div className="row wrap">
              <Braces size={14} aria-hidden className="faint" />
              <label className="sr-only" htmlFor={`${uid}-group`}>
                Variable group
              </label>
              <select id={`${uid}-group`} value={group} onChange={(event) => setGroup(event.target.value)}>
                {groups.map(([title]) => (
                  <option key={title} value={title}>
                    {title}
                  </option>
                ))}
              </select>
              <span className="small faint">Click one to put it in at the cursor.</span>
            </div>
            {vocabulary.isLoading ? (
              <p className="small faint">Loading variables…</p>
            ) : (
              <ul className="snippet-editor__chips">
                {Object.entries(variables).map(([variable, description]) => (
                  <li key={variable}>
                    <button
                      type="button"
                      className="snippet-editor__chip"
                      title={description}
                      onClick={() => insertVariable(variable)}
                    >
                      {`{{ ${variable} }}`}
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </div>

          <div className="row row--between">
            <button type="button" className="btn" onClick={onClose}>
              Cancel
            </button>
            <button type="submit" className="btn btn--primary" disabled={save.isPending || name.trim() === ''}>
              {save.isPending ? 'Saving…' : 'Save quick reply'}
            </button>
          </div>
        </form>
      </div>
    </div>,
    document.body,
  )
}

// --- Under the reply: what is still unfilled ---------------------------------

/**
 * Each `{{ … }}` still in the reply, with why it was not filled in. A click
 * selects it in the reply so it can be typed over. The reply is not sent
 * while one is there.
 */
export function UnfilledVariables({
  conversationId,
  draft,
  composer,
}: {
  conversationId: string
  draft: string
  composer?: RefObject<HTMLTextAreaElement | null>
}) {
  const known = useUnfilledReasons(conversationId)
  const names = useMemo(() => placeholdersIn(draft), [draft])

  if (names.length === 0) return null

  function select(name: string) {
    const field = composer?.current
    if (field == null) return
    for (const match of field.value.matchAll(PLACEHOLDER)) {
      if ((match[1] ?? '').toLowerCase() === name && match.index !== undefined) {
        field.focus()
        field.setSelectionRange(match.index, match.index + match[0].length)
        return
      }
    }
  }

  return (
    <div className="unfilled-variables notice notice--warning small mt-1" role="status" aria-live="polite">
      <div className="row">
        <TriangleAlert size={14} aria-hidden />
        <strong>
          {names.length === 1 ? 'One variable is not filled in' : `${names.length} variables are not filled in`}
        </strong>
        <span className="muted">— type over it or take it out before sending.</span>
      </div>
      <ul className="unfilled-variables__list">
        {names.map((name) => (
          <li key={name}>
            <button
              type="button"
              className="unfilled-variables__token"
              onClick={() => select(name)}
              title="Select it in the reply"
            >
              {`{{ ${name} }}`}
            </button>{' '}
            <span>{known[name] ?? 'Not filled in. Replace it with the right words, or take it out.'}</span>
          </li>
        ))}
      </ul>
    </div>
  )
}
