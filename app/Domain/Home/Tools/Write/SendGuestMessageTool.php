<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Home\Data\ActionDraft;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Services\HomeThreads;
use App\Domain\Home\Support\Blocks;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Users\Models\User;
use App\Domain\WhatsApp\Services\WhatsAppWindow;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The one thing on Home that reaches a guest, and only when somebody asked
 * for exactly that.
 *
 * One guest at a time, word for word as previewed. It is never tried again by
 * itself: a send that broke half way may have arrived, and a second one is
 * worse than an honest "not known".
 */
class SendGuestMessageTool extends OnAConversation
{
    public function __construct(HomeThreads $threads, private readonly ConversationService $conversations, private readonly WhatsAppWindow $window)
    {
        parent::__construct($threads);
    }

    public static function key(): string
    {
        return 'send_guest_message';
    }

    public function describe(): string
    {
        return 'Send a message to one guest, after you read it word for word';
    }

    public function permissions(): array
    {
        return ['messages.view', 'messages.send'];
    }

    public function arguments(): array
    {
        return parent::arguments() + ['body' => ['required', 'string', 'min:1', 'max:5000']];
    }

    public function prepare(HomeContext $context, array $arguments): ActionDraft
    {
        $thread = $this->thread($context, $arguments);
        $guest = $thread->displayTitle();
        $via = $this->via($thread);
        $closed = null;

        try {
            $this->window->assertOpen($thread);
        } catch (ValidationException $e) {
            $closed = $e->getMessage();
        }

        return new ActionDraft(
            title: 'Send a message to '.$guest,
            effect: "Sends exactly this text to {$guest} through {$via}, in your name. It cannot be taken back.",
            consequence: HomeAction::GUEST_MESSAGE,
            targets: [$this->target(
                $thread,
                $closed === null ? HomeActionTarget::READY : HomeActionTarget::INELIGIBLE,
                // Where the conversation stood: a guest who writes again
                // before this goes may have changed the question.
                $this->state($thread->last_inbound_at?->toIso8601String()),
                $this->state('sent', 'One message to this guest'),
                $closed,
            )],
            confirmLabel: 'Send to '.Str::limit($guest, 40),
            arguments: ['conversation_id' => $thread->getKey(), 'body' => $arguments['body']],
            body: "Read it first. Nothing goes to {$guest} until you press send.",
            messagePreview: ['to' => $guest, 'via' => $via, 'body' => $arguments['body']],
        );
    }

    public function current(HomeActionTarget $target, HomeAction $action): mixed
    {
        return $this->threadOf($target)?->last_inbound_at?->toIso8601String();
    }

    public function run(HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome
    {
        $thread = $this->threadOf($target);

        if ($thread === null || ! Gate::forUser($user)->allows('send', $thread)) {
            return TargetOutcome::failed('That conversation is no longer available to you. Nothing was sent.', again: false);
        }

        try {
            $this->window->assertOpen($thread);
        } catch (ValidationException $e) {
            return TargetOutcome::failed($e->getMessage().' Nothing was sent.', again: false);
        }

        try {
            $message = $this->conversations->send($thread, [
                'body' => $action->arguments['body'],
                'user_id' => $user->getKey(),
                'metadata' => ['home_action_id' => $action->getKey()],
            ])->refresh();
        } catch (Throwable $e) {
            report($e);

            return TargetOutcome::unconfirmed('The send stopped before it finished, so whether the guest got it is not known. Check the conversation before writing again.');
        }

        $delivery = $message->metadata['delivery'] ?? [];
        $kept = ['message_id' => $message->getKey()];

        return match (true) {
            $message->status === 'failed' => TargetOutcome::failed('It was not delivered: '.($delivery['reason'] ?? $message->failure_reason ?? 'the channel refused it').'. It is kept in the conversation.', again: false),
            (bool) ($delivery['simulated'] ?? false) => TargetOutcome::unconfirmed('Recorded, and not delivered: '.($delivery['reason'] ?? 'this connection is simulated.'), $kept),
            in_array($message->status, ['delivered', 'read'], true) => TargetOutcome::done('Delivered.', $kept),
            $message->status === 'sent' => TargetOutcome::done('Sent. The channel accepted it; whether it was read is not known.', $kept),
            default => TargetOutcome::unconfirmed('On its way. The channel has not confirmed it yet.', $kept),
        };
    }

    public function undoNote(HomeAction $action): ?string
    {
        return 'A message to a guest cannot be taken back.';
    }

    public function after(HomeAction $action): array
    {
        $target = $action->targets->first();
        $message = $target?->result['message_id'] ?? null;

        return $message === null || $target?->record_id === null ? [] : [
            Blocks::messages($target->record_id, [$message]),
            Blocks::buttons([Blocks::link('Open in the inbox', '/inbox?conversation='.$target->record_id)]),
        ];
    }

    private function via(Conversation $thread): string
    {
        return match (true) {
            $thread->channel === 'whatsapp' => 'WhatsApp',
            $thread->channel !== null && $thread->external_thread_id !== null => ucfirst((string) $thread->channel),
            default => 'email',
        };
    }
}
