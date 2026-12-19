import { Fragment, useEffect, useMemo, useRef, useState } from 'react'
import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import {
  ArrowLeft,
  BedDouble,
  Bot,
  CalendarClock,
  Copy,
  EyeOff,
  GraduationCap,
  LifeBuoy,
  MessageSquarePlus,
  Plus,
  Search,
  SlidersHorizontal,
} from 'lucide-react'
import { api, ApiError } from '@/api/client'
import {
  conversationQuery,
  conversationsQuery,
  INBOX_SORT_KEY as SORT_KEY,
  INBOX_SORTS as SORTS,
  inboxSummaryQuery,
  rememberedInboxSort as rememberedSort,
  type InboxSort as Sort,
} from '@/api/queries'
import { optimisticHandled } from '@/lib/inboxCache'
import type {
  AgentAnswer,
  Conversation,
  InboxSummary,
  Message,
  MessageSender,
  ReplySuggestions as SuggestedReplies,
  ReplyTranslation,
  ReplyTranslationRecord,
  ScheduledMessage,
  ThreadTranslation,
} from '@/api/types'
import { Chip } from '@/components/Chip'
import { QueryState } from '@/components/QueryState'
import { RecordDialog } from '@/components/RecordDialog'
import type { FieldSpec, RecordValues } from '@/components/RecordDialog'
import { useAuth } from '@/lib/auth'
import { usePropertyOptions } from '@/lib/options'
import { toast } from '@/lib/toast'
import { useRecordDialog } from '@/lib/useRecordDialog'
import { useStickToBottom } from '@/lib/useStickToBottom'
import { formatMoment } from '@/lib/datetime'
import { choicePayload, type ScheduleChoice } from '@/api/scheduling'
import { SchedulePicker } from '@/components/inbox/SchedulePicker'
import { GhostBubbles, ScheduledList } from '@/components/inbox/ScheduledMessages'
import { splitScheduled } from '@/lib/schedule'
import { BotStatusButton, RoomChooser } from '@/components/inbox/ThreadDiagnostics'
import { HeldDraftCard } from '@/components/inbox/HeldDraftCard'
import { clearDraftsAfterSend } from '@/components/inbox/draftsAfterSend'
import { InquiryAnswer } from '@/components/inbox/InquiryAnswer'
import { inquiryAwaitsAnswer } from '@/components/inbox/inquiry'
import { SpecialOfferButton } from '@/components/inbox/SpecialOffer'
import { GuestReviewCard } from '@/components/inbox/GuestReview'
import { AgentPauseBar } from '@/components/inbox/AgentPauseBar'
import { LearningPrompt } from '@/components/inbox/LearningPrompt'
import { ReplySuggestions } from '@/components/inbox/ReplySuggestions'
import { ThreadList } from '@/components/inbox/ThreadList'
import { ENQUIRIES } from '@/components/inbox/topics'
import { FlagChip, FlagLegend } from '@/components/inbox/FlaggedText'
import { ThreadAgentChip } from '@/components/inbox/AgentOnDuty'
import { MessageText } from '@/components/inbox/TranslatedText'
import { TranslationPreview, type ReplyPreview } from '@/components/inbox/ReplyTranslation'
import { MessageAttachments } from '@/components/inbox/MessageAttachments'
import { AttachButton, PendingFiles } from '@/components/inbox/ComposerAttachments'
import { useComposerFiles } from '@/lib/useComposerFiles'
import { flagCounts, NEEDS_HELP, pointsElsewhere, threadFlags, type Flag } from '@/components/inbox/flags'
import { OpenOnAirbnb } from '@/components/GuestLinks'
import { AdjustReservation } from '@/components/reservations/AdjustReservation'
import { AlterationRequests } from '@/components/reservations/AlterationRequests'
import { NewBadge } from '@/components/NewBadge'
// Inbox tools (round 7): the stay beside the thread, booking links, other listings.
import { conversationStayQuery } from '@/api/inboxTools'
import { ReservationPanel } from '@/components/inbox/ReservationPanel'
import { BookingLinkTools } from '@/components/inbox/BookingLinkTools'
import { SnippetPicker, UnfilledVariables } from '@/components/inbox/ComposerSnippets'
import { hasUnfilledPlaceholders } from '@/lib/snippets'
import { SuggestListingButton, SuggestListingDialog, SuggestListingNotice } from '@/components/inbox/SuggestListing'
// Round 8: the guest sidebar, the "Needs attention" queue's pills, offers for the stay.
import { GuestDetailsToggle, GuestSidebar } from '@/components/inbox/GuestSidebar'
import { useGuestSidebar } from '@/components/inbox/guestSidebarState'
import { AttentionPills } from '@/components/inbox/AttentionPills'
import { StayUpsellButton } from '@/components/inbox/StayUpsell'
import { guestContextQuery } from '@/api/guestContext'
// Round 10: held replies folded away or dismissed, and a header trimmed to the essentials.
import { isHeldReply, useHeldRepliesHidden, useInboxDisplay } from '@/components/inbox/inboxDisplay'
import { ThreadHeaderDetails } from '@/components/inbox/ThreadHeaderDetails'
// Round 11: the WhatsApp Inbox is this page with WhatsApp's threads alone.
import { WhatsAppClosedComposer } from '@/components/whatsapp/WhatsAppClosedComposer'
import { WhatsAppWindowNotice } from '@/components/whatsapp/WhatsAppWindowNotice'
import { useWhatsAppWindow } from '@/components/whatsapp/window'
import { useOpenInWhatsAppInbox } from '@/components/whatsapp/openInWhatsApp'

// The server's own filter names, so the interface cannot ask for a view the
// API does not have and quietly fall back to the default. Every chat is the
// default; "needs reply" and "needs help" are views somebody chooses.
const FILTERS: { value: string; label: string; count?: keyof InboxSummary }[] = [
  // Most urgent first: a hand-over or an urgent topic, a change request, an
  // arrival today without the code, then whoever has waited longest.
  { value: 'needs_attention', label: 'Needs attention', count: 'needs_attention' },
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

/**
 * Which of the agent's suggested replies a reply from the composer came from,
 * so the agent can learn from it. A null index means the person had the three
 * in front of them and wrote their own.
 */
interface SuggestionPick {
  suggestion_id: string
  picked_index: number | null
}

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
export function InboxPage({
  scope = 'inbox',
  strip,
}: {
  /**
   * Round 11: `whatsapp` is the WhatsApp Inbox: only WhatsApp's threads (the
   * server leaves them out of the Inbox), the 24-hour window above the
   * composer, and none of the controls that are only for channel threads.
   */
  scope?: 'inbox' | 'whatsapp'
  /** A line under the header, such as the WhatsApp connection. */
  strip?: React.ReactNode
} = {}) {
  const whatsapp = scope === 'whatsapp'
  const channel = whatsapp ? ('whatsapp' as const) : undefined
  const { can, session } = useAuth()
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
  // "Currently hosting": only guests staying right now. Not one of the views
  // above but a narrowing of whichever is chosen, so it stacks with Unread,
  // Needs reply, a topic, the property, the days and the search.
  const hosting = searchParams.get('hosting') === '1'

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

  /*
   * "Write in English, send in Portuguese": switched on per conversation, for
   * this visit. With it on, the composer's button translates instead of
   * sending, and the translation waits in `replyPreview`, with the thread it
   * belongs to, until the person sends it or goes back to their own words.
   */
  const [sendTranslated, setSendTranslated] = useState<Record<string, boolean>>({})
  const [replyPreview, setReplyPreview] = useState<ReplyPreview | null>(null)

  // Where this conversation is really happening. Until an OTA is connected the
  // guest is on Airbnb and we are not, so a reply leaves through a person's
  // hands and the thread has to record that rather than claim we sent it.
  const [elsewhere, setElsewhere] = useState(false)
  const [transport, setTransport] = useState('airbnb')
  const [logging, setLogging] = useState(false)
  // The order, property and dates wait behind a button, so the top of the
  // inbox stays two short rows; the button says how many are on.
  const [filtersOpen, setFiltersOpen] = useState(false)
  // The notices above a conversation can be folded away to read it, for that
  // conversation only: the next thread opens with its notices showing.
  const [noticesHiddenFor, setNoticesHiddenFor] = useState<string | null>(null)
  const activeFilters =
    (sort !== 'recent' ? 1 : 0) + (propertyFilter !== '' ? 1 : 0) + (from !== '' || to !== '' ? 1 : 0)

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

  /*
   * The reply just sent from one of the agent's drafts, which the "anything
   * new to learn?" prompt hangs under. Kept with its thread, so it does not
   * follow somebody into the next conversation.
   */
  const [learnFrom, setLearnFrom] = useState<{ conversationId: string; messageId: string } | null>(null)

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

  // Read, not polled: the layout polls the counts for every screen.
  const summary = useQuery(inboxSummaryQuery(channel))
  const counts = summary.data?.data

  // A page at a time: the whole history of every chat is not one request.
  const list = useInfiniteQuery(
    conversationsQuery({ filter, sort, property: propertyFilter, from, to, search: term, hosting, channel }),
  )

  // The same array until a page changes, so the thread list can skip a redraw.
  const conversations = useMemo(() => list.data?.pages.flatMap((result) => result.data) ?? [], [list.data])
  const total = list.data?.pages[0]?.meta.total
  const activeId = selectedId ?? conversations[0]?.id ?? null
  const stickToBottom = useStickToBottom<HTMLDivElement>()
  const noticesHidden = activeId !== null && noticesHiddenFor === activeId

  const scheduled = useQuery({
    queryKey: ['scheduled', activeId],
    queryFn: () => api.get<{ data: ScheduledMessage[] }>(`conversations/${activeId}/scheduled`),
    enabled: activeId !== null,
    retry: false,
  })

  /*
   * When each thread started waiting for translations, so it is looked at
   * again every few seconds while they are written — and then left alone, so
   * one that never arrives does not poll for ever.
   */
  const translationWait = useRef<Record<string, number>>({})
  const thread = useQuery({
    ...conversationQuery(activeId ?? ''),
    enabled: activeId !== null,
    refetchInterval: (query) => {
      const opened = query.state.data?.data
      if (opened === undefined) return false
      if ((opened.translation?.pending ?? 0) === 0) {
        delete translationWait.current[opened.id]
        return false
      }
      const since = (translationWait.current[opened.id] ??= Date.now())

      return Date.now() - since < 90_000 ? 3_000 : false
    },
  })

  // Photos and files waiting to go with the next message, and what this kind
  // of message may carry.
  const composerFiles = useComposerFiles(
    activeId,
    thread.data?.data.attachments_support,
    isNote ? 'note' : elsewhere ? 'elsewhere' : scheduling ? 'scheduling' : 'reply',
  )
  const [dropping, setDropping] = useState(false)

  function refreshThread() {
    void queryClient.invalidateQueries({ queryKey: ['conversation', activeId] })
    void queryClient.invalidateQueries({ queryKey: ['conversations'] })
    void queryClient.invalidateQueries({ queryKey: ['guest-context', activeId] })
  }

  // --- Inbox tools (round 7) ---------------------------------------------
  // The stay beside the thread: booking details, cancellation standing, the
  // listing's booking link (read with the thread, so copying it happens
  // inside the click) and whether the listing asked about is free.
  const stay = useQuery(conversationStayQuery(activeId))
  const stayData = stay.data?.data.conversation_id === activeId ? stay.data?.data : undefined
  // "Suggest another listing", open for the thread it was opened on.
  const [suggestingFor, setSuggestingFor] = useState<string | null>(null)

  /** A link or a suggestion put into the reply, after what is written. Never sent from here. */
  function insertIntoReply(text: string) {
    setReplyPreview(null)
    setAgentAnswer(null)
    setDraft((current) => (current.trim() === '' ? text : `${current.replace(/\s+$/, '')}\n\n${text}`))
    window.requestAnimationFrame(() => composer.current?.focus())
  }
  // -------------------------------------------------------------------------

  // Split when the list arrives; a refetch moves one across the line.
  const upcoming = useMemo(() => splitScheduled(scheduled.data?.data ?? [], new Date()), [scheduled.data])

  function refreshScheduled() {
    void queryClient.invalidateQueries({ queryKey: ['scheduled', activeId] })
  }

  const markHandled = useMutation({
    mutationFn: () => api.post(`conversations/${activeId}/handled`),
    ...optimisticHandled(queryClient, activeId),
    onSuccess: () => {
      refreshThread()
      toast('Marked as handled.')
    },
  })

  const schedule = useMutation({
    mutationFn: ({ body, translation }: { body: string; translation?: ReplyTranslationRecord }) =>
      api.post(`conversations/${activeId}/scheduled`, {
        body,
        ...(scheduleChoice !== null ? choicePayload(scheduleChoice) : {}),
        ...(translation !== undefined ? { translation } : {}),
      }),
    onSuccess: () => {
      setDraft('')
      setAgentAnswer(null)
      setScheduling(false)
      setScheduleChoice(null)
      setReplyPreview(null)
      refreshScheduled()
      toast('Scheduled. It will be sent at the time you chose.')
    },
  })

  const send = useMutation({
    mutationFn: ({
      body,
      suggestion,
      translation,
      attachmentIds = [],
    }: {
      body: string
      suggestion?: SuggestionPick
      translation?: ReplyTranslationRecord
      attachmentIds?: string[]
    }) => {
      if (elsewhere && !isNote) {
        // Records history; sends nothing. The person carried it already.
        return api.post<{ data: Message }>(`conversations/${activeId}/delivered`, {
          body,
          transport,
          // Kept with the message so a manager can still tell a model drafted
          // it after it left here by hand.
          is_ai_generated: agentAnswer !== null,
        })
      }

      return api.post<{ data: Message; notice?: string | null }>(
        `conversations/${activeId}/${isNote ? 'notes' : 'messages'}`,
        {
          body,
          ...suggestion,
          ...(translation !== undefined && !isNote ? { translation } : {}),
          ...(attachmentIds.length > 0 ? { attachment_ids: attachmentIds } : {}),
        },
      )
    },
    onSuccess: (result, { suggestion }) => {
      // One of the agent's suggestions, sent from the composer after "Use".
      if (suggestion?.picked_index != null) offerLearning(result?.data)
      // The words went and a file did not: said at once, not only on the file.
      const notice = result !== undefined && 'notice' in result ? result.notice : null
      if (typeof notice === 'string' && notice !== '' && result?.data?.attachments?.some((file) => file.failure_reason !== null)) {
        toast(notice)
      }
      composerFiles.clear()
      setDraft('')
      setAgentAnswer(null)
      setCopied(false)
      setPicked(null)
      setReplyPreview(null)
      refreshThread()
      // A reply that went puts away the drafts from before it: the agent's
      // held replies and suggestions. A note changes nothing.
      clearDraftsAfterSend(queryClient, activeId, result?.data)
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
  const threadTranslation: ThreadTranslation | null = conversation?.translation ?? null
  // Round 11: a WhatsApp thread's 24-hour window. Closed, only templates and notes can go.
  const waWindow = useWhatsAppWindow(whatsapp ? conversation : undefined, send, thread)
  const waClosed = waWindow?.open === false
  // ...and one opened here from a link moves to the WhatsApp Inbox.
  useOpenInWhatsAppInbox(!whatsapp && searchParams.get('conversation') === conversation?.id ? conversation : undefined)

  // --- Round 8: guest sidebar, attention pills, offers for the stay --------
  const guestThread = activeId !== null && conversation?.participant_type === 'guest'
  const guestPanel = useGuestSidebar(session?.user.id)
  const sidebarOpen = guestThread && guestPanel.open
  // What this person chose to always see in the header, and whether chats
  // start with the agent's held replies folded away (Settings > Display).
  const inboxDisplay = useInboxDisplay()
  const heldReplies = useHeldRepliesHidden(session?.user.id, activeId, inboxDisplay.hideHeldReplies)
  // The thread's reasons for the header's pills, read in the queue only, and
  // the payout when the header is to show it; the sidebar reads the same
  // query (one request).
  const guestContext = useQuery(
    guestContextQuery(
      activeId,
      filter === 'needs_attention' || (guestThread && inboxDisplay.headerDetails.includes('money')),
    ),
  )
  const headerContext = guestContext.data?.data.conversation_id === activeId ? guestContext.data.data : undefined
  const attentionReasons =
    filter === 'needs_attention' && guestContext.data?.data.conversation_id === activeId
      ? guestContext.data.data.attention
      : null
  // An offer is written in the guest's language when this chat is translated.
  const offerLanguage =
    threadTranslation?.target_language != null && threadTranslation.guest_language != null
      ? threadTranslation.guest_language
      : 'en'
  function reviewChangeRequest() {
    setNoticesHiddenFor(null)
    if (guestPanel.overlay) guestPanel.close()
    window.requestAnimationFrame(() => {
      const notices = document.getElementById('inbox-notices')
      ;(notices?.querySelector('.change-requests') ?? notices)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' })
    })
  }
  // -------------------------------------------------------------------------

  /*
   * The guest's language, when it is not the one the inbox reads in and a
   * reply can be translated into it. Null otherwise, and the composer offers
   * nothing.
   */
  const replyLanguage =
    threadTranslation !== null &&
    threadTranslation.available &&
    threadTranslation.guest_language !== null &&
    threadTranslation.target_language !== null &&
    threadTranslation.guest_language !== threadTranslation.target_language
      ? {
          code: threadTranslation.guest_language,
          name: threadTranslation.guest_language_name ?? threadTranslation.guest_language.toUpperCase(),
          from: threadTranslation.target_language_name ?? threadTranslation.target_language,
        }
      : null
  const translating =
    replyLanguage !== null && activeId !== null && sendTranslated[activeId] === true && !isNote && !elsewhere
  const previewing = translating && replyPreview !== null && replyPreview.conversationId === activeId

  // Translates what the person wrote; sends nothing. The preview does that,
  // after they have read it.
  const translateReply = useMutation({
    mutationFn: (text: string) =>
      api.post<{ data: ReplyTranslation | null; reason: string | null }>(`conversations/${activeId}/translate-reply`, {
        text,
        language: replyLanguage?.code,
      }),
    onSuccess: (result, text) => {
      if (result.data !== null && activeId !== null) {
        setReplyPreview({ ...result.data, conversationId: activeId, original: text, machine: result.data.text })
      }
    },
  })
  const translationProblem = !translating
    ? null
    : translateReply.error !== null
      ? 'Translation unavailable. Please try again shortly.'
      : translateReply.data?.data === null
        ? (translateReply.data.reason ?? 'Translation unavailable.')
        : null

  /** Send, or schedule, the translation the person has read, keeping what they wrote. */
  function sendPreview() {
    if (replyPreview === null) return
    const translation: ReplyTranslationRecord = {
      original: replyPreview.original,
      source_language: replyPreview.source_language,
      target_language: replyPreview.target_language,
      provider: replyPreview.provider,
      edited: replyPreview.text.trim() !== replyPreview.machine.trim(),
    }
    if (scheduling) schedule.mutate({ body: replyPreview.text, translation })
    else send.mutate({ body: replyPreview.text, suggestion: composerPick(), translation, attachmentIds: composerFiles.ready })
  }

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
   * The thread as drawn: a held reply dismissed with its X never is, and the
   * others are folded away while this chat hides them (its own choice, else
   * the account's). Only what is drawn changes; the suggestions, the
   * learning prompt and the flags read the whole thread as before.
   */
  const heldCount = messages.filter(isHeldReply).length
  const shownMessages = messages.filter(
    (message) => message.held_draft?.dismissed !== true && !(heldReplies.hidden && isHeldReply(message)),
  )
  const listRoom = conversations.find((row) => row.id === activeId)?.room

  /** The X on a held reply: off the thread at once, then read again. */
  function heldReplyDismissed(note: Message) {
    queryClient.setQueryData<{ data: Conversation }>(['conversation', activeId ?? ''], (current) =>
      current === undefined
        ? current
        : {
            ...current,
            data: {
              ...current.data,
              messages: (current.data.messages ?? []).map((message) => (message.id === note.id ? { ...message, ...note } : message)),
            },
          },
    )
    refreshThread()
  }

  // The thread's tags, and which of them have words in it to mark and go to.
  const flags = useMemo(() => threadFlags(conversation), [conversation])
  // How many marks each tag has in the thread: its chip counts through them.
  const marked = useMemo(() => flagCounts(conversation?.messages ?? [], flags), [conversation?.messages, flags])

  /*
   * After a person sends a draft the agent wrote, ask whether there is
   * anything for it to learn. Only for those who may change the property's
   * knowledge base, and only for a reply the channel did not refuse; the
   * prompt itself stays away when the server has nothing to suggest.
   */
  function offerLearning(sent: Message | undefined) {
    if (sent === undefined || activeId === null || sent.status === 'failed') return
    if (!can('properties.update') || conversation?.property_id == null) return
    setLearnFrom({ conversationId: activeId, messageId: sent.id })
  }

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
        canSendDirect={!elsewhere && !waClosed}
        onUse={(index, text) => takeSuggestion(shownSuggestions.id, index, text)}
        onSent={(sent) => {
          setPicked(null)
          refreshThread()
          clearDraftsAfterSend(queryClient, activeId, sent)
          offerLearning(sent)
        }}
      />
    )
  }

  return (
    // Fills the window below the top bar: the list and the thread stretch to
    // its bottom and scroll inside, instead of the page scrolling.
    <div className={`inbox-page fill-page${selectedId !== null ? ' inbox-page--reading' : ''}`}>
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

      <div className="page-header inbox-page__header">
        <div className="inbox-page__title">
          <h1>{whatsapp ? 'WhatsApp Inbox' : 'Inbox'}</h1>
          <span className="page-header__subtitle">
            {total !== undefined ? `${total} conversation(s)` : 'Loading…'}
          </span>
        </div>

        <div className="inbox-page__actions">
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

          <button
            type="button"
            className={filtersOpen ? 'btn btn--sm' : 'btn btn--ghost btn--sm'}
            aria-expanded={filtersOpen}
            aria-controls={filtersOpen ? 'inbox-filters' : undefined}
            onClick={() => setFiltersOpen((open) => !open)}
          >
            <SlidersHorizontal size={15} aria-hidden /> Filters
            {activeFilters > 0 && <span className="inbox__count">{activeFilters}</span>}
          </button>
          {/* Round 11: neither is about WhatsApp, whose own templates are Meta's. */}
          {!whatsapp && (
            <Link
              to="/inbox/scheduled-templates"
              className="btn btn--ghost btn--sm"
              aria-label="Scheduled templates"
              title="Scheduled templates"
            >
              <CalendarClock size={15} aria-hidden /> <span className="inbox-page__long-label">Scheduled templates</span>
            </Link>
          )}
          {can('messages.send') && !whatsapp && (
            <button type="button" className="btn btn--primary btn--sm" onClick={newThread.create}>
              <Plus size={15} aria-hidden /> New conversation
            </button>
          )}
        </div>
      </div>

      {strip}

      {/* What to show and what it is about: one row that scrolls sideways. */}
      <div className="inbox__chips">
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
                {option.value === 'needs_attention' && <NewBadge feature="needs-attention" />}
                {typeof count === 'number' && count > 0 && (
                  <span
                    className={
                      option.value === 'needs_help' || option.value === 'needs_attention'
                        ? 'inbox__count inbox__count--alert'
                        : 'inbox__count'
                    }
                  >
                    {count}
                  </span>
                )}
              </button>
            )
          })}
        </div>

        <span className="inbox__chips-divider" aria-hidden="true" />
        <div className="inbox__filters" role="group" aria-label="Stay">
          <button
            type="button"
            aria-pressed={hosting}
            className={hosting ? 'btn btn--sm' : 'btn btn--ghost btn--sm'}
            title="Only guests staying right now: checked in and not yet checked out"
            onClick={() => {
              setView({ hosting: hosting ? null : '1' })
              setSelectedId(null)
            }}
          >
            <BedDouble size={14} aria-hidden /> Currently hosting
            <NewBadge feature="inbox-currently-hosting" />
          </button>
        </div>

        <span className="inbox__chips-divider" aria-hidden="true" />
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

      </div>

      {filtersOpen && (
        <div className="inbox__view" id="inbox-filters" role="group" aria-label="Filters">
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
      )}

      <div className="inbox">
        <ThreadList
          conversations={conversations}
          activeId={activeId}
          onSelect={setSelectedId}
          isLoading={list.isLoading}
          error={list.error}
          term={term}
          total={total}
          hasNextPage={list.hasNextPage}
          isFetchingNextPage={list.isFetchingNextPage}
          fetchNextPage={list.fetchNextPage}
        />

        <section
          className={
            sidebarOpen
              ? `inbox__thread card ${guestPanel.overlay ? 'inbox__thread--drawer' : 'inbox__thread--context'}`
              : 'inbox__thread card'
          }
        >
          {activeId === null ? (
            <div className="empty">
              <div className="empty__title">No conversation selected</div>
            </div>
          ) : (
            <QueryState isLoading={thread.isLoading} error={thread.error}>
              {/*
                Who and which booking, in two short lines, with what can be
                done about it to the right: the conversation gets the room.
              */}
              <header className="inbox__thread-header">
                <div className="inbox__thread-title">
                  {/* On a phone the thread has the screen to itself: this is the way back. */}
                  <button
                    type="button"
                    className="btn btn--ghost btn--sm inbox__back"
                    aria-label="Back to conversations"
                    onClick={() => setSelectedId(null)}
                  >
                    <ArrowLeft size={16} aria-hidden />
                  </button>
                  <span className="strong truncate" title={conversation?.title}>
                    {conversation?.title}
                  </span>
                  {/* In the "Needs attention" queue: why this one is there. */}
                  <AttentionPills
                    reasons={attentionReasons}
                    timeZone={conversation?.property?.timezone}
                    className="attention-pills--header"
                  />
                  {/* The property's agent, glowing while it answers this guest. */}
                  {conversation?.participant_type === 'guest' && (
                    <ThreadAgentChip
                      agent={conversation.property?.agent}
                      active={conversation.agent_active}
                      reason={conversation.agent_state_reason}
                    />
                  )}
                  {conversation?.reservation != null && ENQUIRIES.includes(conversation.reservation.status) && (
                    <Chip label={conversation.reservation.status_label} colour="sky" />
                  )}
                  {/* Open is the usual state; only another one is worth the room. */}
                  {conversation?.status !== undefined && conversation.status !== 'open' && (
                    <Chip label={conversation.status} colour="slate" />
                  )}
                </div>
                <div className="inbox__thread-actions">
                  {activeId !== null && conversation?.participant_type === 'guest' && (
                    <BotStatusButton conversationId={activeId} timeZone={conversation.property?.timezone ?? null} />
                  )}
                  {/*
                    The agent's held replies in this chat, folded away or shown
                    again. Only where there are some: elsewhere it would do nothing.
                  */}
                  {heldCount > 0 && (
                    <button
                      type="button"
                      className={heldReplies.hidden ? 'btn btn--sm held-replies-toggle' : 'btn btn--ghost btn--sm held-replies-toggle'}
                      aria-pressed={heldReplies.hidden}
                      aria-label="Hide held replies"
                      title={
                        heldReplies.hidden
                          ? `${heldCount === 1 ? '1 held reply is' : `${heldCount} held replies are`} hidden in this chat. Show them`
                          : 'Hide the replies the agent held back in this chat'
                      }
                      onClick={heldReplies.toggle}
                    >
                      <EyeOff size={14} aria-hidden /> <span className="inbox-page__long-label">Held replies</span>
                      {heldReplies.hidden && <span className="inbox__count">{heldCount}</span>}
                      <NewBadge feature="inbox-held-replies" />
                    </button>
                  )}
                  {/* For as long as Channex can take an offer, card or no card. */}
                  {activeId !== null &&
                    !whatsapp &&
                    conversation?.reservation?.inquiry_answer?.can_offer === true &&
                    can('messages.send') && (
                      <SpecialOfferButton
                        reservationId={conversation.reservation.id}
                        conversationId={activeId}
                        currency={conversation.reservation.currency ?? ''}
                      />
                    )}
                  {conversation?.airbnb_link != null && <OpenOnAirbnb link={conversation.airbnb_link} short />}
                  {conversation?.reservation_id != null && can('reservations.view') && (
                    <button
                      type="button"
                      className="btn btn--ghost btn--sm"
                      aria-label="Adjust reservation"
                      title="Adjust reservation"
                      onClick={() => setAdjusting(conversation.reservation_id)}
                    >
                      <CalendarClock size={14} aria-hidden /> Adjust
                    </button>
                  )}
                  {/*
                    Logging what a guest said somewhere else. Reading the inbox
                    is enough for this: it is data entry about something that
                    already happened, not an act of reaching a guest.
                  */}
                  {/* Round 11: a WhatsApp message is never somewhere else. */}
                  {!whatsapp && (
                    <button
                      type="button"
                      className={logging ? 'btn btn--sm' : 'btn btn--ghost btn--sm'}
                      aria-label="Log a message the guest sent elsewhere"
                      title="Log a message the guest sent elsewhere"
                      aria-expanded={logging}
                      onClick={() => setLogging((open) => !open)}
                    >
                      <MessageSquarePlus size={14} aria-hidden /> Log a message
                    </button>
                  )}
                  {guestThread && <GuestDetailsToggle open={guestPanel.open} onToggle={guestPanel.toggle} />}
                </div>
                {/*
                  The booking in one line: the essentials, and the details this
                  person chose to always see. In the line that opens the guest
                  sidebar while it is closed (below), so it is said once.
                */}
                {conversation !== undefined && (sidebarOpen || conversation.participant_type !== 'guest') && (
                  <div className="small faint inbox__thread-meta">
                    <ThreadHeaderDetails
                      conversation={conversation}
                      stay={stayData}
                      context={headerContext}
                      room={listRoom}
                      details={inboxDisplay.headerDetails}
                    />
                  </div>
                )}
                {/*
                  Why the thread is filed where it is, in words staff can check;
                  a chip whose words are marked in the thread brings them into
                  view. The hand-over's reason is said in full at the end of
                  the thread, so here it is the chip alone.
                */}
                {flags.length > 0 && (
                  <div key={activeId} className="row wrap inbox__topics" aria-label="What this conversation is about">
                    {flags.map((flag) => (
                      <span key={flag.key} className="row small">
                        <FlagChip
                          flag={flag}
                          marked={marked.has(flag.key)}
                          count={marked.get(flag.key)}
                          elsewhere={pointsElsewhere(conversation?.messages ?? [], flag)}
                          onLoad={() => queryClient.refetchQueries({ queryKey: ['conversation', activeId] })}
                        />
                        {flag.key !== NEEDS_HELP && flag.reason !== null && (
                          <span className="faint">{flag.reason}</span>
                        )}
                      </span>
                    ))}
                    {marked.size > 0 && <FlagLegend flags={flags.filter((flag) => marked.has(flag.key))} />}
                    {marked.size > 0 && <NewBadge feature="flag-highlights" />}
                  </div>
                )}

                {/*
                  The booking in one line and "Translate this chat". It never
                  unfolds (round 9): pressing it opens the guest sidebar, where
                  the details are, so the conversation keeps its height.
                */}
                {activeId !== null && conversation?.participant_type === 'guest' && !sidebarOpen && (
                  <ReservationPanel
                    conversationId={activeId}
                    stay={stayData}
                    loading={stay.isLoading}
                    translation={threadTranslation}
                    onOpenDetails={guestPanel.toggle}
                    onTranslationChanged={refreshThread}
                    hasBooking={conversation.reservation_id != null}
                    summary={
                      <ThreadHeaderDetails
                        conversation={conversation}
                        stay={stayData}
                        context={headerContext}
                        room={listRoom}
                        details={inboxDisplay.headerDetails}
                      />
                    }
                  />
                )}
              </header>

              {activeId !== null && conversation?.participant_type === 'guest' && (
                <AgentPauseBar
                  conversationId={activeId}
                  pause={conversation.agent_pause}
                  agentName={conversation.property?.agent?.name ?? null}
                  guestName={conversation.guest?.first_name ?? null}
                  timeZone={conversation.property?.timezone ?? null}
                  canPause={can('messages.send')}
                  canResume={can('messages.send') && can('properties.update')}
                />
              )}

              {adjusting !== null && <AdjustReservation reservationId={adjusting} onClose={() => setAdjusting(null)} />}

              {/* Inbox tools (round 7): other listings free for the guest's dates. */}
              {activeId !== null && suggestingFor === activeId && (
                <SuggestListingDialog
                  conversationId={activeId}
                  stay={stayData}
                  onInsert={can('messages.send') ? insertIntoReply : null}
                  onClose={() => setSuggestingFor(null)}
                />
              )}

              {/*
                Remounted per conversation, so each one opens at its latest
                message; and again once chosen, because on a phone the first
                conversation is drawn while hidden behind the list, where it
                has no height to scroll.
              */}
              <div key={selectedId ?? `first:${activeId ?? ''}`} ref={stickToBottom} className="inbox__messages">
                {shownMessages.map((message) => (
                  <Fragment key={message.id}>
                    <MessageBubble
                      message={message}
                      flags={flags}
                      translation={threadTranslation}
                      propertyId={conversation?.property_id ?? null}
                      timeZone={conversation?.property?.timezone ?? null}
                      agentName={conversation?.property?.agent?.name ?? null}
                      onTeach={setTeaching}
                      draftActions={
                        activeId !== null && message.held_draft !== undefined
                          ? {
                              conversationId: activeId,
                              canSend: can('messages.send'),
                              canSendDirect: !elsewhere && !waClosed,
                              onSent: (sent) => {
                                refreshThread()
                                // A person answered: the suggested replies go too,
                                // and any other draft from before the reply.
                                clearDraftsAfterSend(queryClient, activeId, sent, message.id)
                                offerLearning(sent)
                              },
                              onChanged: refreshThread,
                              onDismissed: heldReplyDismissed,
                            }
                          : null
                      }
                    />
                    {suggestionsUnder === message.id && suggestionCards('message')}
                    {learnFrom !== null &&
                      learnFrom.conversationId === activeId &&
                      learnFrom.messageId === message.id &&
                      conversation?.property_id != null &&
                      can('properties.update') && (
                        <LearningPrompt
                          conversationId={learnFrom.conversationId}
                          messageId={learnFrom.messageId}
                          propertyId={conversation.property_id}
                          onDone={() => setLearnFrom(null)}
                        />
                      )}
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

                {/* Queued for later than three days: listed, in the same scroll. */}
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
                  What needs deciding about this conversation: an inquiry to
                  answer, a change request, a room to choose, a hand-off and the
                  replies drafted for it. At the end of the conversation, where a
                  reply is written, and scrolling with it: the thread has one
                  scrolling area, never one inside another. Its bar folds it
                  away; empty, it takes no room at all.
                */}
                <div className="inbox__notices">
                  <div className="inbox__notices-bar">
                    <span className="small faint">To act on</span>
                    <button
                      type="button"
                      className="btn btn--ghost btn--sm"
                      aria-label={noticesHidden ? 'Show notices' : 'Hide notices'}
                      aria-expanded={!noticesHidden}
                      aria-controls="inbox-notices"
                      onClick={() => setNoticesHiddenFor(noticesHidden ? null : activeId)}
                    >
                      {noticesHidden ? 'Show' : 'Hide'}
                    </button>
                  </div>
                  <div className="inbox__notices-body" id="inbox-notices" hidden={noticesHidden}>
                    {/* An Airbnb inquiry nobody has answered yet: pre-approve,
                        after confirming. Gone once it is pre-approved. */}
                    {activeId !== null &&
                      !whatsapp &&
                      conversation?.reservation?.inquiry_answer != null &&
                      inquiryAwaitsAnswer(conversation.reservation) && (
                        <InquiryAnswer
                          reservationId={conversation.reservation.id}
                          conversationId={activeId}
                          state={conversation.reservation.inquiry_answer}
                          canSend={can('messages.send')}
                          agentName={conversation.property?.agent?.name ?? null}
                        />
                      )}

                    {/* A guest's own change request, to accept or decline after confirming. */}
                    {conversation?.reservation_id != null && can('reservations.view') && (
                      <AlterationRequests reservationId={conversation.reservation_id} variant="thread" />
                    )}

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

                    {/* An Airbnb guest who has left, waiting for our review of them. */}
                    {activeId !== null && (
                      <GuestReviewCard
                        key={activeId}
                        state={conversation?.pending_guest_review}
                        timeZone={conversation?.property?.timezone ?? null}
                      />
                    )}

                    {suggestionsUnder === null && suggestionCards('banner')}

                    {/* Inbox tools (round 7): the listing asked about is taken for these dates. */}
                    {activeId !== null && stayData?.requested.checked === true && stayData.requested.available === false && (
                      <SuggestListingNotice stay={stayData} onOpen={() => setSuggestingFor(activeId)} />
                    )}
                  </div>
                </div>
              </div>

              {logging && (
                <div className="inbox__log">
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
                </div>
              )}

              {/* Round 11: WhatsApp's 24-hour window, and its templates. */}
              {waWindow !== null && activeId !== null && (
                <WhatsAppWindowNotice
                  state={waWindow}
                  conversationId={activeId}
                  canSend={can('messages.send')}
                  onSent={(sent) => {
                    refreshThread()
                    clearDraftsAfterSend(queryClient, activeId, sent)
                  }}
                />
              )}

              {can('messages.send') && (
                <form
                  className={`inbox__composer${dropping ? ' inbox__composer--dropping' : ''}`}
                  onSubmit={(event) => {
                    event.preventDefault()
                    if (previewing) return
                    // Round 11: WhatsApp takes only templates while its window is closed.
                    if (waClosed && !isNote) return
                    if (composerFiles.blocked !== null || composerFiles.uploading) return
                    if (draft.trim() === '' && composerFiles.ready.length === 0) return
                    if (!isNote && hasUnfilledPlaceholders(draft)) return
                    // Translated first and shown; never sent from here. Files
                    // alone have no words to translate, so they simply go.
                    if (translating && draft.trim() !== '') translateReply.mutate(draft)
                    else if (scheduling && !isNote && !elsewhere) schedule.mutate({ body: draft })
                    else send.mutate({ body: draft, suggestion: composerPick(), attachmentIds: composerFiles.ready })
                  }}
                  // A photo dragged from the desktop onto the composer is attached.
                  onDragOver={(event) => {
                    if (!Array.from(event.dataTransfer.types).includes('Files')) return
                    event.preventDefault()
                    event.dataTransfer.dropEffect = 'copy'
                    if (!dropping) setDropping(true)
                  }}
                  onDragLeave={(event) => {
                    if (!event.currentTarget.contains(event.relatedTarget as Node | null)) setDropping(false)
                  }}
                  onDrop={(event) => {
                    const dropped = Array.from(event.dataTransfer.files)
                    setDropping(false)
                    if (dropped.length === 0) return
                    event.preventDefault()
                    composerFiles.add(dropped)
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

                  {/* The translation, to read and send; the person's own words wait behind it. */}
                  {waClosed && !isNote ? (
                    <WhatsAppClosedComposer draft={draft} />
                  ) : previewing && replyPreview !== null ? (
                    <TranslationPreview
                      preview={replyPreview}
                      confirmLabel={scheduling ? `Schedule in ${replyPreview.target_language_name}` : `Send in ${replyPreview.target_language_name}`}
                      pending={send.isPending || schedule.isPending}
                      canConfirm={!scheduling || scheduleChoice !== null}
                      onChange={(text) => setReplyPreview({ ...replyPreview, text })}
                      onBack={() => {
                        setReplyPreview(null)
                        composer.current?.focus()
                      }}
                      onConfirm={sendPreview}
                    />
                  ) : (
                  <>
                  <textarea
                    ref={composer}
                    rows={2}
                    value={draft}
                    placeholder={
                      isNote
                        ? 'A note for colleagues…'
                        : translating && replyLanguage !== null
                          ? `Write in ${replyLanguage.from}. You will see it in ${replyLanguage.name} before it goes.`
                          : 'Reply to the guest…'
                    }
                    // A screenshot pasted in is attached; pasted words stay words.
                    onPaste={(event) => {
                      const pasted = Array.from(event.clipboardData.files)
                      if (pasted.length === 0) return
                      if (event.clipboardData.getData('text/plain') === '') event.preventDefault()
                      composerFiles.add(pasted)
                    }}
                    onChange={(event) => {
                      setDraft(event.target.value)
                      // Edited by hand, so it is no longer the agent's words.
                      if (agentAnswer !== null) setAgentAnswer(null)
                      setCopied(false)
                    }}
                  />

                  {translationProblem !== null && (
                    <div className="small faint mt-1 reply-translation__problem" role="status">
                      {translationProblem}
                    </div>
                  )}

                  {!isNote && askAgent.data?.data === null && (
                    <div className="small faint mt-1">{askAgent.data.reason}</div>
                  )}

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

                  <PendingFiles files={composerFiles} />
                  {/* Round 8: what a snippet could not fill in for this booking, and why. */}
                  {!isNote && activeId !== null && (
                    <UnfilledVariables conversationId={activeId} draft={draft} composer={composer} />
                  )}

                  {/* Two short rows: what to do with the text, then what kind of message it is. */}
                  <div className="row row--between wrap mt-2">
                    <div className="row">
                      {!isNote && (
                        <button
                          type="button"
                          className="btn btn--sm"
                          onClick={() => askAgent.mutate()}
                          disabled={askAgent.isPending}
                          title="Ask the agent to draft a reply"
                        >
                          <Bot size={14} aria-hidden />{' '}
                          {/* Round 8: on a narrow composer only the icon shows, so the row stays one line. */}
                          <span className="composer-tool__text composer-tool__text--ask">
                            {askAgent.isPending ? 'Drafting…' : 'Ask the agent'}
                          </span>
                        </button>
                      )}
                      <AttachButton files={composerFiles} disabled={thread.data === undefined} />
                      {/* Round 8: a quick reply or template, filled in for this booking; never sent from here. */}
                      {!isNote && activeId !== null && <SnippetPicker conversationId={activeId} onInsert={insertIntoReply} />}
                      {/* Inbox tools (round 7): put a booking link or another listing into the reply. */}
                      {!isNote && conversation?.participant_type === 'guest' && (
                        <>
                          <BookingLinkTools stay={stayData} loading={stay.isLoading} onInsert={insertIntoReply} />
                          {activeId !== null && <SuggestListingButton onOpen={() => setSuggestingFor(activeId)} />}
                          {activeId !== null && conversation?.reservation_id != null && can('messages.send') && !sidebarOpen && (
                            <StayUpsellButton conversationId={activeId} language={offerLanguage} onInsert={insertIntoReply} />
                          )}
                        </>
                      )}
                    </div>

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
                          title={scheduling ? 'Send now instead' : 'Schedule this message'}
                          onClick={() => setScheduling((on) => !on)}
                        >
                          <CalendarClock size={14} aria-hidden />{' '}
                          <span className="composer-tool__text composer-tool__text--narrow">
                            {scheduling ? 'Send now instead' : 'Schedule'}
                          </span>
                        </button>
                      )}

                      <button
                        type="submit"
                        className="btn"
                        disabled={
                          send.isPending ||
                          schedule.isPending ||
                          translateReply.isPending ||
                          (draft.trim() === '' && composerFiles.ready.length === 0) ||
                          composerFiles.uploading ||
                          composerFiles.blocked !== null ||
                          (!isNote && hasUnfilledPlaceholders(draft)) ||
                          (scheduling && !isNote && !elsewhere && !translating && scheduleChoice === null)
                        }
                      >
                        {send.isPending || schedule.isPending
                          ? 'Saving…'
                          : translateReply.isPending
                            ? 'Translating…'
                            : isNote
                              ? 'Add note'
                              : elsewhere
                                ? 'Record as sent'
                                : translating && replyLanguage !== null && draft.trim() !== ''
                                  ? `Translate to ${replyLanguage.name}`
                                  : scheduling
                                    ? 'Schedule message'
                                    : 'Send'}
                      </button>
                    </div>
                  </div>
                  </>
                  )}

                  {scheduling && !isNote && !elsewhere && !waClosed && activeId !== null && (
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

                  <div className="row wrap mt-2 inbox__composer-options">
                    <label className="row small">
                      <input type="checkbox" checked={isNote} onChange={(event) => setIsNote(event.target.checked)} />
                      {/* Said plainly on the control itself, because the
                          consequence of getting it wrong is a private remark
                          reaching a guest. */}
                      Internal note — the guest never sees this
                    </label>

                    {!isNote && !whatsapp && (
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
                    )}

                    {!isNote && elsewhere && <TransportPicker value={transport} onChange={setTransport} />}

                    {/*
                      Offered only where it would help: a model is there to
                      translate, and the guest last wrote in another language.
                      Nothing is sent in translation that nobody read.
                    */}
                    {replyLanguage !== null && activeId !== null && !isNote && !elsewhere && (
                      <label className="row small reply-translation__switch">
                        <input
                          type="checkbox"
                          role="switch"
                          className="switch"
                          checked={sendTranslated[activeId] === true}
                          onChange={(event) => {
                            const on = event.target.checked
                            setSendTranslated((current) => ({ ...current, [activeId]: on }))
                            if (!on) setReplyPreview(null)
                            translateReply.reset()
                          }}
                        />
                        Write in {replyLanguage.from}, send in {replyLanguage.name}
                      </label>
                    )}
                  </div>
                </form>
              )}
            </QueryState>
          )}
          {/* Round 8: the guest beside the conversation, last so it takes width, never height. */}
          {activeId !== null && sidebarOpen && (
            <GuestSidebar
              conversationId={activeId}
              state={guestPanel}
              stay={stayData}
              translation={threadTranslation}
              onTranslationChanged={refreshThread}
              onReviewChange={reviewChangeRequest}
              offerLanguage={offerLanguage}
              onInsert={can('messages.send') ? insertIntoReply : null}
              contact={conversation?.guest ?? null}
            />
          )}
        </section>
      </div>
    </div>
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
  flags,
  translation,
  propertyId,
  timeZone,
  agentName,
  onTeach,
  draftActions,
}: {
  message: Message
  /** The thread's tags, whose words in this message are marked. */
  flags: Flag[]
  /** How the thread's guest messages are translated, if at all. */
  translation: ThreadTranslation | null
  propertyId: string | null
  /** The property's clock, which the thread's times are read on. */
  timeZone: string | null

  /** The property agent's own name, for a bot message that carries none. */
  agentName: string | null
  /** Opens the knowledge editor with this question already in it. */
  onTeach: (question: string) => void
  /** For a note that keeps a held draft: what sending or discarding it needs. */
  draftActions: {
    conversationId: string
    canSend: boolean
    canSendDirect: boolean
    onSent: (sent: Message) => void
    onChanged: () => void
    onDismissed: (note: Message) => void
  } | null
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

  const draft = message.held_draft
  const className = message.is_internal_note
    ? `bubble bubble--note${draft?.state === 'discarded' ? ' bubble--draft-discarded' : ''}`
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

      {/* A held draft is drawn as one, with its buttons; any other message as its words. */}
      {draft !== undefined && draftActions !== null ? (
        <HeldDraftCard
          key={`${message.id}:${draft.state}`}
          conversationId={draftActions.conversationId}
          note={message}
          draft={draft}
          canSend={draftActions.canSend}
          canSendDirect={draftActions.canSendDirect}
          timeZone={timeZone}
          onSent={draftActions.onSent}
          onChanged={draftActions.onChanged}
          onDismissed={draftActions.onDismissed}
        />
      ) : (
        (message.body !== '' || (message.attachments ?? []).length === 0) && (
          <MessageText message={message} flags={flags} thread={translation} />
        )
      )}

      {/* Photos and files: as thumbnails and chips, never as the channel's link. */}
      {(message.attachments ?? []).length > 0 && <MessageAttachments attachments={message.attachments ?? []} />}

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

