import { Fragment, useEffect, useMemo, useRef, useState } from 'react'
import { keepPreviousData, useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import { Bot, CalendarClock, Copy, GraduationCap, LifeBuoy, MessageSquarePlus, Plus, Search } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import type {
  AgentAnswer,
  Conversation,
  InboxSummary,
  Message,
  MessageSender,
  Paginated,
  ReplySuggestions as SuggestedReplies,
  ScheduledMessage,
  ThreadTopic,
} from '@/api/types'
import { Chip } from '@/components/Chip'
import { QueryState } from '@/components/QueryState'
import { RecordDialog } from '@/components/RecordDialog'
import type { FieldSpec, RecordValues } from '@/components/RecordDialog'
import { useAuth } from '@/lib/auth'
import { usePropertyOptions } from '@/lib/options'
import { toast } from '@/lib/toast'
import { useRecordDialog } from '@/lib/useRecordDialog'
import { channelLabel } from '@/lib/channelLabel'
import { formatDateRange } from '@/lib/format'
import { formatCompact, formatMoment, zoneLabel } from '@/lib/datetime'
import { choicePayload, type ScheduleChoice } from '@/api/scheduling'
import { SchedulePicker } from '@/components/inbox/SchedulePicker'
import { GhostBubbles, ScheduledList } from '@/components/inbox/ScheduledMessages'
import { splitScheduled } from '@/lib/schedule'
import { BotStatusButton, RoomChooser } from '@/components/inbox/ThreadDiagnostics'
import { InquiryAnswer } from '@/components/inbox/InquiryAnswer'
import { ReplySuggestions } from '@/components/inbox/ReplySuggestions'
import { OpenOnAirbnb } from '@/components/GuestLinks'
import { AdjustReservation } from '@/components/reservations/AdjustReservation'
import { AlterationRequests } from '@/components/reservations/AlterationRequests'

// The server's own filter names, so the interface cannot ask for a view the
// API does not have and quietly fall back to the default. Every chat is the
// default; "needs reply" and "needs help" are views somebody chooses.
const FILTERS: { value: string; label: string; count?: keyof InboxSummary }[] = [
  { value: 'all', label: 'All', count: 'all' },
  { value: 'awaiting_reply', label: 'Needs reply', count: 'awaiting_reply' },
  { value: 'needs_help', label: 'Needs help', count: 'needs_help' },
  { value: 'unread', label: 'Unread', count: 'unread' },
  { value: 'inbox', label: 'Open', count: 'inbox' },
  { value: 'mine', label: 'Assigned to me', count: 'mine' },
  { value: 'unassigned', label: 'Unassigned', count: 'unassigned' },
  { value: 'archived', label: 'Archived' },
]

// What a thread is about, filed by the classifier from what the guest wrote
// (and, for an inquiry, by its booking's status). Threads filed away are left
// out: a claim settled and archived no longer needs anyone.
const TOPIC_FILTERS: { value: keyof InboxSummary; label: string }[] = [
  { value: 'money_claim', label: 'Money claim' },
  { value: 'complaint', label: 'Complaint' },
  { value: 'check_in_issue', label: 'Check-in issue' },
  { value: 'change_request', label: 'Extension or change' },
  { value: 'inquiry', label: 'Inquiry' },
  { value: 'review_risk', label: 'Review risk' },
]

const SORTS = [
  { value: 'recent', label: 'Newest' },
  { value: 'oldest', label: 'Oldest' },
  { value: 'waiting', label: 'Waiting longest' },
  { value: 'unread', label: 'Unread first' },
] as const

type Sort = (typeof SORTS)[number]['value']

const SORT_KEY = 'habitat.inbox.sort'

/** The sort chosen last time, for an inbox opened without one in its address. */
function rememberedSort(): Sort {
  try {
    const stored = localStorage.getItem(SORT_KEY)
    return SORTS.some((option) => option.value === stored) ? (stored as Sort) : 'recent'
  } catch {
    return 'recent'
  }
}

const TOPIC_COLOURS: Record<ThreadTopic['key'], string> = {
  money_claim: 'rose',
  complaint: 'rose',
  check_in_issue: 'amber',
  change_request: 'sky',
  review_risk: 'orange',
}

const PAGE_SIZE = 30

/**
 * Which of the agent's suggested replies a reply from the composer came from,
 * so the agent can learn from it. A null index means the person had the three
 * in front of them and wrote their own.
 */
interface SuggestionPick {
  suggestion_id: string
  picked_index: number | null
}

/** States a booking is only being asked about in, shown on the row. */
const ENQUIRIES = ['inquiry', 'pre_approved', 'quote']

const SENDER_CHIPS: Record<MessageSender['kind'], { label: string; colour: string }> = {
  guest: { label: 'Guest', colour: 'slate' },
  owner: { label: 'Owner', colour: 'slate' },
  staff: { label: 'Staff', colour: 'emerald' },
  bot: { label: 'Bot', colour: 'indigo' },
}


/**
 * The inbox.
 *
 * Newest activity on top, like the Airbnb inbox, whatever has been read or
 * answered: it used to put the guest who had waited longest first, which left
 * a thread nobody answered 169 days ago above today's messages. "Waiting
 * longest" is still there as a sort, and "Needs reply" as a filter.
 *
 * The view (filter, sort, property, days) lives in the address, so a link or a
 * reload opens the same inbox; the sort is also remembered for next time.
 */
export function InboxPage() {
  const { can } = useAuth()
  const queryClient = useQueryClient()

  // A notification links to /inbox?conversation=<id>; that thread opens.
  const [searchParams, setSearchParams] = useSearchParams()
  const filter = searchParams.get('filter') ?? 'all'
  const sort: Sort = SORTS.some((option) => option.value === searchParams.get('sort'))
    ? (searchParams.get('sort') as Sort)
    : rememberedSort()
  const propertyFilter = searchParams.get('property') ?? ''
  const from = searchParams.get('from') ?? ''
  const to = searchParams.get('to') ?? ''

  /** Change part of the view, keeping the rest, without a new history entry. */
  const setView = (changes: Record<string, string | null>) => {
    setSearchParams(
      (current) => {
        const next = new URLSearchParams(current)
        for (const [key, value] of Object.entries(changes)) {
          if (value === null || value === '') next.delete(key)
          else next.set(key, value)
        }
        next.delete('conversation')
        return next
      },
      { replace: true },
    )
  }
  const setFilter = (value: string) => setView({ filter: value === 'all' ? null : value })
  const setSort = (value: Sort) => {
    try {
      localStorage.setItem(SORT_KEY, value)
    } catch {
      // A convenience; the address still carries it.
    }
    setView({ sort: value })
  }
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
  const [selectedId, setSelectedId] = useState<string | null>(searchParams.get('conversation'))
  const [scheduling, setScheduling] = useState(false)
  const [scheduleChoice, setScheduleChoice] = useState<ScheduleChoice | null>(null)

  // Searched as somebody pauses, not on every keystroke.
  useEffect(() => {
    const timer = window.setTimeout(() => setTerm(search.trim()), 300)

    return () => window.clearTimeout(timer)
  }, [search])
  const [draft, setDraft] = useState('')
  const [isNote, setIsNote] = useState(false)

  // Where this conversation is really happening. Until an OTA is connected the
  // guest is on Airbnb and we are not, so a reply leaves through a person's
  // hands and the thread has to record that rather than claim we sent it.
  const [elsewhere, setElsewhere] = useState(false)
  const [transport, setTransport] = useState('airbnb')
  const [logging, setLogging] = useState(false)

  /*
   * The question the agent could not answer, held while the knowledge editor is
   * open. Null when it is closed — the question is the dialog's whole reason to
   * exist, so there is nothing to keep once it closes.
   */
  const [teaching, setTeaching] = useState<string | null>(null)
  // "Adjust reservation" for the thread's booking.
  const [adjusting, setAdjusting] = useState<string | null>(null)

  const [received, setReceived] = useState('')
  const [agentAnswer, setAgentAnswer] = useState<AgentAnswer | null>(null)
  const [copied, setCopied] = useState(false)

  /*
   * The suggested reply put into the composer with "Use", remembered with the
   * thread it belongs to so a draft carried to another conversation is not
   * credited to this one's suggestions.
   */
  const [picked, setPicked] = useState<{ conversationId: string; suggestionId: string; index: number } | null>(null)
  const composer = useRef<HTMLTextAreaElement>(null)

  const { options: properties } = usePropertyOptions()
  const newThread = useRecordDialog<never>()

  const threadFields: FieldSpec[] = useMemo(
    () => [
      { name: 'subject', label: 'Subject', type: 'text', placeholder: 'Enquiry from Airbnb' },
      { name: 'property_id', label: 'Property', type: 'select', options: properties },
      {
        name: 'participant_type',
        label: 'Who it is with',
        type: 'select',
        options: [
          { value: 'guest', label: 'A guest' },
          { value: 'owner', label: 'An owner' },
          { value: 'vendor', label: 'A supplier' },
          { value: 'internal', label: 'Colleagues only' },
        ],
      },
    ],
    [properties],
  )

  const summary = useQuery({
    queryKey: ['conversations', 'summary'],
    queryFn: () => api.get<{ data: InboxSummary }>('conversations/summary'),
    refetchInterval: 60_000,
    retry: false,
  })
  const counts = summary.data?.data

  // A page at a time: the whole history of every chat is not one request.
  const list = useInfiniteQuery({
    queryKey: ['conversations', { filter, sort, property: propertyFilter, from, to, search: term }],
    queryFn: ({ pageParam }) =>
      api.get<Paginated<Conversation>>('conversations', {
        filter,
        sort,
        per_page: PAGE_SIZE,
        page: pageParam,
        ...(term !== '' ? { search: term } : {}),
        ...(propertyFilter !== '' ? { property_id: propertyFilter } : {}),
        ...(from !== '' ? { from } : {}),
        ...(to !== '' ? { to } : {}),
      }),
    initialPageParam: 1,
    getNextPageParam: (last) =>
      last.meta.current_page < last.meta.last_page ? last.meta.current_page + 1 : undefined,
    placeholderData: keepPreviousData,
  })

  const conversations = list.data?.pages.flatMap((result) => result.data) ?? []
  const total = list.data?.pages[0]?.meta.total
  const activeId = selectedId ?? conversations[0]?.id ?? null

  const scheduled = useQuery({
    queryKey: ['scheduled', activeId],
    queryFn: () => api.get<{ data: ScheduledMessage[] }>(`conversations/${activeId}/scheduled`),
    enabled: activeId !== null,
    retry: false,
  })

  const thread = useQuery({
    queryKey: ['conversation', activeId],
    queryFn: () => api.get<{ data: Conversation }>(`conversations/${activeId}`),
    enabled: activeId !== null,
  })

  function refreshThread() {
    void queryClient.invalidateQueries({ queryKey: ['conversation', activeId] })
    void queryClient.invalidateQueries({ queryKey: ['conversations'] })
  }

  // Split when the list arrives; a refetch moves one across the line.
  const upcoming = useMemo(() => splitScheduled(scheduled.data?.data ?? [], new Date()), [scheduled.data])

  function refreshScheduled() {
    void queryClient.invalidateQueries({ queryKey: ['scheduled', activeId] })
  }

  const markHandled = useMutation({
    mutationFn: () => api.post(`conversations/${activeId}/handled`),
    onSuccess: () => {
      refreshThread()
      toast('Marked as handled.')
    },
  })

  const schedule = useMutation({
    mutationFn: (body: string) =>
      api.post(`conversations/${activeId}/scheduled`, {
        body,
        ...(scheduleChoice !== null ? choicePayload(scheduleChoice) : {}),
      }),
    onSuccess: () => {
      setDraft('')
      setAgentAnswer(null)
      setScheduling(false)
      setScheduleChoice(null)
      refreshScheduled()
      toast('Scheduled. It will be sent at the time you chose.')
    },
  })

  const send = useMutation({
    mutationFn: ({ body, suggestion }: { body: string; suggestion?: SuggestionPick }) => {
      if (elsewhere && !isNote) {
        // Records history; sends nothing. The person carried it already.
        return api.post(`conversations/${activeId}/delivered`, {
          body,
          transport,
          // Kept with the message so a manager can still tell a model drafted
          // it after it left here by hand.
          is_ai_generated: agentAnswer !== null,
        })
      }

      return api.post(`conversations/${activeId}/${isNote ? 'notes' : 'messages'}`, { body, ...suggestion })
    },
    onSuccess: () => {
      setDraft('')
      setAgentAnswer(null)
      setCopied(false)
      setPicked(null)
      refreshThread()
      void queryClient.invalidateQueries({ queryKey: ['reply-suggestions', activeId] })
    },
  })

  const openThread = useMutation({
    mutationFn: (values: RecordValues) => api.post<{ data: Conversation }>('conversations', values),
    onSuccess: (result) => {
      newThread.close()
      // Selected straight away: somebody opening a thread is about to paste a
      // message into it.
      setSelectedId(result.data.id)
      void queryClient.invalidateQueries({ queryKey: ['conversations'] })
    },
  })

  const logReceived = useMutation({
    mutationFn: (body: string) =>
      api.post(`conversations/${activeId}/received`, { body, transport }),
    onSuccess: () => {
      setReceived('')
      setLogging(false)
      refreshThread()
    },
  })

  const askAgent = useMutation({
    mutationFn: () =>
      api.post<{ data: { answer: AgentAnswer } | null; reason?: string }>(
        `conversations/${activeId}/agent-draft`,
      ),
    onSuccess: (result) => {
      if (result.data !== null) {
        setDraft(result.data.answer.reply)
        setAgentAnswer(result.data.answer)
        setCopied(false)
      }
    },
  })

  async function copyDraft() {
    try {
      await navigator.clipboard.writeText(draft)
      setCopied(true)
    } catch {
      // Clipboard access is refused outside a secure context; the text is on
      // screen and selectable either way, so this is not worth an error.
      setCopied(false)
    }
  }

  const conversation = thread.data?.data

  /*
   * Declared after the thread it needs, because it needs the property the
   * thread belongs to — a knowledge entry is per property, and the guest's
   * question only tells us which one by way of the conversation it arrived in.
   */
  const teach = useMutation({
    mutationFn: (values: RecordValues) =>
      api.post(`properties/${conversation?.property_id ?? ''}/agent/knowledge`, values),
    onSuccess: () => {
      setTeaching(null)
      // One entry per topic, so saving under an existing one corrects it. The
      // thread itself does not change; the next question is what reads it.
      void queryClient.invalidateQueries({ queryKey: ['property-knowledge'] })
      toast('Saved. The agent will use this from its next answer.')
    },
  })
  const messages = conversation?.messages ?? []

  /*
   * The agent's three suggested replies, for a thread it did not answer: its
   * latest guest message was held or failed, or the thread was handed over.
   * Asked for only then, so an ordinary thread costs no extra request.
   */
  const lastGuestMessage =
    [...messages].reverse().find((message) => message.direction === 'inbound' && !message.is_internal_note) ?? null
  const lastAttempt = lastGuestMessage?.automatic_reply?.status ?? null
  const wantsSuggestions =
    activeId !== null &&
    conversation?.participant_type === 'guest' &&
    (conversation.needs_human != null || lastAttempt === 'held' || lastAttempt === 'failed')

  const suggestionsQuery = useQuery({
    queryKey: ['reply-suggestions', activeId],
    queryFn: () => api.get<{ data: SuggestedReplies | null }>(`conversations/${activeId}/reply-suggestions`),
    enabled: wantsSuggestions,
    retry: false,
    /*
     * A queued job writes them a few seconds after the hold, so they are asked
     * for again while they are being written, and for a couple of minutes
     * after a fresh guest message before the job has started — then left
     * alone, so a thread that will never have any does not poll forever.
     */
    refetchInterval: (query) => {
      const current = query.state.data?.data
      if (current?.status === 'pending') return 3_000
      if (
        current === null &&
        lastGuestMessage !== null &&
        Date.now() - Date.parse(lastGuestMessage.created_at) < 120_000
      ) {
        return 4_000
      }

      return false
    },
  })

  const offered = suggestionsQuery.data?.data ?? null
  // Gone once somebody has answered, used or put them away; a failure stays
  // up, with its reason, so nobody waits for three replies that are not coming.
  const shownSuggestions =
    wantsSuggestions &&
    offered !== null &&
    offered.conversation_id === activeId &&
    !offered.answered &&
    ['pending', 'ready', 'failed'].includes(offered.status)
      ? offered
      : null
  const readySuggestions = shownSuggestions?.status === 'ready' ? shownSuggestions : null

  // Under the held notice when the message they answer has one, so the
  // choices sit beside the question; otherwise under the hand-off banner.
  const suggestionsUnder =
    shownSuggestions !== null &&
    messages.some(
      (message) =>
        message.id === shownSuggestions.guest_message_id &&
        ['held', 'failed'].includes(message.automatic_reply?.status ?? ''),
    )
      ? shownSuggestions.guest_message_id
      : null

  /** "Use": the suggestion, as edited, into the composer for the person to finish. */
  function takeSuggestion(suggestionId: string, index: number, text: string) {
    if (activeId === null) return
    setDraft(text)
    setIsNote(false)
    setAgentAnswer(null)
    setCopied(false)
    setPicked({ conversationId: activeId, suggestionId, index })
    composer.current?.focus()
  }

  /*
   * What a reply from the composer says about the suggestions on screen.
   * Only a reply to the guest sent from here counts: a note, a scheduled
   * message or one recorded as sent elsewhere is not an answer the agent saw
   * reach the guest.
   */
  function composerPick(): SuggestionPick | undefined {
    if (readySuggestions === null || isNote || elsewhere) return undefined

    return {
      suggestion_id: readySuggestions.id,
      picked_index:
        picked !== null && picked.conversationId === activeId && picked.suggestionId === readySuggestions.id
          ? picked.index
          : null,
    }
  }

  function suggestionCards(placement: 'message' | 'banner') {
    if (shownSuggestions === null || activeId === null) return null

    return (
      <ReplySuggestions
        // A fresh set starts from the agent's words again.
        key={`${shownSuggestions.id}:${shownSuggestions.status}:${shownSuggestions.generated_at ?? ''}`}
        conversationId={activeId}
        suggestions={shownSuggestions}
        agentName={conversation?.property?.agent?.name ?? null}
        placement={placement}
        canSend={can('messages.send')}
        canSendDirect={!elsewhere}
        onUse={(index, text) => takeSuggestion(shownSuggestions.id, index, text)}
        onSent={() => {
          setPicked(null)
          refreshThread()
        }}
      />
    )
  }

  return (
    <>
      {newThread.isOpen && (
        <RecordDialog
          title="New conversation"
          description="A thread for a conversation happening somewhere this platform is not connected to. Open it, then paste in what the guest wrote."
          fields={threadFields}
          submitLabel="Open thread"
          pending={openThread.isPending}
          error={openThread.error}
          onSubmit={(values) => openThread.mutate({ participant_type: 'guest', ...values })}
          onClose={newThread.close}
        />
      )}

      {/*
        Teaching the agent, from the message that showed it needed teaching.
        
        A held reply is a gap in what the property has written down, and the
        guest's question is that gap in their own words. Carrying it into the
        editor means the repair starts from the thing that exposed it rather
        than from a blank form on another screen — which is the difference
        between a fix somebody makes now and one they mean to make later.
      */}
      {teaching !== null && conversation?.property_id != null && (
        <RecordDialog
          title="Teach the agent"
          description="Saved to this property's knowledge base. The agent reads it on the next question, and answers on its own when nothing is left to guess at."
          fields={KNOWLEDGE_FIELDS}
          initial={{ guest_safe: true }}
          submitLabel="Save"
          pending={teach.isPending}
          error={teach.error}
          /*
           * The default is merged here as well as seeded above, because a
           * dialog given an `initial` submits only what changed — so a tick
           * left alone would send nothing and the server would store the fact
           * as private. That is precisely the failure this form exists to fix:
           * somebody writes the pool hours down and the next guest goes
           * unanswered too. Unticking it still sends `false`, which wins.
           */
          onSubmit={(values) => teach.mutate({ guest_safe: true, ...values })}
          onClose={() => setTeaching(null)}
        >
          <div className="panel small">
            <div className="faint">What the guest asked</div>
            <div className="mt-1">{teaching}</div>
          </div>
        </RecordDialog>
      )}

      <div className="page-header">
        <div>
          <h1>Inbox</h1>
          <div className="page-header__subtitle">
            {total !== undefined ? `${total} conversation(s)` : 'Loading…'}
          </div>
        </div>

        <div className="row">
          <Link to="/inbox/scheduled-templates" className="btn btn--ghost btn--sm">
            <CalendarClock size={15} aria-hidden /> Scheduled templates
          </Link>
          {can('messages.send') && (
            <button type="button" className="btn btn--primary btn--sm" onClick={newThread.create}>
              <Plus size={15} aria-hidden /> New conversation
            </button>
          )}
        </div>
      </div>

      <div className="inbox__toolbar">
        <div className="inbox__filters" role="group" aria-label="Show">
          {FILTERS.map((option) => {
            const count = option.count !== undefined ? counts?.[option.count] : undefined

            return (
              <button
                key={option.value}
                type="button"
                aria-pressed={filter === option.value}
                className={filter === option.value ? 'btn btn--sm' : 'btn btn--ghost btn--sm'}
                onClick={() => {
                  setFilter(option.value)
                  setSelectedId(null)
                }}
              >
                {option.label}
                {typeof count === 'number' && count > 0 && (
                  <span className={option.value === 'needs_help' ? 'inbox__count inbox__count--alert' : 'inbox__count'}>
                    {count}
                  </span>
                )}
              </button>
            )
          })}
        </div>

        <div className="inbox__filters" role="group" aria-label="About">
          {TOPIC_FILTERS.map((option) => {
            const count = counts?.[option.value]

            return (
              <button
                key={option.value}
                type="button"
                aria-pressed={filter === option.value}
                className={filter === option.value ? 'btn btn--sm' : 'btn btn--ghost btn--sm'}
                onClick={() => {
                  setFilter(filter === option.value ? 'all' : option.value)
                  setSelectedId(null)
                }}
              >
                {option.label}
                {typeof count === 'number' && count > 0 && <span className="inbox__count">{count}</span>}
              </button>
            )
          })}
        </div>

        <div className="inbox__view">
          <label className="inbox__select">
            <span className="small faint">Sort</span>
            <select
              aria-label="Sort conversations"
              value={sort}
              onChange={(event) => {
                setSort(event.target.value as Sort)
                setSelectedId(null)
              }}
            >
              {SORTS.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
          </label>

          <label className="inbox__select">
            <span className="small faint">Property</span>
            <select
              aria-label="Property"
              value={propertyFilter}
              onChange={(event) => {
                setView({ property: event.target.value })
                setSelectedId(null)
              }}
            >
              <option value="">All properties</option>
              {properties.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
          </label>

          <label className="inbox__select">
            <span className="small faint">From</span>
            <input
              type="date"
              aria-label="Last message from"
              value={from}
              max={to || undefined}
              onChange={(event) => {
                setView({ from: event.target.value })
                setSelectedId(null)
              }}
            />
          </label>
          <label className="inbox__select">
            <span className="small faint">To</span>
            <input
              type="date"
              aria-label="Last message to"
              value={to}
              min={from || undefined}
              onChange={(event) => {
                setView({ to: event.target.value })
                setSelectedId(null)
              }}
            />
          </label>
          {(propertyFilter !== '' || from !== '' || to !== '') && (
            <button
              type="button"
              className="btn btn--ghost btn--sm"
              onClick={() => setView({ property: null, from: null, to: null })}
            >
              Clear
            </button>
          )}
        </div>

        <label className="inbox__search">
          <Search size={15} aria-hidden />
          <input
            type="search"
            value={search}
            placeholder="Search guests by name, email or phone"
            aria-label="Search conversations"
            onChange={(event) => {
              setSearch(event.target.value)
              setSelectedId(null)
            }}
          />
        </label>
      </div>

      <div className="inbox">
        <aside className="inbox__list card">
          <QueryState
            isLoading={list.isLoading}
            error={list.error}
            isEmpty={conversations.length === 0}
            emptyTitle={term !== '' ? 'No match' : 'Nothing here'}
            emptyBody={term !== '' ? `No conversation matches “${term}”.` : 'No conversations match this filter.'}
          >
            {conversations.map((item) => (
              <button
                key={item.id}
                type="button"
                className={
                  item.id === activeId
                    ? 'inbox__item inbox__item--active'
                    : 'inbox__item'
                }
                onClick={() => setSelectedId(item.id)}
              >
                <div className="row row--between">
                  <span className="strong truncate">{item.title}</span>
                  <span className="row">
                    {item.unread_count > 0 && (
                      <span className="chip chip--indigo">{item.unread_count}</span>
                    )}
                    {item.last_message_at !== null && (
                      <time className="small faint inbox__when" dateTime={item.last_message_at}>
                        {formatCompact(item.last_message_at, { timeZone: item.property?.timezone })}
                      </time>
                    )}
                  </span>
                </div>

                <div className="small faint truncate">{item.last_message_preview ?? '—'}</div>

                <div className="row mt-1 wrap">
                  {item.channel !== null && <Chip label={channelLabel(item.source_channel ?? item.channel)} colour="slate" />}

                  {item.needs_human != null && <Chip label="Needs help" colour="rose" />}

                  {/* What the thread is about; the reason is on the thread. */}
                  {(item.topics ?? []).map((topic) => (
                    <Chip key={topic.key} label={topic.label} colour={TOPIC_COLOURS[topic.key] ?? 'slate'} />
                  ))}

                  {/* An inquiry or pre-approval: a guest asking, not booked. */}
                  {item.reservation != null && ENQUIRIES.includes(item.reservation.status) && (
                    <Chip label={item.reservation.status_label} colour="sky" />
                  )}

                  {/* How long a guest has been waiting, stated rather than
                      left to be worked out from a timestamp. */}
                  {item.is_awaiting_reply && item.minutes_waiting !== null && (
                    <Chip
                      label={`Waiting ${formatWait(item.minutes_waiting)}`}
                      colour={item.minutes_waiting > 240 ? 'rose' : 'amber'}
                    />
                  )}
                </div>
              </button>
            ))}

            {list.hasNextPage && (
              <button
                type="button"
                className="btn btn--sm btn--ghost inbox__more"
                onClick={() => void list.fetchNextPage()}
                disabled={list.isFetchingNextPage}
              >
                {list.isFetchingNextPage
                  ? 'Loading…'
                  : `Show more (${conversations.length} of ${total ?? '…'})`}
              </button>
            )}
          </QueryState>
        </aside>

        <section className="inbox__thread card">
          {activeId === null ? (
            <div className="empty">
              <div className="empty__title">No conversation selected</div>
            </div>
          ) : (
            <QueryState isLoading={thread.isLoading} error={thread.error}>
              <header className="inbox__thread-header">
                <div>
                  <div className="strong">{conversation?.title}</div>
                  <div className="small faint">
                    {conversation?.reservation != null
                      ? [
                          conversation.reservation.status_label,
                          conversation.reservation.confirmation_code,
                          conversation.reservation.stay?.check_in_date !== undefined
                            ? formatDateRange(
                                conversation.reservation.stay.check_in_date,
                                conversation.reservation.stay.check_out_date,
                              )
                            : null,
                        ]
                          .filter(Boolean)
                          .join(' · ')
                      : 'No booking'}
                    {conversation?.property?.name !== undefined &&
                      ` · ${conversation.property.name}`}
                  </div>
                  {/* Why the thread is filed where it is, in words staff can check. */}
                  {(conversation?.topics ?? []).length > 0 && (
                    <div className="row wrap mt-1 inbox__topics" aria-label="What this conversation is about">
                      {(conversation?.topics ?? []).map((topic) => (
                        <span key={topic.key} className="row small">
                          <Chip label={topic.label} colour={TOPIC_COLOURS[topic.key] ?? 'slate'} />
                          {topic.reason !== null && <span className="faint">{topic.reason}</span>}
                        </span>
                      ))}
                    </div>
                  )}
                  <div className="small faint">Times in {zoneLabel(conversation?.property?.timezone)}</div>
                  {activeId !== null && conversation?.participant_type === 'guest' && (
                    <BotStatusButton conversationId={activeId} timeZone={conversation.property?.timezone ?? null} />
                  )}
                  {conversation?.airbnb_link != null && <OpenOnAirbnb link={conversation.airbnb_link} />}
                </div>
                <div className="row">
                  {conversation?.reservation_id != null && can('reservations.view') && (
                    <button type="button" className="btn btn--sm" onClick={() => setAdjusting(conversation.reservation_id)}>
                      <CalendarClock size={14} aria-hidden /> Adjust reservation
                    </button>
                  )}
                  {conversation?.reservation != null && ENQUIRIES.includes(conversation.reservation.status) && (
                    <Chip label={conversation.reservation.status_label} colour="sky" />
                  )}
                  {conversation?.status !== undefined && (
                    <Chip label={conversation.status} colour="slate" />
                  )}
                </div>
              </header>

              {/* An Airbnb inquiry: pre-approve or send an offer, after confirming. */}
              {activeId !== null && conversation?.reservation?.inquiry_answer != null && (
                <InquiryAnswer
                  reservationId={conversation.reservation.id}
                  conversationId={activeId}
                  state={conversation.reservation.inquiry_answer}
                  currency={conversation.reservation.currency ?? ''}
                  canSend={can('messages.send')}
                />
              )}

              {/* A guest's own change request, to accept or decline after confirming. */}
              {conversation?.reservation_id != null && can('reservations.view') && (
                <AlterationRequests reservationId={conversation.reservation_id} variant="thread" />
              )}

              {adjusting !== null && <AdjustReservation reservationId={adjusting} onClose={() => setAdjusting(null)} />}

              {activeId !== null && conversation?.needs_room != null && (
                <RoomChooser
                  conversationId={activeId}
                  propertyId={conversation.property_id ?? null}
                  reason={conversation.needs_room.reason}
                  canChoose={can('messages.send')}
                />
              )}

              {/* The agent handed this to a person: said at the top of the
                  thread, with why, until somebody answers or marks it done. */}
              {conversation?.needs_human != null && (
                <div className="notice notice--warning inbox__handoff" role="status">
                  <LifeBuoy size={16} aria-hidden />
                  <div>
                    <strong>The agent handed this conversation to you.</strong>
                    {conversation.needs_human.reason !== null && (
                      <div className="small">{conversation.needs_human.reason}</div>
                    )}
                  </div>
                  <button
                    type="button"
                    className="btn btn--sm"
                    onClick={() => markHandled.mutate()}
                    disabled={markHandled.isPending}
                  >
                    Mark handled
                  </button>
                </div>
              )}

              {suggestionsUnder === null && suggestionCards('banner')}

              <div className="inbox__messages">
                {messages.map((message) => (
                  <Fragment key={message.id}>
                    <MessageBubble
                      message={message}
                      propertyId={conversation?.property_id ?? null}
                      timeZone={conversation?.property?.timezone ?? null}
                      agentName={conversation?.property?.agent?.name ?? null}
                      onTeach={setTeaching}
                    />
                    {suggestionsUnder === message.id && suggestionCards('message')}
                  </Fragment>
                ))}

                {/* What is queued for the next three days, where it will
                    appear, plainly not sent yet. */}
                {activeId !== null && (
                  <GhostBubbles
                    items={upcoming.ghosts}
                    conversationId={activeId}
                    timeZone={conversation?.property?.timezone ?? null}
                    canSend={can('messages.send')}
                    onChanged={refreshScheduled}
                  />
                )}

                {messages.length === 0 && upcoming.ghosts.length === 0 && (
                  <div className="small faint">No messages yet.</div>
                )}
              </div>

              {activeId !== null && (
                <ScheduledList
                  items={upcoming.later}
                  conversationId={activeId}
                  canSend={can('messages.send')}
                  timeZone={conversation?.property?.timezone ?? null}
                  onChanged={refreshScheduled}
                />
              )}

              {/*
                Logging what a guest said somewhere else. Reading the inbox is
                enough for this: it is data entry about something that already
                happened, not an act of reaching a guest.
              */}
              <div className="inbox__log">
                {logging ? (
                  <form
                    onSubmit={(event) => {
                      event.preventDefault()
                      if (received.trim() !== '') logReceived.mutate(received)
                    }}
                  >
                    <label className="field__label" htmlFor="log-received">
                      Paste what the guest wrote
                    </label>
                    <textarea
                      id="log-received"
                      rows={2}
                      value={received}
                      placeholder="Hi! Is there parking near the flat?"
                      onChange={(event) => setReceived(event.target.value)}
                    />
                    <div className="row row--between mt-2">
                      <TransportPicker value={transport} onChange={setTransport} />
                      <div className="row">
                        <button type="button" className="btn btn--sm" onClick={() => setLogging(false)}>
                          Cancel
                        </button>
                        <button
                          type="submit"
                          className="btn btn--sm btn--primary"
                          disabled={logReceived.isPending || received.trim() === ''}
                        >
                          {logReceived.isPending ? 'Logging…' : 'Log it'}
                        </button>
                      </div>
                    </div>
                  </form>
                ) : (
                  <button type="button" className="btn btn--sm btn--ghost" onClick={() => setLogging(true)}>
                    <MessageSquarePlus size={14} aria-hidden /> Log a message the guest sent elsewhere
                  </button>
                )}
              </div>

              {can('messages.send') && (
                <form
                  className="inbox__composer"
                  onSubmit={(event) => {
                    event.preventDefault()
                    if (draft.trim() === '') return
                    if (scheduling && !isNote && !elsewhere) schedule.mutate(draft)
                    else send.mutate({ body: draft, suggestion: composerPick() })
                  }}
                >
                  {schedule.error !== null && (
                    <div className="notice notice--error" role="alert">
                      {schedule.error instanceof ApiError
                        ? schedule.error.message
                        : 'That message could not be scheduled.'}
                    </div>
                  )}
                  {send.error !== null && (
                    <div className="notice notice--error" role="alert">
                      {send.error instanceof ApiError
                        ? send.error.message
                        : 'That message could not be sent.'}
                    </div>
                  )}

                  {!isNote && (
                    <div className="row row--between mb-2">
                      <button
                        type="button"
                        className="btn btn--sm"
                        onClick={() => askAgent.mutate()}
                        disabled={askAgent.isPending}
                      >
                        <Bot size={14} aria-hidden />
                        {askAgent.isPending ? 'Drafting…' : 'Ask the agent'}
                      </button>

                      {askAgent.data?.data === null && (
                        <span className="small faint">{askAgent.data.reason}</span>
                      )}
                    </div>
                  )}

                  <textarea
                    ref={composer}
                    rows={3}
                    value={draft}
                    placeholder={isNote ? 'A note for colleagues…' : 'Reply to the guest…'}
                    onChange={(event) => {
                      setDraft(event.target.value)
                      // Edited by hand, so it is no longer the agent's words.
                      if (agentAnswer !== null) setAgentAnswer(null)
                      setCopied(false)
                    }}
                  />

                  {agentAnswer !== null && (
                    <div className="small muted mt-1">
                      <Chip label={agentAnswer.intent.replace(/_/g, ' ')} colour="sky" />{' '}
                      {Math.round(agentAnswer.confidence * 100)}% sure ·{' '}
                      {agentAnswer.would_auto_send
                        ? 'the agent judged this safe to send'
                        : `held: ${agentAnswer.held_because ?? '—'}`}
                      {agentAnswer.is_simulated && ' · simulated, not written by a model'}
                      {agentAnswer.withheld.length > 0 && (
                        <div className="small faint">
                          Arrival details were withheld: {agentAnswer.withheld.join(' ')}
                        </div>
                      )}
                    </div>
                  )}

                  <div className="row row--between mt-2">
                    <label className="row small">
                      <input
                        type="checkbox"
                        checked={isNote}
                        onChange={(event) => setIsNote(event.target.checked)}
                      />
                      {/* Said plainly on the control itself, because the
                          consequence of getting it wrong is a private remark
                          reaching a guest. */}
                      Internal note — the guest never sees this
                    </label>

                    <div className="row">
                      {elsewhere && !isNote && (
                        <button type="button" className="btn btn--sm" onClick={() => void copyDraft()}>
                          <Copy size={14} aria-hidden /> {copied ? 'Copied' : 'Copy'}
                        </button>
                      )}

                      {!isNote && !elsewhere && (
                        <button
                          type="button"
                          className={scheduling ? 'btn btn--sm' : 'btn btn--sm btn--ghost'}
                          aria-pressed={scheduling}
                          onClick={() => setScheduling((on) => !on)}
                        >
                          <CalendarClock size={14} aria-hidden /> {scheduling ? 'Send now instead' : 'Schedule'}
                        </button>
                      )}

                      <button
                        type="submit"
                        className="btn"
                        disabled={
                          send.isPending ||
                          schedule.isPending ||
                          draft.trim() === '' ||
                          (scheduling && !isNote && !elsewhere && scheduleChoice === null)
                        }
                      >
                        {send.isPending || schedule.isPending
                          ? 'Saving…'
                          : isNote
                            ? 'Add note'
                            : elsewhere
                              ? 'Record as sent'
                              : scheduling
                                ? 'Schedule message'
                                : 'Send'}
                      </button>
                    </div>
                  </div>

                  {scheduling && !isNote && !elsewhere && activeId !== null && (
                    <div className="mt-2">
                      <SchedulePicker
                        conversationId={activeId}
                        timeZone={conversation?.property?.timezone}
                        value={scheduleChoice}
                        onChange={setScheduleChoice}
                        error={
                          schedule.error instanceof ApiError
                            ? schedule.error.message
                            : schedule.error !== null
                              ? 'It could not be scheduled.'
                              : null
                        }
                      />
                    </div>
                  )}

                  {!isNote && (
                    <div className="row row--between mt-2">
                      <label className="row small">
                        <input
                          type="checkbox"
                          checked={elsewhere}
                          onChange={(event) => setElsewhere(event.target.checked)}
                        />
                        {/* The distinction the whole workflow rests on: this
                            platform delivering a message, versus recording that
                            a person delivered one. Nothing here may imply the
                            first when only the second happened. */}
                        I will send this myself — just record it
                      </label>

                      {elsewhere && <TransportPicker value={transport} onChange={setTransport} />}
                    </div>
                  )}
                </form>
              )}
            </QueryState>
          )}
        </section>
      </div>
    </>
  )
}

/**
 * Where a message really travelled.
 *
 * Offered as a choice rather than assumed, because the record of a conversation
 * is evidence in a dispute months later and "we think it was email" is not a
 * fact worth writing down. `manual` is the honest fallback for anything not
 * listed.
 */
function TransportPicker({ value, onChange }: { value: string; onChange: (value: string) => void }) {
  return (
    <label className="row small faint">
      Where
      <select
        className="select--sm"
        value={value}
        onChange={(event) => onChange(event.target.value)}
        aria-label="Where this message travelled"
      >
        <option value="airbnb">Airbnb</option>
        <option value="booking">Booking.com</option>
        <option value="whatsapp">WhatsApp</option>
        <option value="sms">SMS</option>
        <option value="phone">Phone call</option>
        <option value="email">Email</option>
        <option value="manual">Somewhere else</option>
      </select>
    </label>
  )
}

/**
 * One message.
 *
 * Provenance is shown on the bubble: what a person wrote, what an automation
 * sent and what only reached a local transport are three different things, and
 * an operator reading a thread has to be able to tell them apart.
 */
/**
 * One fact the property keeps, as the agent will read it back.
 *
 * Topic rather than title, and one entry per topic, so saving under an
 * existing one corrects it instead of leaving two facts that disagree — which
 * is the failure mode of a knowledge base nobody prunes.
 */
const KNOWLEDGE_FIELDS: FieldSpec[] = [
  {
    name: 'topic',
    label: 'Topic',
    type: 'text',
    required: true,
    placeholder: 'Pool hours',
    hint: 'A short name for the thing. Saving under a topic that already exists corrects it.',
  },
  {
    name: 'content',
    label: 'What the agent should say',
    type: 'textarea',
    required: true,
    rows: 5,
    hint: 'Write it as fact, not as a reply. The agent words the answer itself.',
  },
  /*
   * Ticked by default here, and nowhere else.
   *
   * Everywhere else a fact starts private, because the same list holds who to
   * ring about the boiler. This form is opened from a guest's unanswered
   * question — the person filling it in is answering that guest — so starting
   * it off would mean writing the pool hours down and watching the next guest
   * go unanswered too, which is the bug this whole flow exists to fix.
   */
  {
    name: 'guest_safe',
    label: 'The agent may tell guests this',
    type: 'checkbox',
    hint: 'Leave this on unless the note is for your team rather than the guest.',
  },
]

function MessageBubble({
  message,
  propertyId,
  timeZone,
  agentName,
  onTeach,
}: {
  message: Message
  propertyId: string | null
  /** The property's clock, which the thread's times are read on. */
  timeZone: string | null

  /** The property agent's own name, for a bot message that carries none. */
  agentName: string | null
  /** Opens the knowledge editor with this question already in it. */
  onTeach: (question: string) => void
}) {
  const inbound = message.direction === 'inbound'
  const attempt = message.automatic_reply
  const sender = message.sender
  const chip = sender !== undefined ? SENDER_CHIPS[sender.kind] : undefined
  const name =
    sender === undefined
      ? (message.author_name ?? (inbound ? 'Guest' : 'Staff'))
      : sender.kind === 'bot' && sender.label === 'Agent' && agentName !== null
        ? agentName
        : sender.label

  const className = message.is_internal_note
    ? 'bubble bubble--note'
    : inbound
      ? 'bubble bubble--in'
      : 'bubble bubble--out'

  return (
    <div className={className}>
      <div className="row row--between small faint">
        <span className="row">
          {/* Who wrote it, in one word: the guest, a person, or the bot. */}
          {chip !== undefined && <Chip label={chip.label} colour={chip.colour} />}
          <span>{name}</span>
        </span>
        <time dateTime={message.sent_at ?? message.created_at}>
          {formatMoment(message.sent_at ?? message.created_at, { timeZone })}
        </time>
      </div>

      <div className="bubble__body">{message.body}</div>

      <div className="row mt-1">
        {message.is_internal_note && <Chip label="Internal" colour="zinc" />}
        {message.automation_rule_id !== null && <Chip label="Automated" colour="indigo" />}
        {message.is_ai_generated && <Chip label="AI drafted" colour="sky" />}

        {/* Never presented as delivered when it was recorded locally. */}
        {message.delivery?.simulated === true && (
          <Chip label="Simulated delivery" colour="amber" />
        )}

        {message.failed_at !== null && (
          <Chip label={message.failure_reason ?? 'Failed'} colour="rose" />
        )}
      </div>

      {/*
        What the agent decided about this message, under the message.
        
        Both of these end with the guest holding nothing, and the thread used to
        show that as an unanswered question and no more — so an agent that drafted
        carefully and declined to send looked exactly like an agent that was never
        switched on. The reason is the part that tells somebody what to do next.
      */}
      {attempt !== undefined && ['held', 'failed'].includes(attempt.status ?? '') && (
        <div className={`attempt attempt--${attempt.status}`}>
          <div className="small">
            <strong>
              {attempt.status === 'held'
                ? 'Not sent — the agent held this for you'
                : 'Not sent — the agent could not answer'}
            </strong>
            {attempt.detail !== null && <div className="faint mt-1">{attempt.detail}</div>}
          </div>

          {/*
            Offered only where it would help. A held reply is a gap in what the
            property has written down, and the guest's own question is the gap
            stated plainly — which makes it the topic somebody should fill in.
          */}
          {attempt.status === 'held' && propertyId !== null && (
            <button
              type="button"
              className="btn btn--sm mt-2"
              onClick={() => onTeach(message.body)}
            >
              <GraduationCap size={14} aria-hidden /> Teach the agent
            </button>
          )}
        </div>
      )}
    </div>
  )
}

function formatWait(minutes: number): string {
  if (minutes < 60) return `${Math.round(minutes)}m`
  if (minutes < 60 * 24) return `${Math.round(minutes / 60)}h`

  return `${Math.round(minutes / (60 * 24))}d`
}

