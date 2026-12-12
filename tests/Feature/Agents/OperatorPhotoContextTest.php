<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Agents\Services\ScriptedAIProvider;
use App\Domain\Channels\Support\GoLive;
use App\Domain\Documents\Models\Document;
use App\Domain\Integrations\DataObjects\AIAttachment;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\AttachmentReading;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Services\PropertyService;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The manager's chat with the agent about a booking sees the booking's
 * photos and files: the guest's, the team's, and those kept on the booking,
 * never an identity document.
 */
class OperatorPhotoContextTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $manager;

    private ScriptedAIProvider $provider;

    public function test_asking_about_a_booking_shows_the_agent_its_photos_and_files(): void
    {
        Queue::fake();
        Storage::fake(AttachmentStorage::DISK);
        Storage::fake('local');
        DB::table('platform_settings')->updateOrInsert(
            ['key' => GoLive::SETTING],
            ['value' => json_encode(['value' => now()->subDays(2)->toIso8601String()]), 'updated_at' => now(), 'created_at' => now()],
        );

        $property = $this->property();
        $reservation = $this->booking($property);
        $thread = Conversation::query()->create([
            'organization_id' => $reservation->organization_id, 'property_id' => $reservation->property_id,
            'reservation_id' => $reservation->getKey(), 'guest_id' => $reservation->guest_id,
            'channel' => 'hostex', 'participant_type' => 'guest', 'status' => 'open',
        ]);

        $older = $this->photo($thread, 'The view from the balcony!', 60);
        AttachmentReading::query()->create([
            'organization_id' => $thread->organization_id, 'message_attachment_id' => $older->getKey(),
            'conversation_id' => $thread->getKey(), 'message_id' => $older->message_id,
            'origin' => AttachmentReading::ORIGIN_GUEST, 'status' => AttachmentReading::STATUS_READ,
            'summary' => 'A balcony overlooking a river.', 'category' => 'other', 'confidence' => 0.9,
        ]);
        $newest = $this->photo($thread, 'And the heater?', 5);

        $this->document($reservation, 'Arrival guide.pdf', Document::CONTRACT, '%PDF-1.4 guide');
        $this->document($reservation, 'Passport.pdf', Document::IDENTIFICATION, '%PDF-1.4 passport');

        $this->postJson("/api/v1/properties/{$property->getKey()}/agent/ask", [
            'question' => 'What did the guest send us?',
            'audience' => 'operator',
            'reservation_id' => $reservation->getKey(),
        ])->assertOk();

        $context = end($this->provider->seen);
        $files = collect($context->attachments);

        $guide = $files->firstWhere('filename', 'Arrival guide.pdf');
        $this->assertNotNull($guide);
        $this->assertSame(AIAttachment::ORIGIN_RESERVATION, $guide->origin);
        $this->assertTrue($guide->hasBytes());
        $this->assertNull($files->firstWhere('filename', 'Passport.pdf'), 'An identity document never reaches the model.');

        $this->assertTrue($files->firstWhere('id', $newest->getKey())->hasBytes());
        $this->assertSame('A balcony overlooking a river.', $files->firstWhere('id', $older->getKey())->text);

        // Asked in the web request: nothing was fetched from a channel and no
        // file was read anew.
        $this->assertSame([], $this->provider->filesRead);
    }

    private function property(): Property
    {
        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $this->manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $this->actingAsUser($this->manager, $this->organization);

        $this->provider = new ScriptedAIProvider('The guest sent two photos.');
        $this->app->make(AIProviderRegistry::class)->register('scripted', fn (): ScriptedAIProvider => $this->provider);
        $this->app->make('config')->set('pms.providers.ai', 'scripted');

        $property = $this->app->make(PropertyService::class)->create([
            'name' => 'River Loft', 'property_type' => 'apartment', 'address_line_1' => 'Example Street 1',
            'city' => 'Lisbon', 'country_code' => 'PT', 'currency' => 'EUR', 'max_occupancy' => 2, 'base_rate' => 9000,
        ]);
        $this->app->make(PropertyService::class)->activate($property);
        $this->app->make(AgentBriefStore::class)->save($property, ['enabled' => true]);

        return $property->fresh();
    }

    private function booking(Property $property): Reservation
    {
        $listing = Listing::query()->where('property_id', $property->getKey())->firstOrFail();
        $checkIn = CarbonImmutable::today()->addDays(3);

        return $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing,
            checkIn: $checkIn,
            checkOut: $checkIn->addDays(3),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: ['first_name' => 'Ines', 'last_name' => 'Example', 'email' => 'ines-'.uniqid().'@example.test'],
            bookedAt: CarbonImmutable::now()->subDays(5),
        ));
    }

    private function photo(Conversation $thread, string $body, int $minutesAgo): MessageAttachment
    {
        $message = $thread->messages()->create([
            'organization_id' => $thread->organization_id, 'author_type' => 'guest', 'transport' => 'channel',
            'direction' => Message::INBOUND, 'body' => $body, 'status' => 'received',
            'sent_at' => CarbonImmutable::now()->subMinutes($minutesAgo),
        ]);

        $image = imagecreatetruecolor(16 + $minutesAgo, 16);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        $path = AttachmentStorage::newPath((string) $thread->organization_id, (string) $thread->getKey());
        AttachmentStorage::disk()->put($path, $bytes);

        return MessageAttachment::query()->create([
            'organization_id' => $thread->organization_id, 'conversation_id' => $thread->getKey(), 'message_id' => $message->getKey(),
            'source' => MessageAttachment::SOURCE_CHANNEL, 'kind' => MessageAttachment::KIND_IMAGE, 'name' => 'photo.png',
            'mime_type' => 'image/png', 'size_bytes' => strlen($bytes), 'position' => 0,
            'disk' => AttachmentStorage::DISK, 'path' => $path, 'fetched_at' => now(),
            'external_reference' => 'https://files.example.test/'.uniqid(),
        ]);
    }

    private function document(Reservation $reservation, string $name, string $kind, string $bytes): void
    {
        $path = 'organizations/'.$reservation->organization_id.'/documents/'.uniqid().'.pdf';
        Storage::disk('local')->put($path, $bytes);

        Document::query()->create([
            'organization_id' => $reservation->organization_id,
            'documentable_type' => $reservation->getMorphClass(),
            'documentable_id' => $reservation->getKey(),
            'name' => $name, 'kind' => $kind, 'disk' => 'local', 'path' => $path,
            'mime_type' => 'application/pdf', 'size_bytes' => strlen($bytes),
            'is_guest_visible' => false, 'contains_personal_data' => false,
        ]);
    }
}
