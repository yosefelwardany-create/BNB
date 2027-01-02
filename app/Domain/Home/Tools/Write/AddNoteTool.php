<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Home\Data\ActionDraft;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Services\HomeThreads;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Users\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** An internal note on a conversation. Guests never see one. */
class AddNoteTool extends OnAConversation
{
    public function __construct(HomeThreads $threads, private readonly ConversationService $conversations)
    {
        parent::__construct($threads);
    }

    public static function key(): string
    {
        return 'add_note';
    }

    public function describe(): string
    {
        return 'Leave an internal note on a conversation';
    }

    public function permissions(): array
    {
        return ['messages.view'];
    }

    public function arguments(): array
    {
        return parent::arguments() + ['body' => ['required', 'string', 'min:1', 'max:5000']];
    }

    public function prepare(HomeContext $context, array $arguments): ActionDraft
    {
        $thread = $this->thread($context, $arguments);

        return new ActionDraft(
            title: 'Add a note about '.$thread->displayTitle(),
            effect: 'Adds this internal note, which only your team sees: “'.Str::limit($arguments['body'], 600).'”',
            consequence: HomeAction::RECORD,
            targets: [$this->target($thread, HomeActionTarget::READY, null, $this->state('note', 'One new internal note'))],
            confirmLabel: 'Add the note',
            arguments: ['conversation_id' => $thread->getKey(), 'body' => $arguments['body']],
        );
    }

    public function run(HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome
    {
        $thread = $this->threadOf($target);

        if ($thread === null || ! Gate::forUser($user)->allows('note', $thread)) {
            return TargetOutcome::failed('That conversation is no longer available to you.', again: false);
        }

        $note = $this->conversations->addNote($thread, $action->arguments['body']);

        return TargetOutcome::done('Only your team can see it.', ['message_id' => $note->getKey()]);
    }

    public function undoNote(HomeAction $action): ?string
    {
        return 'A note stays on the conversation once it is written.';
    }
}
