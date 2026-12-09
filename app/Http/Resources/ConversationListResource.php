<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Messaging\Models\Conversation;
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

        unset($row['messages']);

        return $row;
    }
}
