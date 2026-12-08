<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\MessageTemplate;
use App\Domain\Messaging\Models\SavedReply;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Services\Handoffs;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationListResource;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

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
        $query = $this->visible()->with([
            'guest:id,organization_id,first_name,last_name,display_name,email,phone,language',
            'owner',
            'property:id,organization_id,name,internal_name',
            'reservation:id,organization_id,confirmation_code,status,check_in_date,check_out_date',
            'assignee',
        ]);

        // Every conversation unless a filter narrows it: "needs reply" is a
        // view staff choose, not the only one there is.
        match ($request->string('filter', 'all')->toString()) {
            'all' => null,
            'unread' => $query->unread(),
            'awaiting_reply' => $query->inbox()->awaitingReply(),
            'needs_help' => $query->needsHuman(),
            'mine' => $query->inbox()->assignedTo($this->currentUser()->getKey()),
            'unassigned' => $query->inbox()->whereNull('assigned_to_id'),
            'archived' => $query->whereIn('status', [Conversation::STATUS_ARCHIVED, Conversation::STATUS_CLOSED]),
            default => $query->inbox(),
        };

        if ($request->filled('property_id')) {
            $query->where('property_id', $request->string('property_id')->toString());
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

        // Guests who have been waiting longest come first. A thread nobody is
        // waiting on sorts by recency instead, which is what "last_inbound_at
        // nulls last" achieves in one pass.
        match ($request->string('sort', 'waiting')->toString()) {
            'recent' => $query->orderByDesc('last_message_at'),
            'oldest' => $query->orderBy('last_message_at'),
            default => $query
                ->orderByRaw('CASE WHEN last_outbound_at IS NULL OR last_inbound_at > last_outbound_at THEN 0 ELSE 1 END')
                ->orderByRaw('last_inbound_at ASC NULLS LAST')
                ->orderByDesc('last_message_at'),
        };

        return ConversationListResource::collection($query->paginate($this->perPage()));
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

        if ($restricted !== null) {
            $query->where(function ($q) use ($restricted): void {
                $q->whereNull('property_id')->orWhereIn('property_id', $restricted);
            });
        }

        return $query;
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
                'longest_wait_minutes' => $oldest === null ? null : (int) $oldest->diffInMinutes(now()),
            ],
        ]);
    }

    public function show(Conversation $conversation): ConversationResource
    {
        $this->authorize('view', $conversation);

        // Opening a thread clears its unread marker. Reading is not replying,
        // so the response clock is untouched.
        $this->conversations->markRead($conversation);

        return new ConversationResource($conversation->load([
            'guest', 'property', 'reservation', 'assignee', 'messages.user',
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
            'body' => ['required_without:template_id', 'nullable', 'string', 'max:20000'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'template_id' => ['sometimes', 'nullable', 'string', 'exists:message_templates,id'],
            'saved_reply_id' => ['sometimes', 'nullable', 'string', 'exists:saved_replies,id'],
            'transport' => ['sometimes', 'nullable', 'string', 'max:24'],
            'attachments' => ['sometimes', 'array'],
        ]);

        if (isset($data['template_id'])) {
            $template = MessageTemplate::query()->findOrFail($data['template_id']);

            $message = $this->conversations->sendTemplate($conversation, $template);
        } else {
            if (isset($data['saved_reply_id'])) {
                SavedReply::query()->find($data['saved_reply_id'])?->recordUse();
            }

            $message = $this->conversations->send($conversation, [
                'body' => $data['body'],
                'subject' => $data['subject'] ?? null,
                'transport' => $data['transport'] ?? null,
                'attachments' => $data['attachments'] ?? null,
            ]);
        }

        $delivery = $message->metadata['delivery'] ?? [];

        return response()->json([
            'data' => (new MessageResource($message))->resolve(),

            // Said plainly rather than buried in metadata: an operator pressing
            // send deserves to know at once if nothing actually left.
            'notice' => ($delivery['simulated'] ?? false)
                ? ($delivery['reason'] ?? 'This message was recorded but not delivered.')
                : null,
        ], 201);
    }

    /**
     * Add a note visible to colleagues only.
     */
    public function addNote(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('note', $conversation);

        $data = $request->validate([
            'body' => ['required', 'string', 'max:10000'],
        ]);

        $message = $this->conversations->addNote($conversation, $data['body']);

        return (new MessageResource($message))->response()->setStatusCode(201);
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
}
