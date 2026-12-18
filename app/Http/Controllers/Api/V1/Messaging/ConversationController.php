<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Agents\Models\ReplySuggestion;
use App\Domain\Agents\Services\AgentOnDuty;
use App\Domain\Agents\Services\BotReplyDiagnosis;
use App\Domain\Agents\Services\HeldDrafts;
use App\Domain\Agents\Services\ReplySuggestions;
use App\Domain\Channels\Services\ChannelMessageImporter;
use App\Domain\Channels\Support\GoLive;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Models\MessageTemplate;
use App\Domain\Messaging\Models\SavedReply;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Services\Handoffs;
use App\Domain\Messaging\Services\MessageAttachments;
use App\Domain\Messaging\Services\MessageTranslations;
use App\Domain\Messaging\Services\RoomlessConversations;
use App\Domain\Messaging\Support\AttachmentTypes;
use App\Domain\Messaging\Support\AttentionQueue;
use App\Domain\Messaging\Support\ThreadTopics;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Services\AccessControl;
use App\Domain\WhatsApp\Services\WhatsAppWindow;
use App\Domain\WhatsApp\Support\WhatsApp;
use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationListResource;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The unified inbox.
 *
 * The default listing is "what needs me": open threads, guests waiting
 * longest first. That ordering is the product's opinion about what an inbox is
 * for, and it is expressed here rather than left to each client to reinvent.
 */
class ConversationController extends Controller
{
    public function __construct(
        private readonly ConversationService $conversations,
        private readonly AccessControl $access,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Conversation::class);

        // Only the columns a row shows: the list used to carry each
        // property's whole description and agent set-up, fifty times over.
        // The agent's face and name are read out of the settings column in
        // the query, so the rest of it (a Hostex calendar, the brief) never
        // leaves the database. One query per relation, whatever the page
        // size.
        $query = $this->visible()->with([
            'guest:id,organization_id,first_name,last_name,display_name,email,phone,language',
            'owner',
            'property' => fn ($property) => $property
                ->select(['id', 'organization_id', 'name', 'internal_name', 'timezone'])
                ->selectRaw("settings->'agent'->>'bot_name' AS agent_bot_name")
                ->selectRaw("settings->'agent'->>'bot_avatar' AS agent_bot_avatar")
                ->selectRaw("settings->'agent'->>'bot_avatar_url' AS agent_bot_avatar_url")
                ->selectRaw("settings->'agent'->>'enabled' AS agent_enabled")
                // And what says whether it is answering the guest on its own.
                ->tap(fn ($query) => AgentOnDuty::selectSettings($query)),
            // The room: the booking's, else the one the thread is on.
            'listing:id,organization_id,name',
            'reservation:id,organization_id,listing_id,confirmation_code,source,external_reservation_id,external_confirmation_code,status,check_in_date,check_out_date',
            'reservation.listing:id,organization_id,name',
            'assignee',
        ]);

        // Every conversation unless a filter narrows it: "needs reply" is a
        // view staff choose, not the only one there is.
        $filter = $request->string('filter', 'all')->toString();
        // "Needs attention": urgent threads first, each with why (round 8).
        $attention = $filter === AttentionQueue::FILTER ? new AttentionQueue(GoLive::at()) : null;

        match (true) {
            $filter === 'all' => null,
            $attention !== null => $attention->filter($query),
            $filter === 'unread' => $query->unread(),
            $filter === 'awaiting_reply' => $query->inbox()->awaitingReply(),
            $filter === 'needs_help' => $query->needsHuman(),
            $filter === 'mine' => $query->inbox()->assignedTo($this->currentUser()->getKey()),
            $filter === 'unassigned' => $query->inbox()->whereNull('assigned_to_id'),
            $filter === 'archived' => $query->whereIn('status', [Conversation::STATUS_ARCHIVED, Conversation::STATUS_CLOSED]),
            // What a thread is about, among threads still in play: a claim
            // settled and filed away no longer needs anyone.
            $filter === 'inquiry' => $query->notFiled()->inquiries(),
            in_array($filter, ThreadTopics::keys(), true) => $query->notFiled()->withTopic($filter),
            default => $query->inbox(),
        };

        if ($request->filled('property_id')) {
            $query->where('property_id', $request->string('property_id')->toString());
        }

        // A range of days of last activity, read on the account's clock. In
        // UTC for the query: a bound time is written without its zone.
        $zone = $this->organizationTimezone();

        // "Currently hosting": only guests staying right now, on each
        // property's own day. A narrowing rather than a view, so it combines
        // with any filter above (unread, needs reply, a topic), the property,
        // the days and the search.
        if ($request->boolean('hosting')) {
            $query->currentlyHosting(now(), $zone);
        }

        if ($request->filled('from')) {
            $query->where('last_message_at', '>=', CarbonImmutable::parse($request->string('from')->toString(), $zone)->startOfDay()->utc());
        }

        if ($request->filled('to')) {
            $query->where('last_message_at', '<', CarbonImmutable::parse($request->string('to')->toString(), $zone)->startOfDay()->addDay()->utc());
        }

        if ($request->filled('reservation_id')) {
            $query->where('reservation_id', $request->string('reservation_id')->toString());
        }

        if ($request->filled('guest_id')) {
            $query->where('guest_id', $request->string('guest_id')->toString());
        }

        if ($request->filled('search')) {
            $raw = trim($request->string('search')->toString());
            $term = '%'.addcslashes($raw, '%_\\').'%';
            $digits = preg_replace('/\D+/', '', $raw) ?? '';

            // A guest by name, email or phone; a booking by its code; or the
            // words of the thread itself.
            $query->where(function ($q) use ($term, $digits): void {
                $q->where('subject', 'ilike', $term)
                    ->orWhere('last_message_preview', 'ilike', $term)
                    ->orWhereHas('guest', function ($guest) use ($term, $digits): void {
                        $guest->whereRaw("concat_ws(' ', first_name, last_name) ilike ?", [$term])
                            ->orWhere('email', 'ilike', $term)
                            ->orWhere('phone', 'ilike', $term)
                            ->when(strlen($digits) >= 4, fn ($phone) => $phone->orWhereRaw(
                                "regexp_replace(coalesce(phone, ''), '[^0-9]', '', 'g') like ?",
                                ['%'.$digits.'%'],
                            ));
                    })
                    ->orWhereHas('reservation', fn ($booking) => $booking
                        ->where('confirmation_code', 'ilike', $term)
                        ->orWhere('external_confirmation_code', 'ilike', $term));
            });
        }

        // Newest activity on top, like the Airbnb inbox, whatever has been
        // read or answered. Waiting longest and unread first are views staff
        // choose. The id settles ties so pages never repeat or skip a row.
        match ($attention !== null ? AttentionQueue::FILTER : $request->string('sort', 'recent')->toString()) {
            AttentionQueue::FILTER => $attention?->withReasons($query),
            'oldest' => $query->orderBy('last_message_at')->orderBy('id'),
            'waiting' => $query
                ->orderByRaw('CASE WHEN last_outbound_at IS NULL OR last_inbound_at > last_outbound_at THEN 0 ELSE 1 END')
                ->orderByRaw('last_inbound_at ASC NULLS LAST')
                ->orderByDesc('last_message_at')
                ->orderByDesc('id'),
            'unread' => $query
                ->orderByRaw('CASE WHEN unread_count > 0 THEN 0 ELSE 1 END')
                ->orderByDesc('last_message_at')
                ->orderByDesc('id'),
            default => $query->orderByRaw('last_message_at DESC NULLS LAST')->orderByDesc('id'),
        };

        $page = $query->paginate($this->perPage());

        // Whether each row's agent is answering its guest, for the whole page
        // at once rather than a query per row.
        $request->attributes->set(AgentOnDuty::REQUEST_KEY, app(AgentOnDuty::class)->forList($page->getCollection()));

        return ConversationListResource::collection($page);
    }

    /**
     * Conversations this person may read: a general enquiry attached to no
     * property is visible to anyone who can read the inbox; anything about a
     * property only to those who may see that property.
     *
     * @return Builder<Conversation>
     */
    /**
     * @param  list<string>|null|false  $restricted  the member's property
     *                                               restrictions when already looked up, false to look them up
     */
    private function visible(array|null|false $restricted = false): Builder
    {
        $query = Conversation::query();
        $restricted = $restricted === false ? $this->access->restrictedPropertyIds($this->currentUser()) : $restricted;

        // WhatsApp's threads live in the WhatsApp Inbox: asked for by name
        // (`channel=whatsapp`), else left out of the Inbox and its counts.
        $channel = request()->query('channel');

        if (is_string($channel) && $channel !== '') {
            $query->where('channel', $channel);
        } else {
            $query->where(fn ($q) => $q->whereNull('channel')->orWhere('channel', '!=', WhatsApp::CHANNEL));
        }

        if ($restricted !== null) {
            $query->where(function ($q) use ($restricted): void {
                $q->whereNull('property_id')->orWhereIn('property_id', $restricted);
            });
        }

        return $query;
    }

    /** The account's own clock, for date filters typed as days. */
    private function organizationTimezone(): string
    {
        $zone = $this->organization()->timezone ?? 'UTC';

        return in_array($zone, timezone_identifiers_list(), true) ? $zone : 'UTC';
    }

    /**
     * Counts for the inbox's own navigation, in one call.
     */
    public function summary(): JsonResponse
    {
        $this->authorize('viewAny', Conversation::class);

        $userId = $this->currentUser()->getKey();
        $count = fn (Builder $query) => $query->toBase()->selectRaw('count(*)');
        // Looked up once for all eight numbers, not once per number.
        $restricted = $this->access->restrictedPropertyIds($this->currentUser());
        $visible = fn (): Builder => $this->visible($restricted);
        $goLive = GoLive::at();

        /*
         * One statement, one round trip. The whole app polls this for the
         * inbox badge, and the database is far enough away that eight
         * separate counts took most of a second. Each number is still built
         * from the same scopes the list uses, so the two cannot disagree.
         */
        $row = DB::query()
            ->selectSub($count($visible()), 'all')
            ->selectSub($count($visible()->inbox()), 'inbox')
            ->selectSub($count($visible()->unread()), 'unread')
            ->selectSub($count($visible()->inbox()->awaitingReply()), 'awaiting_reply')
            ->selectSub($count($visible()->inbox()->assignedTo($userId)), 'mine')
            ->selectSub($count($visible()->inbox()->whereNull('assigned_to_id')), 'unassigned')
            // Handed to a person by the agent and not yet answered: the
            // badge on the inbox.
            ->selectSub($count($visible()->needsHuman()), 'needs_help')
            // What threads still in play are about, from the classifier.
            ->selectSub($count($visible()->notFiled()->inquiries()), 'inquiry')
            ->selectSub($count($visible()->notFiled()->withTopic(ThreadTopics::MONEY_CLAIM)), ThreadTopics::MONEY_CLAIM)
            ->selectSub($count($visible()->notFiled()->withTopic(ThreadTopics::COMPLAINT)), ThreadTopics::COMPLAINT)
            ->selectSub($count($visible()->notFiled()->withTopic(ThreadTopics::CHECK_IN_ISSUE)), ThreadTopics::CHECK_IN_ISSUE)
            ->selectSub($count($visible()->notFiled()->withTopic(ThreadTopics::CHANGE_REQUEST)), ThreadTopics::CHANGE_REQUEST)
            ->selectSub($count($visible()->notFiled()->withTopic(ThreadTopics::REVIEW_RISK)), ThreadTopics::REVIEW_RISK)
            // The dashboard's "needs immediate staff intervention".
            ->selectSub($count($visible()->needsAttention($goLive)), 'attention')
            // The inbox's "Needs attention" queue (round 8), wider than the above.
            ->selectSub($count((new AttentionQueue($goLive))->filter($visible())), AttentionQueue::FILTER)
            // The number an operations manager actually watches: how long
            // the guest who has waited longest has been waiting.
            ->selectSub($visible()->inbox()->awaitingReply()->toBase()->selectRaw('min(last_inbound_at)'), 'oldest_waiting')
            ->first();

        $oldest = $row->oldest_waiting === null ? null : CarbonImmutable::parse($row->oldest_waiting);

        return response()->json([
            'data' => [
                'all' => (int) $row->all,
                'inbox' => (int) $row->inbox,
                'unread' => (int) $row->unread,
                'awaiting_reply' => (int) $row->awaiting_reply,
                'mine' => (int) $row->mine,
                'unassigned' => (int) $row->unassigned,
                'needs_help' => (int) $row->needs_help,
                'inquiry' => (int) $row->inquiry,
                ThreadTopics::MONEY_CLAIM => (int) $row->{ThreadTopics::MONEY_CLAIM},
                ThreadTopics::COMPLAINT => (int) $row->{ThreadTopics::COMPLAINT},
                ThreadTopics::CHECK_IN_ISSUE => (int) $row->{ThreadTopics::CHECK_IN_ISSUE},
                ThreadTopics::CHANGE_REQUEST => (int) $row->{ThreadTopics::CHANGE_REQUEST},
                ThreadTopics::REVIEW_RISK => (int) $row->{ThreadTopics::REVIEW_RISK},
                'attention' => (int) $row->attention,
                AttentionQueue::FILTER => (int) $row->{AttentionQueue::FILTER},
                'longest_wait_minutes' => $oldest === null ? null : (int) $oldest->diffInMinutes(now()),
            ],
        ]);
    }

    /**
     * The conversations that need a person now, longest waiting first: the
     * dashboard's "Stopped by bots / needs immediate staff intervention".
     * The count is the summary's `attention`, polled with the inbox badge.
     */
    public function attention(): JsonResponse
    {
        $this->authorize('viewAny', Conversation::class);

        $rows = $this->visible()
            ->needsAttention(GoLive::at())
            ->with(['property:id,name', 'guest:id,display_name', 'reservation:id,confirmation_code'])
            ->orderByRaw('COALESCE(needs_human_at, last_inbound_at) ASC')
            ->limit(20)
            ->get();

        // What the bot did with each handed-over thread's latest guest
        // message, read in one query for the twenty rows.
        $replies = $rows->isEmpty() ? collect() : Message::query()
            ->whereIn('conversation_id', $rows->modelKeys())
            ->where('direction', Message::INBOUND)
            ->whereNotNull('metadata->automatic_reply')
            ->orderByRaw('COALESCE(sent_at, created_at) DESC')
            ->get(['id', 'conversation_id', 'metadata', 'sent_at', 'created_at'])
            ->unique('conversation_id')
            ->mapWithKeys(fn (Message $message): array => [$message->conversation_id => $message->metadata['automatic_reply']['status'] ?? null]);

        $now = CarbonImmutable::now();

        return response()->json([
            'data' => $rows->map(function (Conversation $conversation) use ($replies, $now): array {
                $topics = $conversation->topics ?? [];
                [$kind, $label] = match (true) {
                    isset($conversation->metadata[ChannelMessageImporter::NEEDS_ROOM]) => ['needs_room', 'Room not known'],
                    $conversation->needs_human_at !== null && $replies->get($conversation->getKey()) === 'held' => ['held', 'Bot held its reply'],
                    $conversation->needs_human_at !== null && $replies->get($conversation->getKey()) === 'failed' => ['failed', 'Bot could not send'],
                    $conversation->needs_human_at !== null => ['handed_over', 'Handed to staff'],
                    in_array(ThreadTopics::MONEY_CLAIM, $topics, true) => ['money_claim', 'Money claim, unanswered'],
                    default => ['complaint', 'Complaint, unanswered'],
                };
                $since = $conversation->needs_human_at ?? $conversation->last_inbound_at;
                $topicReason = $kind === 'money_claim' || $kind === 'complaint'
                    ? ($conversation->topic_reasons[$kind] ?? null)
                    : null;

                return [
                    'id' => $conversation->getKey(),
                    'kind' => $kind,
                    'label' => $label,
                    'reason' => $conversation->needs_human_reason ?? $topicReason,
                    'guest' => $conversation->displayTitle(),
                    'property' => $conversation->property?->name,
                    'waiting_since' => $since?->toIso8601String(),
                    'minutes_waiting' => $since === null ? null : (int) $since->diffInMinutes($now),
                ];
            })->values(),
        ]);
    }

    public function show(Conversation $conversation): ConversationResource
    {
        $this->authorize('view', $conversation);

        // Opening a thread clears its unread marker. Reading is not replying,
        // so the response clock is untouched.
        $this->conversations->markRead($conversation);

        // Its recent guest messages that are in another language and have no
        // translation yet are queued, not waited for: the thread shows them
        // as written, says how many are pending, and asks again shortly.
        app(MessageTranslations::class)->queueForThread($conversation);

        return new ConversationResource($conversation->load([
            'guest', 'property', 'reservation', 'assignee', 'messages.user', 'messages.files',
            // Who paused the agent for this guest, and who let it back in.
            'agentPausedBy', 'agentResumedBy',
        ]));
    }

    /**
     * Open a thread, or return the one that already exists for a reservation.
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Conversation::class);

        $data = $request->validate([
            'reservation_id' => ['sometimes', 'nullable', 'string', 'exists:reservations,id'],
            'guest_id' => ['sometimes', 'nullable', 'string', 'exists:guests,id'],
            'owner_id' => ['sometimes', 'nullable', 'string', 'exists:owners,id'],
            'property_id' => ['sometimes', 'nullable', 'string', 'exists:properties,id'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'participant_type' => ['sometimes', Rule::in(['guest', 'owner', 'vendor', 'internal'])],
        ]);

        if (isset($data['reservation_id'])) {
            $reservation = Reservation::query()->findOrFail($data['reservation_id']);

            $conversation = $this->conversations->forReservation($reservation);

            return response()->json([
                'data' => (new ConversationResource($conversation->load(['guest', 'property'])))->resolve(),
            ], $conversation->wasRecentlyCreated ? 201 : 200);
        }

        $conversation = $this->conversations->open($data);

        return (new ConversationResource($conversation))->response()->setStatusCode(201);
    }

    /**
     * Reply to the other party.
     */
    public function sendMessage(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('send', $conversation);

        $data = $request->validate([
            'body' => ['required_without_all:template_id,attachment_ids', 'nullable', 'string', 'max:20000'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'template_id' => ['sometimes', 'nullable', 'string', 'exists:message_templates,id', 'prohibits:attachment_ids'],
            'saved_reply_id' => ['sometimes', 'nullable', 'string', 'exists:saved_replies,id'],
            'transport' => ['sometimes', 'nullable', 'string', 'max:24'],
            // Files uploaded for this reply ({@see MessageAttachmentController::store()}),
            // by id. Never a link or a path: those were once accepted here
            // and handed to the transports as they were.
            'attachment_ids' => ['sometimes', 'array', 'max:'.AttachmentTypes::MAX_FILES],
            'attachment_ids.*' => ['string', 'max:26'],
            // Sent with the agent's suggestions on screen: which ones, and
            // which of the three was picked (none, if the person wrote their
            // own). Recorded once the send has an outcome.
            'suggestion_id' => ['sometimes', 'nullable', 'string', 'max:26'],
            'picked_index' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.(ReplySuggestion::COUNT - 1)],
            // The reply the agent held, sent as it stands or as edited. Claimed
            // before the send so it goes once, and marked with the outcome.
            'held_draft_id' => ['sometimes', 'nullable', 'string', 'max:26', 'prohibits:template_id'],
            // Sent in the guest's language: `body` is the translation the
            // person read (and perhaps edited) before confirming; this keeps
            // what they wrote. Recorded, never re-translated here.
            'translation' => ['sometimes', 'nullable', 'array', 'prohibits:template_id'],
            'translation.original' => ['required_with:translation', 'string', 'max:20000'],
            'translation.source_language' => ['required_with:translation', 'string', 'max:12'],
            'translation.target_language' => ['required_with:translation', 'string', 'max:12'],
            'translation.provider' => ['sometimes', 'nullable', 'string', 'max:40'],
            'translation.edited' => ['sometimes', 'boolean'],
        ]);

        // A WhatsApp thread past its 24-hour window takes only a template:
        // refused before a held draft or the suggestions are touched.
        app(WhatsAppWindow::class)->assertOpen($conversation);

        $translated = isset($data['translation'])
            ? MessageTranslations::sentRecord($data['translation'], (string) $this->currentUser()->getKey())
            : null;

        $files = $this->filesFor($conversation, $data['attachment_ids'] ?? [], 'reply');
        $suggestion = isset($data['template_id']) ? null : $this->suggestionFor($conversation, $data);
        $drafts = app(HeldDrafts::class);
        $held = isset($data['held_draft_id'])
            ? $drafts->claim($conversation, (string) $data['held_draft_id'], $this->currentUser())
            : null;

        if (isset($data['template_id'])) {
            $template = MessageTemplate::query()->findOrFail($data['template_id']);

            $message = $this->conversations->sendTemplate($conversation, $template);
        } else {
            if (isset($data['saved_reply_id'])) {
                SavedReply::query()->find($data['saved_reply_id'])?->recordUse();
            }

            // Who approved words a model wrote, and whether they changed
            // them. Nothing about how it travels.
            $provenance = $held === null ? [] : $drafts->provenance($held, (string) ($data['body'] ?? ''), $this->currentUser());

            // The suggestions it was sent from, so that the drafts put away
            // once it goes leave these for the send to mark as used.
            if ($suggestion !== null) {
                $provenance['metadata'] = ($provenance['metadata'] ?? []) + ['reply_suggestion_id' => $suggestion->getKey()];
            }

            if ($translated !== null) {
                $provenance['metadata'] = ($provenance['metadata'] ?? []) + ['sent_translation' => $translated];
                $provenance['language'] = $translated['target_language'] ?? null;
            }

            try {
                $message = $this->conversations->send($conversation, [
                    'body' => (string) ($data['body'] ?? ''),
                    'subject' => $data['subject'] ?? null,
                    'transport' => $data['transport'] ?? null,
                    'files' => $files,
                    ...$provenance,
                ]);
            } catch (Throwable $exception) {
                if ($held !== null) {
                    $drafts->release($held, $exception);
                }

                if ($suggestion !== null) {
                    app(ReplySuggestions::class)->recordSend($suggestion, $data['picked_index'] ?? null, (string) ($data['body'] ?? ''), null, $exception, $this->currentUser());
                }

                throw $exception;
            }

            // After the outcome is on the message, never before: the record
            // says what happened, not what was meant to.
            if ($suggestion !== null) {
                app(ReplySuggestions::class)->recordSend($suggestion, $data['picked_index'] ?? null, (string) ($data['body'] ?? ''), $message->refresh(), null, $this->currentUser());
            }

            // Sent, or waiting again with the channel's reason: a refused
            // send does not spend the draft.
            if ($held !== null) {
                $held = $drafts->settle($held, $message->refresh(), $this->currentUser());
            }
        }

        $delivery = $message->metadata['delivery'] ?? [];
        $message->load('files');
        $unsent = $message->files->filter(fn (MessageAttachment $file): bool => $file->failure_reason !== null);

        return response()->json([
            'data' => (new MessageResource($message))->resolve(),

            // Said plainly rather than buried in metadata: an operator pressing
            // send deserves to know at once if nothing actually left — or if
            // the words went and a file did not.
            'notice' => ($delivery['simulated'] ?? false)
                ? ($delivery['reason'] ?? 'This message was recorded but not delivered.')
                : ($unsent->isNotEmpty() && $message->status !== 'failed'
                    ? sprintf('The message was sent, but %s did not reach the guest: %s', $unsent->pluck('name')->join(', ', ' and '), $unsent->first()->failure_reason)
                    : null),

            // What the held draft became, when one was sent.
            'held_draft' => $held?->toArray(),
        ], 201);
    }

    /**
     * The suggestions this reply was sent with, if any: this conversation's,
     * still on offer, and with the picked one among them.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function suggestionFor(Conversation $conversation, array $data): ?ReplySuggestion
    {
        if (! isset($data['suggestion_id'])) {
            return null;
        }

        $suggestion = ReplySuggestion::query()
            ->where('conversation_id', $conversation->getKey())
            ->whereKey($data['suggestion_id'])
            ->first();

        if ($suggestion === null) {
            throw ValidationException::withMessages(['suggestion_id' => 'Those suggestions belong to another conversation.']);
        }

        // Already answered from, or put away: the reply goes out as any other
        // would, and is not recorded against them a second time.
        if ($suggestion->status !== ReplySuggestion::STATUS_READY) {
            return null;
        }

        if (isset($data['picked_index']) && ! array_key_exists((int) $data['picked_index'], $suggestion->texts())) {
            throw ValidationException::withMessages(['picked_index' => 'That suggestion is not one of those offered.']);
        }

        return $suggestion;
    }

    /**
     * Add a note visible to colleagues only.
     */
    public function addNote(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('note', $conversation);

        $data = $request->validate([
            'body' => ['required_without:attachment_ids', 'nullable', 'string', 'max:10000'],
            'attachment_ids' => ['sometimes', 'array', 'max:'.AttachmentTypes::MAX_FILES],
            'attachment_ids.*' => ['string', 'max:26'],
        ]);

        $files = $this->filesFor($conversation, $data['attachment_ids'] ?? [], 'note');

        $message = $this->conversations->addNote($conversation, (string) ($data['body'] ?? ''), [], $files);

        return (new MessageResource($message))->response()->setStatusCode(201);
    }

    /**
     * The uploads a reply or note names, checked against what it can carry:
     * a reply only through a transport that takes files, and only its types,
     * refused in the channel's own name otherwise — never sent without them.
     *
     * @param  list<string>  $ids
     * @return Collection<int, MessageAttachment>
     *
     * @throws ValidationException
     */
    private function filesFor(Conversation $conversation, array $ids, string $kind): Collection
    {
        if ($ids === []) {
            return new Collection;
        }

        $attachments = app(MessageAttachments::class);
        $support = $attachments->support($conversation)[$kind];

        if (! $support['allowed']) {
            throw ValidationException::withMessages(['attachment_ids' => (string) $support['reason']]);
        }

        $files = $attachments->waiting($conversation, $ids);
        $refused = $files->reject(fn (MessageAttachment $file): bool => in_array($file->mime_type, $support['types'], true));

        if ($refused->isNotEmpty()) {
            throw ValidationException::withMessages(['attachment_ids' => sprintf(
                'This conversation\'s channel carries %s only, so %s cannot be sent to the guest. Remove it, or attach it to an internal note.',
                $this->typeNames($support['types']),
                $refused->pluck('name')->join(', ', ' and '),
            )]);
        }

        return $files;
    }

    /**
     * "photos (JPEG or PNG) and PDFs", from a list of types.
     *
     * @param  list<string>  $types
     */
    private function typeNames(array $types): string
    {
        $images = array_map(
            fn (string $type): string => mb_strtoupper(mb_substr($type, 6)),
            array_values(array_filter($types, fn (string $type): bool => str_starts_with($type, 'image/'))),
        );
        $parts = [];

        if ($images !== []) {
            $parts[] = 'photos ('.collect($images)->join(', ', ' or ').')';
        }

        if (in_array('application/pdf', $types, true)) {
            $parts[] = 'PDFs';
        }

        return $parts === [] ? 'no files' : implode(' and ', $parts);
    }

    /**
     * Preview a template against this thread without sending it.
     *
     * Rendered by the same code that sends, so what an operator approves is
     * what the guest receives.
     */
    public function previewTemplate(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        $data = $request->validate([
            'template_id' => ['required', 'string', 'exists:message_templates,id'],
        ]);

        $template = MessageTemplate::query()->findOrFail($data['template_id']);

        return response()->json([
            'data' => $this->conversations->renderForConversation($conversation, $template),
        ]);
    }

    public function assign(Request $request, Conversation $conversation): ConversationResource
    {
        $this->authorize('assign', $conversation);

        $data = $request->validate([
            'assigned_to_id' => ['sometimes', 'nullable', 'string', 'exists:users,id'],
            'team_id' => ['sometimes', 'nullable', 'string', 'exists:teams,id'],
        ]);

        $conversation = $this->conversations->assign(
            $conversation,
            $data['assigned_to_id'] ?? null,
            $data['team_id'] ?? null,
        );

        return new ConversationResource($conversation->fresh(['assignee']));
    }

    /**
     * Snooze, archive, close or reopen.
     *
     * Nothing here deletes: an archived thread is still searchable, still
     * attached to its reservation, and reopens the moment the guest writes.
     */
    public function transition(Request $request, Conversation $conversation, string $action): ConversationResource
    {
        $this->authorize('manage', $conversation);

        $conversation = match ($action) {
            'snooze' => $this->conversations->snooze(
                $conversation,
                CarbonImmutable::parse($request->validate([
                    'until' => ['required', 'date', 'after:now'],
                ])['until']),
            ),
            'archive' => $this->conversations->archive($conversation),
            'close' => $this->conversations->close($conversation),
            'reopen' => $this->conversations->reopen($conversation),
            'read' => $this->conversations->markRead($conversation),
            // A person has dealt with what the agent handed over.
            'handled' => app(Handoffs::class)->clear($conversation),
            default => abort(404),
        };

        return new ConversationResource($conversation->fresh());
    }

    /**
     * Why the bot did or did not answer this conversation's latest guest
     * message: the first gate that said no, in plain words. Read-only.
     */
    public function botStatus(Conversation $conversation, BotReplyDiagnosis $diagnosis): JsonResponse
    {
        $this->authorize('view', $conversation);

        return response()->json(['data' => $diagnosis->explain($conversation)]);
    }

    /**
     * Put a conversation that is waiting for its room on one of its
     * property's rooms.
     */
    public function chooseRoom(Request $request, Conversation $conversation, RoomlessConversations $roomless): ConversationResource
    {
        // Where the conversation sits decides what the bot and the booking
        // see, so it takes the permission that reaches a guest.
        $this->authorize('send', $conversation);

        $data = $request->validate(['listing_id' => ['required', 'string']]);

        return new ConversationResource($roomless->choose($conversation, $data['listing_id'])->load(['guest', 'property', 'reservation', 'assignee']));
    }
}
