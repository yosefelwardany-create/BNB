<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Agents\Services\HeldDrafts;
use App\Domain\Messaging\Models\Conversation;
use App\Http\Controllers\Controller;
use App\Http\Resources\MessageResource;

/**
 * Putting away a reply the agent held for review.
 *
 * Sending one is the conversation's own send endpoint, with `held_draft_id`:
 * the same path, permission and transport as a typed reply. Discarding takes
 * the same permission, because deciding a draft will not go is part of
 * answering the guest; it sends nothing and deletes nothing — the note stays,
 * marked with who put it away and when.
 */
class HeldDraftController extends Controller
{
    public function __construct(private readonly HeldDrafts $drafts) {}

    public function discard(Conversation $conversation, string $message): MessageResource
    {
        $this->authorize('send', $conversation);

        return new MessageResource($this->drafts->discard($conversation, $message, $this->currentUser()));
    }

    /**
     * The X on a held draft: out of the way for good. A draft still waiting
     * is discarded with it, so it takes the same permission as discarding.
     */
    public function dismiss(Conversation $conversation, string $message): MessageResource
    {
        $this->authorize('send', $conversation);

        return new MessageResource($this->drafts->dismiss($conversation, $message, $this->currentUser()));
    }
}
