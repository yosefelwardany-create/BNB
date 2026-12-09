<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Services;

use App\Domain\Agents\Enums\AgentCapability;
use App\Domain\Agents\Models\AgentAction;
use App\Domain\Agents\Models\AgentActivity;
use App\Domain\Agents\Services\AgentActions;
use App\Domain\Integrations\Contracts\AIProviderInterface;
use App\Domain\Integrations\DataObjects\AIMessageContext;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Reviews\Exceptions\ReviewReplyRefused;
use App\Domain\Reviews\Jobs\ConsiderReviewReply;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Models\ReviewPreference;
use App\Domain\Reviews\Models\ReviewReplySetting;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The bot's replies to guests' reviews.
 *
 * Each property is Off, Draft for approval or Automatic
 * ({@see ReviewReplySetting}); Off is the default and nothing but a person
 * changes it. In both other modes the bot writes a reply. In Draft it always
 * waits for a person. In Automatic it posts on its own only when
 * {@see ReviewIssues} finds nothing wrong with the stay and a live AI wrote
 * the words; anything else waits too, with the reasons on it.
 *
 * Waiting means an {@see AgentAction} of type reply_to_review: the agents'
 * proposal queue, so it is approved, turned down or expires like any other
 * proposal, and the people who can reply to reviews are told it is there.
 *
 * Rules that are not settings:
 *
 *  - a review Airbnb is hiding, or one already answered (here or on the
 *    channel), is never answered by the bot;
 *  - each review is looked at once (`auto_reply_considered_at` is claimed by
 *    a conditional update), so a redelivery or a second worker drafts nothing
 *    twice;
 *  - only reviews left after a person switched the bot on are answered, so
 *    switching it on is not a request to answer a property's history;
 *  - an approval posts exactly the text it stored, and posting goes through
 *    {@see ReviewService::respond()}, which posts a review's reply once.
 */
class ReviewAutoReplies
{
    /** How long a draft waits for a person before it lapses. */
    private const WAIT_DAYS = 14;

    public function __construct(
        private readonly ReviewIssues $issues,
        private readonly ReviewService $reviews,
        private readonly AIProviderRegistry $providers,
        private readonly Notifier $notifier,
    ) {}

    /**
     * The live AI provider the bot drafts with, or null when none is set.
     *
     * The platform default, never a property's own bot endpoint: that is
     * built to answer guests' questions in a conversation, not to write a
     * public reply to a review.
     */
    public static function liveProvider(AIProviderRegistry $providers): ?AIProviderInterface
    {
        try {
            $provider = $providers->default();
        } catch (Throwable) {
            return null;
        }

        return $provider->isLive() && $provider->key() !== 'bot' ? $provider : null;
    }

    /**
     * Offer a review to the bot, in the background, if its property asks for
     * that. Safe to call for any review: everything is checked again when the
     * job runs.
     */
    public function consider(Review $review): void
    {
        if ($this->settingFor($review) !== null) {
            ConsiderReviewReply::dispatch($review->getKey(), $review->organization_id)->afterCommit();
        }
    }

    /**
     * Look at a review once: draft a reply, then post it or queue it.
     *
     * Returns the action it made, or null when there was nothing to do.
     */
    public function handle(Review $review): ?AgentAction
    {
        $review->refresh();
        $setting = $this->settingFor($review);

        if ($setting === null) {
            return null;
        }

        $claimed = Review::query()->whereKey($review->getKey())
            ->whereNull('auto_reply_considered_at')
            ->update(['auto_reply_considered_at' => now()]);

        if ($claimed !== 1) {
            return null;
        }

        $review->refresh();

        $reasons = $this->issues->for($review);
        [$text, $draftReasons] = $this->draft($review, $reasons);
        $reasons = [...$reasons, ...$draftReasons];

        if ($setting->mode === ReviewReplySetting::AUTOMATIC && $reasons === []) {
            return $this->postAlone($review, $text);
        }

        if ($setting->mode === ReviewReplySetting::DRAFT) {
            $reasons[] = ['code' => 'draft_mode', 'label' => 'This property is set to Draft for approval.'];
        }

        return $this->queue($review, $text, $reasons);
    }

    /**
     * A person approves the draft, with the text they are looking at.
     *
     * The text shown is the text posted: an edited draft is stored on the
     * proposal first, while it is still waiting, and the approval then posts
     * what was stored.
     */
    public function approve(Review $review, AgentAction $action, string $text, User $approver): AgentAction
    {
        $this->belongs($review, $action);

        if (! $action->isOpen()) {
            throw new ReviewReplyRefused('That draft is no longer waiting for a decision. It may have been decided already, or run out of time.');
        }

        $arguments = $action->arguments ?? [];

        if (($arguments['reply'] ?? null) !== $text) {
            $edited = AgentAction::query()->whereKey($action->getKey())
                ->where('status', AgentAction::STATUS_PROPOSED)
                ->update(['arguments' => json_encode([
                    ...$arguments,
                    'reply' => $text,
                    '_drafted' => $arguments['_drafted'] ?? ($arguments['reply'] ?? null),
                    '_edited_by' => $approver->getKey(),
                ])]);

            if ($edited !== 1) {
                throw new ReviewReplyRefused('That draft was decided by somebody else just now.');
            }

            $action->refresh();
        }

        return app(AgentActions::class)->approve($action, $approver);
    }

    /**
     * Turn a draft down. The review is left waiting for a reply by hand.
     */
    public function reject(Review $review, AgentAction $action, User $by, ?string $because): AgentAction
    {
        $this->belongs($review, $action);

        return app(AgentActions::class)->reject($action, $by, $because);
    }

    /**
     * Post an approved draft: what {@see AgentActions}
     * runs for a reply_to_review proposal a person approved.
     *
     * Exactly the stored text, through the one method that posts a review's
     * reply once. Anything short of the channel accepting it is thrown, so
     * the proposal is marked failed with the reason.
     */
    public function postApproved(AgentAction $action): string
    {
        $text = $action->arguments['reply'] ?? null;
        $review = Review::query()->find($action->arguments['review_id'] ?? null);

        if (! is_string($text) || trim($text) === '' || $review === null) {
            throw new RuntimeException('The draft or its review is missing, so nothing was posted.');
        }

        $review = $this->reviews->respond($review, $text, $action->approvedBy);

        if ($review->reply_status === Review::REPLY_LOCAL) {
            return sprintf('Saved here only, not on %s, which takes no replies from Habitat.', $review->channelLabel() ?? 'the channel');
        }

        if ($review->reply_status !== Review::REPLY_POSTED || $review->response !== $text) {
            throw new RuntimeException($review->reply_error ?? 'The channel did not accept the reply.');
        }

        return (string) ($review->external_id ?? $review->getKey());
    }

    /**
     * The property's setting, when the bot should look at this review at
     * all; null when it should not.
     */
    private function settingFor(Review $review): ?ReviewReplySetting
    {
        if ($review->direction !== Review::GUEST_TO_HOST
            || $review->status === Review::HIDDEN
            || $review->hidden_on_channel
            || $review->hasResponse()
            || $review->reply_status !== null
            || $review->reply_action_id !== null
            || $review->auto_reply_considered_at !== null
            || $review->submitted_at === null
            || ! ReviewPreference::includes($review->property_id)) {
            return null;
        }

        $setting = ReviewReplySetting::forProperty($review->property_id);

        if ($setting === null || $setting->mode === ReviewReplySetting::OFF || $setting->mode_since === null
            || $review->submitted_at->lt($setting->mode_since)) {
            return null;
        }

        return $setting;
    }

    /**
     * The reply text, and any reason it should wait because of how it was
     * written.
     *
     * With no live AI the draft is a plain template for a person to finish,
     * and it always waits: a template is not an answer to what the guest
     * wrote.
     *
     * @param  list<array{code: string, label: string}>  $issues
     * @return array{0: string, 1: list<array{code: string, label: string}>}
     */
    private function draft(Review $review, array $issues): array
    {
        $provider = self::liveProvider($this->providers);

        if ($provider === null) {
            return [$this->template($review, $issues), [[
                'code' => 'no_live_ai',
                'label' => 'No live AI provider is set up, so this is a template for a person to finish.',
            ]]];
        }

        try {
            $text = trim($provider->draftReply($this->context($review), $this->instruction($review))->text);
        } catch (Throwable $e) {
            return [$this->template($review, $issues), [[
                'code' => 'draft_failed',
                'label' => 'The AI could not write a draft ('.Str::limit($e->getMessage(), 120).'), so this is a template.',
            ]]];
        }

        // An empty answer, or a structured one meant for the operator chat,
        // is not a reply anybody should post.
        if ($text === '' || str_starts_with($text, '{')) {
            return [$this->template($review, $issues), [[
                'code' => 'draft_failed',
                'label' => 'The AI did not write a usable draft, so this is a template.',
            ]]];
        }

        return [$text, []];
    }

    private function context(Review $review): AIMessageContext
    {
        $reservation = $review->reservation;

        return new AIMessageContext(
            messages: [[
                'role' => 'guest',
                'body' => blank($review->public_comment) ? '(The guest left a score and no words.)' : (string) $review->public_comment,
            ]],
            reservation: $reservation === null ? [] : array_filter([
                'check_in' => $reservation->check_in_date?->toDateString(),
                'check_out' => $reservation->check_out_date?->toDateString(),
            ]),
            property: ['name' => $review->property?->name],
            guestName: $this->guestName($review),
        );
    }

    private function instruction(Review $review): string
    {
        return sprintf(
            'This is a public review the guest left on %s after staying at %s%s. Write the host\'s public reply to it: '
            .'two to four sentences, warm and specific to what they wrote, in the language they wrote in, thanking them by first name. '
            .'Do not mention private feedback, money, refunds, discounts, other guests or anything that is not in the review, promise nothing, '
            .'and do not sign it with a name. Answer with the reply text only.',
            $review->channelLabel() ?? 'the booking site',
            $review->property?->name ?? 'the property',
            $review->scoreLabel() === null ? '' : sprintf(', scored %s out of %d', $review->scoreLabel(), (int) $review->rating_scale),
        );
    }

    /**
     * @param  list<array{code: string, label: string}>  $issues
     */
    private function template(Review $review, array $issues): string
    {
        $first = Str::of((string) $this->guestName($review))->trim()->explode(' ')->first();
        $name = blank($first) ? '' : ', '.$first;
        $property = $review->property?->name ?? 'our place';
        $unhappy = collect($issues)->contains(fn (array $reason): bool => in_array($reason['code'], ['low_rating', 'negative_text'], true));

        return $unhappy
            ? "Thank you for your review{$name}, and for telling us about your stay at {$property}. We are sorry it fell short, and we are looking into what you raised."
            : "Thank you for staying at {$property}{$name}, and for taking the time to write this review. We hope to welcome you back.";
    }

    private function guestName(Review $review): ?string
    {
        $name = $review->guest?->first_name ?? $review->guest?->display_name ?? ($review->metadata['reviewer_name'] ?? null);

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    /**
     * Post on the bot's own judgement: Automatic, and nothing wrong found.
     */
    private function postAlone(Review $review, string $text): AgentAction
    {
        $action = $this->record($review, $text, [], autonomous: true);

        try {
            $after = $this->reviews->respond($review, $text, null, byBot: true);
            $posted = $after->reply_status === Review::REPLY_POSTED && $after->response === $text;
            $local = $after->reply_status === Review::REPLY_LOCAL;
            $reason = $after->reply_error;
        } catch (ReviewReplyRefused $e) {
            $posted = $local = false;
            $reason = $e->getMessage();
        }

        $action->forceFill([
            'status' => $posted || $local ? AgentAction::STATUS_EXECUTED : AgentAction::STATUS_FAILED,
            'outcome' => match (true) {
                $posted => sprintf('Posted on %s.', $review->channelLabel() ?? 'the channel'),
                $local => sprintf('Saved here only, not on %s, which takes no replies from Habitat.', $review->channelLabel() ?? 'the channel'),
                default => Str::limit((string) ($reason ?? 'The channel did not accept the reply.'), 1000),
            },
            'external_reference' => $posted ? $review->external_id : null,
            'executed_at' => CarbonImmutable::now(),
        ])->save();

        $this->activity($action, $posted || $local ? 'posted on its own' : 'could not be posted');

        if (! $posted && ! $local) {
            $this->tell($review, $action, 'review.reply_failed', sprintf('The bot could not post its reply to %s', $this->about($review)), (string) $action->outcome, 'high');
        }

        return $action;
    }

    /**
     * Wait for a person, with the reasons on the draft.
     *
     * @param  list<array{code: string, label: string}>  $reasons
     */
    private function queue(Review $review, string $text, array $reasons): AgentAction
    {
        $action = $this->record($review, $text, $reasons, autonomous: false);

        $this->activity($action, 'drafted, waiting for a person');

        $this->tell(
            $review,
            $action,
            'review.reply_waiting',
            sprintf('A reply to %s is waiting for approval', $this->about($review)),
            implode(' ', array_column($reasons, 'label'))."\n\n".Str::limit($text, 220),
            'normal',
        );

        return $action;
    }

    /**
     * @param  list<array{code: string, label: string}>  $reasons
     */
    private function record(Review $review, string $text, array $reasons, bool $autonomous): AgentAction
    {
        $conversationId = $review->reservation_id === null ? null : Conversation::query()
            ->where('reservation_id', $review->reservation_id)
            ->orderByDesc('last_message_at')
            ->value('id');

        $action = AgentAction::query()->create([
            'organization_id' => $review->organization_id,
            'property_id' => $review->property_id,
            'reservation_id' => $review->reservation_id,
            'conversation_id' => $conversationId,
            'capability' => AgentCapability::ReplyToReview,
            'arguments' => array_filter([
                'review_id' => $review->getKey(),
                'reply' => $text,
                'queued_because' => $reasons === [] ? null : implode(' ', array_column($reasons, 'label')),
                '_reasons' => $reasons === [] ? null : $reasons,
            ], static fn (mixed $value): bool => $value !== null),
            'summary' => Str::limit(sprintf('Reply to %s', $this->about($review)), 480),
            'status' => $autonomous ? AgentAction::STATUS_APPROVED : AgentAction::STATUS_PROPOSED,
            'was_autonomous' => $autonomous,
            'expires_at' => $autonomous ? null : CarbonImmutable::now()->addDays(self::WAIT_DAYS),
            'decided_at' => $autonomous ? CarbonImmutable::now() : null,
        ]);

        $review->forceFill(['reply_action_id' => $action->getKey()])->save();

        return $action;
    }

    private function about(Review $review): string
    {
        $guest = $this->guestName($review);
        $score = $review->scoreLabel() === null ? '' : sprintf(' (%s/%d)', $review->scoreLabel(), (int) $review->rating_scale);

        return sprintf(
            '%s review of %s%s',
            $guest === null ? 'a guest\'s' : $guest.'\'s',
            $review->property?->name ?? 'a property',
            $score,
        );
    }

    private function activity(AgentAction $action, string $what): void
    {
        AgentActivity::record([
            'organization_id' => $action->organization_id,
            'property_id' => $action->property_id,
            'reservation_id' => $action->reservation_id,
            'conversation_id' => $action->conversation_id,
            'kind' => $action->status === AgentAction::STATUS_FAILED ? AgentActivity::KIND_FAILED
                : ($action->status === AgentAction::STATUS_PROPOSED ? AgentActivity::KIND_DRAFTED : AgentActivity::KIND_ACTED),
            'summary' => sprintf('%s — %s: %s', $action->capability->label(), $what, $action->summary),
            'detail' => ['action_id' => $action->getKey(), 'capability' => $action->capability->value],
            'is_autonomous' => true,
        ]);
    }

    /**
     * Tell the people who can reply to reviews. Same pattern as the guest
     * agent's hand-offs: in-app, to whoever holds the permission now.
     */
    private function tell(Review $review, AgentAction $action, string $type, string $title, string $body, string $priority): void
    {
        $this->notifier->notifyPermissionHolders(
            organizationId: $review->organization_id,
            permission: 'reviews.respond',
            type: $type,
            title: $title,
            body: trim($body),
            subject: $review,
            url: '/reviews?review='.$review->getKey(),
            priority: $priority,
            icon: 'star',
            data: [
                'review_id' => $review->getKey(),
                'property_id' => $review->property_id,
                'property_name' => $review->property?->name,
                'action_id' => $action->getKey(),
                'reasons' => array_column($action->arguments['_reasons'] ?? [], 'code'),
            ],
        );
    }

    private function belongs(Review $review, AgentAction $action): void
    {
        if ($action->capability !== AgentCapability::ReplyToReview
            || ($action->arguments['review_id'] ?? null) !== $review->getKey()) {
            throw new ReviewReplyRefused('That draft is not for this review.');
        }
    }
}
