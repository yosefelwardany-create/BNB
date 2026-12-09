<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Agents\Enums\AgentCapability;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Changing an agent's brief on somebody's behalf, by whichever road.
 *
 * There are two roads now: the settings form, which saves one property's whole
 * brief, and the hub's switches, which flip one common setting on several
 * agents at once. Both come through here so the permission checks, the
 * go-live stamp on automatic replies and the audit row cannot drift apart. A
 * second copy of these rules would drift, and the drift would be silent and in
 * the direction of sending more.
 *
 * The writing itself stays in {@see AgentBriefStore}: merging into the
 * settings column, stamping `automatic_replies_since`, and saving through the
 * model so the change lands in the audit trail.
 */
class AgentSettings
{
    /**
     * The settings that may be switched on several agents at once.
     *
     * Only plain on/off switches stored on the brief itself. Anything with a
     * second half — which subjects, which provider, a URL — needs a person to
     * look at each property, and the learning switch lives in its own table
     * behind its own permission, so it is deliberately not here.
     */
    public const SWITCHES = [
        'enabled' => 'The agent itself',
        'automatic_guest_replies' => 'Automatic replies',
    ];

    public function __construct(
        private readonly AgentBriefStore $briefs,
        private readonly AccessControl $access,
    ) {}

    /**
     * Save brief changes as this person, with the checks every road shares.
     *
     * @param  array<string, mixed>  $changes  Validated top-level brief keys.
     *
     * @throws AuthorizationException
     */
    public function update(User $user, Property $property, array $changes): AgentBrief
    {
        Gate::forUser($user)->authorize('update', $property);

        // Automatic replies send messages nobody reads first, so whoever turns
        // them on must be somebody who could send those messages by hand.
        if (filter_var($changes['automatic_guest_replies'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && ! $this->access->allows($user, 'messages.send', $property->organization_id)) {
            throw new AuthorizationException('Turning on automatic replies needs permission to send messages.');
        }

        return $this->briefs->save($property, $changes);
    }

    /**
     * Flip one common switch, or say plainly why not.
     *
     * Refuses wherever saving the same thing from the settings form would be
     * refused or would quietly do nothing, so a switch that reports "on" is a
     * switch that works. Never sends a message and never touches any other
     * setting: turning automatic replies on here does not grant the agent
     * permission to send, it asks for that to have been granted already.
     *
     * @return array{ok: bool, changed: bool, reason: string|null}
     */
    public function switch(User $user, Property $property, string $setting, bool $value): array
    {
        $refusal = $this->refusal($user, $property, $setting, $value);

        if ($refusal !== null) {
            return ['ok' => false, 'changed' => false, 'reason' => $refusal];
        }

        if ($this->current($this->briefs->for($property), $setting) === $value) {
            return ['ok' => true, 'changed' => false, 'reason' => $value ? 'Already on.' : 'Already off.'];
        }

        try {
            $this->update($user, $property, [$setting => $value]);
        } catch (AuthorizationException $e) {
            // Checked above already; kept so a rule added to update() later
            // reports per agent instead of failing the whole batch.
            return ['ok' => false, 'changed' => false, 'reason' => $e->getMessage()];
        }

        return ['ok' => true, 'changed' => true, 'reason' => null];
    }

    /**
     * Why this switch may not be flipped on this agent, in words for the screen.
     */
    public function refusal(User $user, Property $property, string $setting, bool $value): ?string
    {
        if (! array_key_exists($setting, self::SWITCHES)) {
            return 'That setting cannot be switched from here.';
        }

        if (! Gate::forUser($user)->allows('update', $property)) {
            return 'You may not change this property’s agent.';
        }

        if ($setting !== 'automatic_guest_replies' || ! $value) {
            return null;
        }

        if (! $this->access->allows($user, 'messages.send', $property->organization_id)) {
            return 'Turning on automatic replies needs permission to send messages.';
        }

        $brief = $this->briefs->for($property);

        /*
         * The settings form will not offer automatic replies on an agent that is
         * off, or save them usefully without a subject or the right to send: the
         * reply job reads all three and does nothing without them. Saying so
         * here is better than a switch that reads "on" and never replies.
         */
        if (! $brief->enabled) {
            return 'The agent is off. Turn it on first: automatic replies only run while it is on.';
        }

        if ($brief->autoSend === []) {
            return 'No subject is chosen for it to answer on its own. Choose at least one in its settings first.';
        }

        if (! in_array(AgentCapability::SendMessage->value, $brief->mayDo, true)) {
            return sprintf(
                'It is not allowed to send messages. Tick “%s” in what it may do first.',
                AgentCapability::SendMessage->label(),
            );
        }

        return null;
    }

    private function current(AgentBrief $brief, string $setting): bool
    {
        return match ($setting) {
            'enabled' => $brief->enabled,
            'automatic_guest_replies' => $brief->automaticGuestReplies,
            default => false,
        };
    }
}
