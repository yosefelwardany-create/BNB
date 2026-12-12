<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Services\GuestContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * The guest sidebar beside a thread: the guest, the stay, the money, change
 * requests waiting, where the arrival details stand and why the thread needs
 * attention. For whoever may read the thread; money and notes follow their
 * own permissions inside. Reading only: nothing here sends anything.
 */
class GuestContextController extends Controller
{
    public function __construct(private readonly GuestContext $context) {}

    public function show(Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        return response()->json(['data' => $this->context->describe($conversation, $this->currentUser())]);
    }
}
