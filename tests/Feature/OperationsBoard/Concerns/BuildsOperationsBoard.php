<?php

declare(strict_types=1);

namespace Tests\Feature\OperationsBoard\Concerns;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Operations\Board\CardActions;
use App\Domain\Operations\Bots\OperationsBot;
use App\Domain\Operations\Models\Task;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Exceptions;
use Tests\Feature\Operations\Concerns\BuildsTurnovers;

/**
 * An account with property agents, guests who write, and the bots reading
 * them. Time is fixed at Wednesday 10 March 2027, 09:00 in Lisbon (UTC+0),
 * so every deadline can be stated exactly.
 *
 * Every name, address and number here is invented.
 */
trait BuildsOperationsBoard
{
    use BuildsTurnovers;

    protected Organization $organization;

    protected Property $property;

    protected function setUpBoard(): void
    {
        // The bots report a failure and carry on; here a failure is a failure.
        Exceptions::fake();

        $this->travelTo(CarbonImmutable::parse('2027-03-10 09:00:00', 'UTC'));

        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $this->property = $this->agentProperty('Rua Nova Flat', 'Nova');
    }

    /** A Lisbon property whose agent is switched on, under a name. */
    protected function agentProperty(string $name, ?string $botName, bool $enabled = true, ?Organization $organization = null): Property
    {
        $property = $this->propertyIn($organization ?? $this->organization, 'Europe/Lisbon', [
            'name' => $name,
            'currency' => 'EUR',
        ]);

        $property->forceFill(['settings' => array_merge((array) $property->settings, [
            'agent' => array_filter(['enabled' => $enabled, 'bot_name' => $botName], static fn ($value): bool => $value !== null),
        ])])->save();

        return $property->fresh();
    }

    protected function switchAgent(Property $property, bool $enabled): void
    {
        $settings = (array) $property->settings;
        $settings['agent'] = array_merge((array) ($settings['agent'] ?? []), ['enabled' => $enabled]);
        $property->forceFill(['settings' => $settings])->save();
    }

    /** The guest's thread about a stay. */
    protected function thread(Reservation $reservation): Conversation
    {
        return Conversation::query()->create([
            'organization_id' => $reservation->organization_id,
            'property_id' => $reservation->property_id,
            'reservation_id' => $reservation->getKey(),
            'guest_id' => $reservation->guest_id,
            'channel' => 'channex',
            'external_thread_id' => 'thread-'.$reservation->getKey(),
            'participant_type' => 'guest',
            'status' => 'open',
            'subject' => 'Stay '.$reservation->confirmation_code,
        ]);
    }

    /**
     * A guest message recorded the way the inbox records one. With $read the
     * bots read it straight away (as their listener does after the commit).
     */
    protected function guestWrites(Conversation $conversation, string $body, bool $read = true): Message
    {
        $message = app(ConversationService::class)->recordInbound(
            $conversation->fresh(),
            ['body' => $body, 'sent_at' => now()],
            dispatchEvent: false,
            allowAutomaticReply: false,
        );

        if ($read) {
            $this->bot()->onGuestMessage($message);
        }

        return $message;
    }

    protected function bot(): OperationsBot
    {
        return app(OperationsBot::class);
    }

    protected function cards(): CardActions
    {
        return app(CardActions::class);
    }

    /** The cards the bots made, oldest first, removed ones included. */
    protected function botCards(): Collection
    {
        return Task::includingRemoved()
            ->where('generated_by', CardActions::GENERATED_BY)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /** Nothing the bots did was reported as a failure and swallowed. */
    protected function assertNothingWentWrong(): void
    {
        Exceptions::assertNothingReported();
    }

    protected function iso(?\DateTimeInterface $at): ?string
    {
        return CardActions::iso($at);
    }
}
