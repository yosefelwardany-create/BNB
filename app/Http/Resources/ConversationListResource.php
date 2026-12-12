<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\AttentionQueue;
use App\Domain\Properties\Models\Property;
use Illuminate\Http\Request;

/**
 * A conversation as one row of the inbox list.
 *
 * The full resource carries the property's whole record — descriptions, agent
 * set-up, address, capacity — and the guest's, with their lifetime value. A
 * row shows a name. Fifty rows of the full thing made the list slow to build
 * and heavy to send; the thread itself still gets everything.
 *
 * @mixin Conversation
 */
class ConversationListResource extends ConversationResource
{
    public function toArray(Request $request): array
    {
        $row = parent::toArray($request);

        $property = $this->relationLoaded('property') ? $this->property : null;
        $guest = $this->relationLoaded('guest') ? $this->guest : null;
        $reservation = $this->relationLoaded('reservation') ? $this->reservation : null;

        $row['property'] = $property === null ? null : [
            'id' => $property->getKey(),
            'name' => $property->name,
            'display_name' => $property->displayName(),
            // Message times are read on the property's clock.
            'timezone' => $property->timezone,
        ];

        $row['guest'] = $guest === null ? null : [
            'id' => $guest->getKey(),
            'first_name' => $guest->first_name,
            'last_name' => $guest->last_name,
            'display_name' => $guest->display_name,
            'email' => $guest->email,
            'phone' => $guest->phone,
        ];

        $row['reservation'] = $reservation === null ? null : [
            'id' => $reservation->getKey(),
            'confirmation_code' => $reservation->confirmation_code,
            'status' => $reservation->status->value,
            'status_label' => $reservation->status->label(),
            'status_colour' => $reservation->status->colour(),
            'check_in_date' => $reservation->check_in_date?->toDateString(),
            'check_out_date' => $reservation->check_out_date?->toDateString(),
        ];

        // Where the guest is staying and who answers them, for the row: the
        // booking's room, else the room the thread is on, else the property.
        $listing = ($reservation !== null && $reservation->relationLoaded('listing') ? $reservation->listing : null)
            ?? ($this->relationLoaded('listing') ? $this->listing : null);

        $row['room'] = match (true) {
            $listing !== null && trim((string) $listing->name) !== '' => ['name' => trim((string) $listing->name), 'kind' => 'listing'],
            $property !== null => ['name' => $property->displayName(), 'kind' => 'property'],
            default => null,
        };

        $row['agent'] = $property === null ? null : $this->agentOf($property);

        // In the "Needs attention" view, why each thread is there, read with
        // the rows (round 8).
        $attention = AttentionQueue::reasonsOf($this->resource);

        if ($attention !== null) {
            $row['attention_reasons'] = $attention;
        }

        unset($row['messages']);

        return $row;
    }

    /**
     * The property's agent as a face and a name, from the four fields the
     * list's query read out of its settings. Read through the brief, so a
     * face that no longer exists falls back to the initial exactly as it does
     * on the property card.
     *
     * @return array{name: string|null, initial: string|null, avatar: string|null, avatar_url: string|null, enabled: bool}
     */
    private function agentOf(Property $property): array
    {
        // Loaded whole somewhere else: read it as the card does.
        $brief = array_key_exists('settings', $property->getAttributes()) ? AgentBrief::fromSettings($property->settings) : AgentBrief::fromSettings(['agent' => [
            'bot_name' => $property->getAttribute('agent_bot_name'),
            'bot_avatar' => $property->getAttribute('agent_bot_avatar'),
            'bot_avatar_url' => $property->getAttribute('agent_bot_avatar_url'),
            'enabled' => filter_var($property->getAttribute('agent_enabled'), FILTER_VALIDATE_BOOLEAN),
        ]]);

        return [
            'name' => $brief->botName,
            'initial' => $brief->initial(),
            'avatar' => $brief->botAvatar,
            'avatar_url' => $brief->botAvatarUrl,
            'enabled' => $brief->enabled,
        ];
    }
}
