import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { MessagesSquare, Trash2 } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type { AgentReplyExample } from '@/api/types'
import { formatMoment } from '@/lib/datetime'

/**
 * How staff answered guests the agent handed over, kept for the agent to follow.
 *
 * Each one was learned the moment a person sent a reply from the agent's
 * suggestions, with no approval step, so this is where somebody sees what it
 * picked up and takes back anything it should not copy. Deleting one stops it
 * reaching the next prompt; the knowledge base is never touched by any of it.
 *
 * Hidden while there are none, like the documents panel: an empty card about a
 * feature nobody has used yet is noise on a page that is already long.
 */
export function AgentReplyExamples({ propertyId, mayEdit }: { propertyId: string; mayEdit: boolean }) {
  const queryClient = useQueryClient()

  const examples = useQuery({
    queryKey: ['agent-reply-examples', propertyId],
    queryFn: () => api.get<{ data: AgentReplyExample[] }>(`properties/${propertyId}/agent/reply-examples`),
    retry: false,
  })

  const forget = useMutation({
    mutationFn: (id: string) => api.delete(`properties/${propertyId}/agent/reply-examples/${id}`),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['agent-reply-examples', propertyId] }),
  })

  const rows = examples.data?.data ?? []

  if (rows.length === 0) {
    return null
  }

  return (
    <section className="card mb-3">
      <header className="card__header row row--between">
        <h2>
          <MessagesSquare size={16} aria-hidden /> How staff answered
        </h2>
        <span className="small faint">The agent follows these for similar questions</span>
      </header>

      <div className="card__body stack">
        {forget.error !== null && (
          <p className="field__error small" role="alert">
            {forget.error instanceof ApiError ? forget.error.message : 'That could not be deleted.'}
          </p>
        )}

        {rows.map((example) => (
          <div key={example.id} className="row row--between bordered p-2">
            <span className="stack stack--tight">
              <span className="small">
                <span className="faint">Guest asked:</span> {example.guest_text}
              </span>
              <span className="small">
                <span className="faint">Staff answered:</span> {example.staff_text}
              </span>
              <span className="small faint">
                {example.created_by ?? 'Staff'}
                {example.created_at !== null && <> · {formatMoment(example.created_at)}</>}
                {example.conversation_id !== null && (
                  <>
                    {' · '}
                    <Link to={`/inbox?conversation=${example.conversation_id}`}>Open the conversation</Link>
                  </>
                )}
              </span>
            </span>

            {mayEdit && (
              <button
                type="button"
                className="btn btn--sm btn--ghost"
                aria-label="Forget this example"
                title="Forget this example"
                disabled={forget.isPending}
                onClick={() => forget.mutate(example.id)}
              >
                <Trash2 size={14} aria-hidden />
              </button>
            )}
          </div>
        ))}
      </div>
    </section>
  )
}
