<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Services\AttachmentReadings;
use App\Domain\Messaging\Services\AttachmentTickets;
use App\Domain\Messaging\Services\MessageAttachments;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskPriority;
use App\Domain\Operations\Models\Task;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What the agent saw in a conversation's photos and files, and the tickets
 * raised from them.
 *
 * Reading the list is reading the thread (`messages.view` and the
 * conversation's own policy, so a restricted member sees only their
 * properties' threads). It is two plain queries: nothing here asks a model
 * while a person looks at a thread.
 *
 * "Read again" queues the reading in the background and needs
 * `messages.send`, like asking for suggestions again: it is the first step of
 * answering a guest, and it costs a model request. A ticket needs
 * `tasks.create` and goes through the Operations task service; a second
 * click on the same file answers with the ticket that exists.
 */
class AttachmentInsightController extends Controller
{
    public function __construct(
        private readonly MessageAttachments $attachments,
        private readonly AttachmentReadings $readings,
        private readonly AttachmentTickets $tickets,
    ) {}

    public function index(Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        return response()->json(['data' => $this->readings->insights($conversation)]);
    }

    public function read(Conversation $conversation, string $attachment): JsonResponse
    {
        $this->authorize('send', $conversation);

        $entry = $this->attachments->find($conversation, $attachment);

        abort_if($entry === null, 404);

        $reading = $this->readings->requestRead($conversation, $entry, $this->currentUser());

        return response()->json(['data' => $this->readings->present($reading)], 202);
    }

    public function ticket(Request $request, Conversation $conversation, string $attachment): JsonResponse
    {
        $this->authorize('view', $conversation);
        $this->authorize('create', Task::class);

        $data = $request->validate([
            'kind' => ['required', Rule::in([TaskKind::Maintenance->value, TaskKind::Cleaning->value])],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'priority' => ['sometimes', 'nullable', Rule::enum(TaskPriority::class)],
            'unit_id' => ['sometimes', 'nullable', 'string', 'exists:units,id'],
        ]);

        $entry = $this->attachments->find($conversation, $attachment);

        abort_if($entry === null, 404);

        $result = $this->tickets->create($conversation, $entry, $data, $this->currentUser());

        return response()->json([
            'data' => [
                ...AttachmentReadings::ticket($result['link']),
                'created' => $result['created'],
                'photo_attached' => $result['photo_attached'],
                'photo_note' => $result['photo_note'],
            ],
        ], $result['created'] ? 201 : 200);
    }
}
