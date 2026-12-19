<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Channels\Services\ChannelMessageImporter;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\WhatsApp\Support\WhatsApp;
use Illuminate\Validation\ValidationException;

/**
 * A guest conversation on its property but on no room yet.
 *
 * An Airbnb inquiry in a property with several rooms arrives this way when
 * Channex does not say which room was asked about. It used to be dropped. It
 * is kept, shown in the inbox with a "Choose the room" line, and handed to a
 * person: the bot is not asked to answer about a room it cannot name.
 */
class RoomlessConversations
{
    public function __construct(
        private readonly Handoffs $handoffs,
        private readonly Notifier $notifier,
    ) {}

    /**
     * Give the conversation to a person: flagged as needing help, and the
     * people who read messages told once, when it is first flagged.
     */
    public function handOver(Conversation $conversation): void
    {
        $alreadyFlagged = $conversation->needs_human_at !== null;
        $conversation->loadMissing('property');

        $this->handoffs->flag(
            $conversation,
            'Which room this guest is asking about could not be worked out. Choose the room on the conversation, then answer: the bot does not answer until then.',
        );

        if ($alreadyFlagged) {
            return;
        }

        $property = $conversation->property;

        $this->notifier->notifyPermissionHolders(
            organizationId: $conversation->organization_id,
            permission: 'messages.view',
            type: 'conversation.needs_room',
            title: sprintf('A guest at %s needs a reply, and its room chosen', $property?->name ?? 'a property'),
            body: 'Habitat could not tell which room this conversation is about, so the bot has not answered it.',
            subject: $conversation,
            url: WhatsApp::conversationUrl($conversation),
            priority: 'high',
            icon: 'help-circle',
            data: [
                'property_id' => $conversation->property_id,
                'property_name' => $property?->name,
                'conversation_id' => $conversation->getKey(),
            ],
        );
    }

    /**
     * A person chooses the room: one of the conversation's property's.
     *
     * @throws ValidationException
     */
    public function choose(Conversation $conversation, string $listingId): Conversation
    {
        $listing = Listing::query()->whereKey($listingId)->first();

        // A WhatsApp sender that matched no booking and no default property
        // is on no property yet: any room the person may reach can be chosen,
        // and its property comes with it.
        $anyRoom = $conversation->property_id === null && $conversation->channel === WhatsApp::CHANNEL;
        $user = auth()->user();
        $restricted = $anyRoom && $user instanceof User ? app(AccessControl::class)->restrictedPropertyIds($user) : null;

        if ($listing === null || (! $anyRoom && $listing->property_id !== $conversation->property_id)
            || ($restricted !== null && ! in_array($listing->property_id, $restricted, true))) {
            throw ValidationException::withMessages([
                'listing_id' => 'Choose one of this property\'s rooms.',
            ]);
        }

        if ($anyRoom) {
            $conversation->forceFill(['property_id' => $listing->property_id])->save();
        }

        ChannelMessageImporter::placeOnRoom($conversation, (string) $listing->getKey());

        return $conversation->refresh();
    }
}
