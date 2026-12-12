import { useId, useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { Eye, EyeOff, Loader2, RotateCcw } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { MessageAttachment } from '@/api/types'
import { useAuth } from '@/lib/auth'
import { formatCompact } from '@/lib/datetime'
import { toast } from '@/lib/toast'
import {
  CATEGORY_LABELS,
  useRememberInsight,
  type AttachmentReadingView,
} from '@/components/inbox/attachmentInsights'

/**
 * "What the agent saw" in one photo or file: the summary stored when it was
 * read in the background, or plainly that it was not read and why.
 *
 * Folded to one short line under the file; the sentence is its tooltip on
 * hover, and a click opens it with the words read off the file and the
 * how-to the agent was pointed at. A person who may answer the guest can ask
 * for it to be read again; that is queued, never done while they wait.
 */
export function AttachmentReading({
  item,
  conversationId,
  reading,
}: {
  item: MessageAttachment
  conversationId: string
  reading: AttachmentReadingView | undefined
}) {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const panelId = useId()
  const remember = useRememberInsight(conversationId)

  const readAgain = useMutation({
    mutationFn: () =>
      api.post<{ data: AttachmentReadingView }>(`conversations/${conversationId}/attachments/${item.id}/reading`),
    onSuccess: (response) => remember.reading(item.id, response.data),
    onError: (error) =>
      toast(error instanceof ApiError ? error.message : `${item.name} could not be read again just now.`, { tone: 'error' }),
  })

  const state = stateOf(reading)
  const mayAsk = can('messages.send') && (reading === undefined || reading.can_read_again) && state !== 'pending'

  return (
    <div className="attachment-reading">
      <button
        type="button"
        className={`attachment-insight__toggle attachment-insight__toggle--${state}`}
        aria-expanded={open}
        aria-controls={panelId}
        title={tooltip(reading)}
        onClick={() => setOpen((value) => !value)}
      >
        {state === 'pending' ? (
          <Loader2 size={12} aria-hidden className="attachment-insight__spin" />
        ) : state === 'read' ? (
          <Eye size={12} aria-hidden />
        ) : (
          <EyeOff size={12} aria-hidden />
        )}
        <span>{LABELS[state]}</span>
      </button>

      {open && (
        <div id={panelId} className="attachment-insight__panel" role="region" aria-label={`What the agent saw in ${item.name}`}>
          <ReadingText reading={reading} />

          {mayAsk && (
            <button
              type="button"
              className="attachment-insight__action"
              onClick={() => readAgain.mutate()}
              disabled={readAgain.isPending}
            >
              <RotateCcw size={12} aria-hidden />
              {reading === undefined ? 'Read now' : 'Read again'}
            </button>
          )}
        </div>
      )}
    </div>
  )
}

type State = 'none' | 'pending' | 'read' | 'unread'

const LABELS: Record<State, string> = {
  none: 'Not read yet',
  pending: 'Reading…',
  read: 'What the agent saw',
  unread: 'Couldn’t read',
}

function stateOf(reading: AttachmentReadingView | undefined): State {
  if (reading === undefined) return 'none'
  if (reading.status === 'pending') return 'pending'
  if (reading.status === 'read') return 'read'

  return 'unread'
}

function tooltip(reading: AttachmentReadingView | undefined): string {
  if (reading === undefined) return 'The agent has not read this file yet.'
  if (reading.status === 'pending') return 'The agent is reading this file.'
  if (reading.status === 'read') return reading.summary ?? 'Read, with nothing to say about it.'

  return `Couldn’t read: ${reading.error ?? 'no reason was given.'}`
}

function ReadingText({ reading }: { reading: AttachmentReadingView | undefined }) {
  if (reading === undefined) {
    return <p className="attachment-insight__text">Not read yet. Files that arrived before the agent went live are only read when somebody asks.</p>
  }

  if (reading.status === 'pending') {
    return <p className="attachment-insight__text">Reading in the background. This updates on its own.</p>
  }

  if (reading.status !== 'read') {
    return (
      <p className="attachment-insight__text attachment-insight__text--warn">
        Couldn&rsquo;t read: {reading.error ?? 'no reason was given.'}
      </p>
    )
  }

  const words = reading.extracted_text?.trim() ?? ''

  return (
    <>
      <p className="attachment-insight__text">{reading.summary ?? 'Read, with nothing to say about it.'}</p>
      {words !== '' && (
        <p className="attachment-insight__meta">
          Words in it: <q>{words.length > 220 ? `${words.slice(0, 220)}…` : words}</q>
        </p>
      )}
      {reading.confident && reading.category !== null && reading.category !== 'other' && (
        <p className="attachment-insight__meta">
          Looks like: {CATEGORY_LABELS[reading.category]}
          {reading.subject !== null && reading.subject !== '' ? ` (${reading.subject})` : ''}
        </p>
      )}
      {reading.knowledge !== null && <p className="attachment-insight__meta">How-to used: {reading.knowledge.topic}</p>}
      {reading.read_at !== null && <p className="attachment-insight__meta">Read {formatCompact(reading.read_at)}</p>}
    </>
  )
}
