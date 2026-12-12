import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { ClipboardList, Wrench } from 'lucide-react'
import { api } from '@/api/client'
import type { MessageAttachment } from '@/api/types'
import { RecordDialog, type FieldSpec, type RecordValues } from '@/components/RecordDialog'
import { useAuth } from '@/lib/auth'
import { toast } from '@/lib/toast'
import {
  useRememberInsight,
  type AttachmentReadingView,
  type AttachmentTicketView,
  type TicketDraft,
} from '@/components/inbox/attachmentInsights'

/**
 * A maintenance or cleaner ticket from one photo or file in a guest
 * conversation: a real task in Operations, with the photo, the property, the
 * unit, the booking and the guest on it.
 *
 * Opens a short form filled from what the agent saw (a damage photo is a
 * high-priority maintenance ticket titled after what it shows) or from the
 * file's name; nothing is created until the person presses Create. Once a
 * ticket exists, the file shows it instead, and asking again answers with
 * that ticket rather than a second one.
 */
export function AttachmentTicket({
  item,
  conversationId,
  reading,
  ticket,
}: {
  item: MessageAttachment
  conversationId: string
  reading: AttachmentReadingView | undefined
  ticket: AttachmentTicketView | undefined
}) {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const remember = useRememberInsight(conversationId)
  const client = useQueryClient()

  const create = useMutation({
    mutationFn: (values: RecordValues) =>
      api.post<{ data: AttachmentTicketView & { created: boolean; photo_attached: boolean; photo_note: string | null } }>(
        `conversations/${conversationId}/attachments/${item.id}/ticket`,
        values,
      ),
    onSuccess: (response) => {
      const { created, photo_note: note, ...made } = response.data
      remember.ticket(item.id, made)
      void client.invalidateQueries({ queryKey: ['tasks'] })
      setOpen(false)
      const reference = made.reference ?? ''
      toast(
        created ? `Ticket ${reference} created` : `This file already has ticket ${reference}`,
        note === null ? {} : { body: note },
      )
    },
  })

  if (ticket !== undefined) {
    return (
      <Link className="attachment-ticket__chip" to="/operations" title={ticket.title ?? undefined}>
        <ClipboardList size={12} aria-hidden />
        <span>{`Ticket ${ticket.reference ?? ''} · Open`}</span>
      </Link>
    )
  }

  if (!can('tasks.create')) return null

  const draft = reading?.status === 'read' ? (reading.ticket_draft ?? null) : null
  const label = draft === null ? 'Create ticket' : draft.kind === 'maintenance' ? 'Create maintenance ticket' : 'Create cleaner ticket'
  const initial = initialOf(item, reading, draft)

  return (
    <>
      <button
        type="button"
        className={`attachment-insight__toggle attachment-ticket__create${draft !== null ? ' attachment-ticket__create--suggested' : ''}`}
        aria-label={`${label} from ${item.name}`}
        title={label}
        onClick={() => setOpen(true)}
      >
        <Wrench size={12} aria-hidden />
        <span>{draft === null ? 'Ticket' : label}</span>
      </button>

      {open && (
        <RecordDialog
          title={label}
          description={`The ${item.kind === 'image' ? 'photo' : 'file'}, the property, the unit, the booking and the guest go on the ticket. Nothing is sent to the guest.`}
          fields={FIELDS}
          initial={initial}
          submitLabel="Create ticket"
          pending={create.isPending}
          error={create.error}
          // The form hands back only what changed: the rest is what it was
          // filled with.
          onSubmit={(changed) => create.mutate({ ...initial, ...changed })}
          onClose={() => setOpen(false)}
        />
      )}
    </>
  )
}

const FIELDS: FieldSpec[] = [
  {
    name: 'kind',
    label: 'Ticket for',
    type: 'select',
    required: true,
    options: [
      { value: 'maintenance', label: 'Maintenance' },
      { value: 'cleaning', label: 'Cleaner (housekeeping)' },
    ],
  },
  { name: 'title', label: 'Title', type: 'text', required: true },
  {
    name: 'priority',
    label: 'Priority',
    type: 'select',
    options: [
      { value: 'low', label: 'Low' },
      { value: 'normal', label: 'Normal' },
      { value: 'high', label: 'High' },
      { value: 'urgent', label: 'Urgent' },
    ],
  },
  { name: 'description', label: 'What to do', type: 'textarea', rows: 4 },
]

/** The form as the photo's reading, or its name, suggests it. */
function initialOf(item: MessageAttachment, reading: AttachmentReadingView | undefined, draft: TicketDraft | null): RecordValues {
  if (draft !== null) {
    return {
      kind: draft.kind,
      title: draft.title,
      priority: draft.priority,
      description: draft.description ?? '',
    }
  }

  const read = reading?.status === 'read' ? reading : null
  const subject = read?.subject?.trim() ?? ''
  const damage = read?.confident === true && read.category === 'damage'

  return {
    kind: read?.confident === true && (read.category === 'cleanliness' || read.category === 'missing_item') ? 'cleaning' : 'maintenance',
    title: subject !== '' ? capitalise(subject) : `From the guest conversation: ${item.name}`,
    priority: damage ? 'high' : 'normal',
    description: read?.summary ?? '',
  }
}

function capitalise(text: string): string {
  return text.charAt(0).toUpperCase() + text.slice(1)
}
