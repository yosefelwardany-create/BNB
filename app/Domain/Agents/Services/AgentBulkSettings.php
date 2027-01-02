<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Channels\Services\InquiryAutoApproval;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Exceptions\AdjustmentRefusedException;
use App\Domain\Reviews\Models\ReviewReplySetting;
use App\Domain\Reviews\Services\ReviewReplyModes;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * The hub's switches that are not part of the agent's brief.
 *
 * Three per-property settings people change across several agents at once,
 * each already with its own screen, permission and store:
 *
 *  - `inquiry_preapproval`: the agent pre-approving Airbnb inquiries on its
 *    own ({@see InquiryAutoApproval}), which needs `properties.update` and
 *    `messages.send` like its own route, and only works through Channex;
 *  - `learning`: the agent reviewing finished threads and proposing what to
 *    learn ({@see LearningSchedule}), which needs `agents.manage`;
 *  - `review_replies`: Off, Draft for approval or Automatic for the
 *    property's reviews ({@see ReviewReplyModes}), which needs
 *    `reviews.auto_reply`.
 *
 * Each one goes through the same service its own screen uses, after the same
 * checks, so a switch flipped here is stamped and audited exactly as if it
 * had been flipped there. Each property answers for itself — ok, changed, or
 * why not in plain words — and nothing here sends anything to anybody.
 */
class AgentBulkSettings
{
    public const INQUIRY_PREAPPROVAL = 'inquiry_preapproval';

    public const LEARNING = 'learning';

    public const REVIEW_REPLIES = 'review_replies';

    /** The settings, as the hub names them. */
    public const SETTINGS = [
        self::INQUIRY_PREAPPROVAL => 'Auto-approve inquiries',
        self::LEARNING => 'Learning from finished conversations',
        self::REVIEW_REPLIES => 'Review replies',
    ];

    public function __construct(
        private readonly AccessControl $access,
        private readonly InquiryAutoApproval $preapproval,
        private readonly LearningSchedule $learning,
        private readonly ReviewReplyModes $reviewModes,
    ) {}

    /**
     * Every switch the hub offers, brief switches first, with whether this
     * person may use it at all, so the screen can say so before a click
     * rather than after twenty refusals.
     *
     * @return list<array{key: string, label: string, kind: string, modes?: list<array{key: string, label: string}>, allowed: bool, why_not: string|null}>
     */
    public function describe(User $user): array
    {
        $send = $this->access->allows($user, 'messages.send');
        $update = $this->access->allows($user, 'properties.update');

        $settings = [];

        foreach (AgentSettings::SWITCHES as $key => $label) {
            $settings[] = ['key' => $key, 'label' => $label, 'kind' => 'switch', 'allowed' => $update, 'why_not' => $update ? null : 'Needs permission to change properties.'];
        }

        $settings[] = [
            'key' => self::INQUIRY_PREAPPROVAL,
            'label' => self::SETTINGS[self::INQUIRY_PREAPPROVAL],
            'kind' => 'switch',
            'allowed' => $update && $send,
            'why_not' => $update && $send ? null : 'Needs permission to change properties and to message guests.',
        ];

        $manage = $this->access->allows($user, 'agents.manage');
        $settings[] = [
            'key' => self::LEARNING,
            'label' => self::SETTINGS[self::LEARNING],
            'kind' => 'switch',
            'allowed' => $manage,
            'why_not' => $manage ? null : 'Needs permission to manage agent learning.',
        ];

        $reviews = $this->access->allows($user, 'reviews.auto_reply');
        $settings[] = [
            'key' => self::REVIEW_REPLIES,
            'label' => self::SETTINGS[self::REVIEW_REPLIES],
            'kind' => 'mode',
            'modes' => array_map(
                static fn (string $mode): array => ['key' => $mode, 'label' => ReviewReplyModes::label($mode)],
                ReviewReplySetting::MODES,
            ),
            'allowed' => $reviews,
            'why_not' => $reviews ? null : 'Needs permission to choose how the bot answers reviews.',
        ];

        return $settings;
    }

    /**
     * Change one setting on one agent, or say plainly why not.
     *
     * `$value` is a boolean for a switch and a mode for review replies.
     *
     * @return array{ok: bool, changed: bool, reason: string|null}
     */
    public function apply(User $user, Property $property, string $setting, bool|string $value): array
    {
        return match ($setting) {
            self::INQUIRY_PREAPPROVAL => $this->preapproval($user, $property, (bool) $value),
            self::LEARNING => $this->learning($user, $property, (bool) $value),
            self::REVIEW_REPLIES => $this->reviewReplies($user, $property, (string) $value),
            default => self::refused('That setting cannot be switched from here.'),
        };
    }

    /**
     * Why this person may not make this change to this agent, in plain words,
     * or null when they may. Looks only: a preview asks this, and `apply`
     * asks it again before writing, so the two cannot disagree.
     */
    public function refusal(User $user, Property $property, string $setting, bool|string $value): ?string
    {
        return match ($setting) {
            self::INQUIRY_PREAPPROVAL => $this->preapprovalRefusal($user, $property, (bool) $value),
            self::LEARNING => $this->learningRefusal($user, $property),
            self::REVIEW_REPLIES => $this->reviewRefusal($user, $property, (string) $value),
            default => 'That setting cannot be switched from here.',
        };
    }

    private function preapprovalRefusal(User $user, Property $property, bool $on): ?string
    {
        // The single route's middleware, then its policy check.
        if (! $this->access->allows($user, 'properties.update', $property->organization_id)
            || ! Gate::forUser($user)->allows('update', $property)) {
            return 'You may not change this property’s agent.';
        }

        if (! $this->access->allows($user, 'messages.send', $property->organization_id)) {
            return 'Letting the agent pre-approve inquiries needs permission to message guests.';
        }

        if ($on) {
            $unsupported = $this->preapproval->unsupported($property);

            if ($unsupported !== null) {
                return $unsupported;
            }

            // The setting would save, and do nothing: an agent that is off
            // pre-approves nothing. Its own screen will not offer the switch
            // then either.
            if (! (bool) ($property->settings['agent']['enabled'] ?? false)) {
                return 'The agent is off. Turn it on first: switched off, it pre-approves nothing.';
            }
        }

        return null;
    }

    private function learningRefusal(User $user, Property $property): ?string
    {
        // Its own route: `agents.manage`, then sight of the property.
        if (! Gate::forUser($user)->allows('view', $property)) {
            return 'You may not change this property’s agent.';
        }

        return $this->access->allows($user, 'agents.manage', $property->organization_id)
            ? null
            : 'Switching learning on or off needs permission to manage agent learning.';
    }

    private function reviewRefusal(User $user, Property $property, string $mode): ?string
    {
        if (! in_array($mode, ReviewReplySetting::MODES, true)) {
            return 'That is not a way the bot can answer reviews.';
        }

        // Its own route: `reviews.auto_reply`, then sight of the property.
        if (! Gate::forUser($user)->allows('view', $property)) {
            return 'You may not change this property’s review replies.';
        }

        return $this->access->allows($user, 'reviews.auto_reply', $property->organization_id)
            ? null
            : 'Choosing how the bot answers reviews needs permission to set review replies.';
    }

    /**
     * @return array{ok: bool, changed: bool, reason: string|null}
     */
    private function preapproval(User $user, Property $property, bool $on): array
    {
        $refusal = $this->preapprovalRefusal($user, $property, $on);

        if ($refusal !== null) {
            return self::refused($refusal);
        }

        if ($this->preapproval->enabledFor($property) === $on) {
            return self::unchanged($on ? 'Already on.' : 'Already off.');
        }

        try {
            $this->preapproval->switch($user, $property, $on);
        } catch (AuthorizationException|AdjustmentRefusedException $e) {
            return self::refused($e->getMessage());
        }

        return self::changed();
    }

    /**
     * @return array{ok: bool, changed: bool, reason: string|null}
     */
    private function learning(User $user, Property $property, bool $on): array
    {
        $refusal = $this->learningRefusal($user, $property);

        if ($refusal !== null) {
            return self::refused($refusal);
        }

        if ((bool) $this->learning->settingsFor($property)->enabled === $on) {
            return self::unchanged($on ? 'Already on.' : 'Already off.');
        }

        $this->learning->update($property, $user, ['enabled' => $on]);

        return self::changed();
    }

    /**
     * @return array{ok: bool, changed: bool, reason: string|null}
     */
    private function reviewReplies(User $user, Property $property, string $mode): array
    {
        $refusal = $this->reviewRefusal($user, $property, $mode);

        if ($refusal !== null) {
            return self::refused($refusal);
        }

        if (ReviewReplySetting::modeFor($property->getKey()) === $mode) {
            return self::unchanged('Already '.ReviewReplyModes::label($mode).'.');
        }

        $this->reviewModes->choose($property, $mode, $user);

        return self::changed();
    }

    /**
     * @return array{ok: false, changed: false, reason: string}
     */
    private static function refused(string $reason): array
    {
        return ['ok' => false, 'changed' => false, 'reason' => $reason];
    }

    /**
     * @return array{ok: true, changed: false, reason: string}
     */
    private static function unchanged(string $reason): array
    {
        return ['ok' => true, 'changed' => false, 'reason' => $reason];
    }

    /**
     * @return array{ok: true, changed: true, reason: null}
     */
    private static function changed(): array
    {
        return ['ok' => true, 'changed' => true, 'reason' => null];
    }
}
