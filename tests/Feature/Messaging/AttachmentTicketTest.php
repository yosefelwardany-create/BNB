<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Guests\Models\Guest;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\AttachmentReading;
use App\Domain\Messaging\Models\AttachmentTask;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskPriority;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\Unit;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A ticket raised from a photo in a guest conversation: a real Operations
 * task with the photo, the property, the unit and the booking on it, raised
 * once per file, by a person allowed to create tasks.
 */
class AttachmentTicketTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private Unit $unit;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Http::preventStrayRequests();
        Storage::fake(AttachmentStorage::DISK);
        Storage::fake((string) config('filesystems.default'));

        $this->organization = $this->createOrganization(['base_currency' => 'GBP']);
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'GBP']);
        $this->unit = Unit::factory()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'name' => 'Garden flat',
            'code' => 'GF',
        ]);
        $this->staff = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->actingAsUser($this->staff, $this->organization);
    }

    public function test_a_ticket_carries_the_photo_unit_booking_and_guest_and_is_raised_once(): void
    {
        [$conversation, $reservation] = $this->bookingConversation();
        $file = $this->guestFile($conversation, 'stain.png', 'image/png', $this->png());

        $response = $this->postJson($this->ticketUrl($conversation, $file), [
            'kind' => 'maintenance',
            'title' => 'Damage: sofa stain',
            'description' => 'A large red stain on the sofa.',
            'priority' => 'high',
        ])->assertCreated()
            ->assertJsonPath('data.created', true)
            ->assertJsonPath('data.photo_attached', true)
            ->assertJsonPath('data.title', 'Damage: sofa stain')
            ->assertJsonPath('data.kind', 'maintenance');

        $task = Task::query()->sole();
        $this->assertSame($response->json('data.task_id'), $task->getKey());
        $this->assertSame($response->json('data.reference'), $task->reference);
        $this->assertSame(TaskKind::Maintenance, $task->kind);
        $this->assertSame(TaskPriority::High, $task->priority);
        $this->assertSame($this->property->getKey(), $task->property_id);
        $this->assertSame($this->unit->getKey(), $task->unit_id);
        $this->assertSame($reservation->getKey(), $task->reservation_id);
        $this->assertSame($conversation->guest_id, $task->metadata['guest_id']);
        $this->assertSame($conversation->getKey(), $task->metadata['conversation_id']);
        $this->assertSame('A large red stain on the sofa.', $task->description);

        // The photo, copied into the task's own photos.
        $photo = TaskPhoto::query()->where('task_id', $task->getKey())->sole();
        $this->assertSame('image/png', $photo->mime_type);
        $this->assertSame($this->png(), Storage::disk($photo->disk)->get($photo->path));
        $this->assertStringContainsString('stain.png', (string) $photo->caption);

        // A second click: the ticket that exists, not another.
        $this->postJson($this->ticketUrl($conversation, $file), ['kind' => 'cleaning', 'title' => 'Again'])
            ->assertOk()
            ->assertJsonPath('data.created', false)
            ->assertJsonPath('data.task_id', $task->getKey());
        $this->assertSame(1, Task::query()->count());
        $this->assertSame(1, AttachmentTask::query()->count());

        // And the thread shows it on the file.
        $this->getJson('/api/v1/conversations/'.$conversation->getKey().'/attachment-insights')
            ->assertOk()
            ->assertJsonPath('data.tickets.'.$file->getKey().'.reference', $task->reference)
            ->assertJsonPath('data.tickets.'.$file->getKey().'.task_id', $task->getKey());

        // Nothing went to the guest.
        $this->assertSame(0, $conversation->messages()->where('direction', Message::OUTBOUND)->count());
        Http::assertNothingSent();
    }

    public function test_a_damage_photo_is_kept_as_damage_evidence(): void
    {
        [$conversation] = $this->bookingConversation();
        $file = $this->guestFile($conversation, 'crack.png', 'image/png', $this->png());
        AttachmentReading::query()->create([
            'organization_id' => $this->organization->getKey(),
            'message_attachment_id' => $file->getKey(),
            'conversation_id' => $conversation->getKey(),
            'message_id' => $file->message_id,
            'origin' => AttachmentReading::ORIGIN_GUEST,
            'status' => AttachmentReading::STATUS_READ,
            'category' => 'damage',
            'subject' => 'cracked mirror',
            'summary' => 'A cracked bathroom mirror.',
            'confidence' => 0.9,
        ]);

        $this->postJson($this->ticketUrl($conversation, $file), ['kind' => 'maintenance', 'title' => 'Damage: cracked mirror'])->assertCreated();

        $this->assertSame('damage', TaskPhoto::query()->sole()->stage);
    }

    public function test_a_file_that_is_not_a_photo_is_named_on_the_ticket_not_copied(): void
    {
        [$conversation] = $this->bookingConversation();
        $file = $this->guestFile($conversation, 'receipt.pdf', 'application/pdf', '%PDF-1.4 receipt', MessageAttachment::KIND_FILE);

        $this->postJson($this->ticketUrl($conversation, $file), ['kind' => 'cleaning', 'title' => 'Cleaning: receipt'])
            ->assertCreated()
            ->assertJsonPath('data.photo_attached', false)
            ->assertJsonPath('data.photo_note', 'Only photos are copied onto a ticket; this file stays in the conversation and the ticket names it.');

        $task = Task::query()->sole();
        $this->assertSame(TaskKind::Cleaning, $task->kind);
        $this->assertStringContainsString('receipt.pdf', (string) $task->description);
        $this->assertSame(0, TaskPhoto::query()->count());
    }

    public function test_a_unit_of_another_property_is_refused(): void
    {
        [$conversation] = $this->bookingConversation();
        $file = $this->guestFile($conversation, 'stain.png', 'image/png', $this->png());
        $elsewhere = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        $foreign = Unit::factory()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $elsewhere->getKey(), 'name' => 'Other', 'code' => 'OT']);

        $this->postJson($this->ticketUrl($conversation, $file), ['kind' => 'maintenance', 'title' => 'Damage', 'unit_id' => $foreign->getKey()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('unit_id');
        $this->assertSame(0, Task::query()->count());
    }

    public function test_only_somebody_who_may_create_tasks_and_open_the_thread_can_raise_one(): void
    {
        [$conversation] = $this->bookingConversation();
        $file = $this->guestFile($conversation, 'stain.png', 'image/png', $this->png());

        // Reads the inbox, cannot create tasks.
        $viewer = $this->createUser($this->organization, [RoleRegistry::STAFF]);
        $this->actingAsUser($viewer, $this->organization)
            ->postJson($this->ticketUrl($conversation, $file), ['kind' => 'maintenance', 'title' => 'Damage'])
            ->assertForbidden();

        // May create tasks, but only for other properties.
        $other = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        $member = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $membership = $member->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($other->getKey());
        $this->actingAsUser($member, $this->organization)
            ->postJson($this->ticketUrl($conversation, $file), ['kind' => 'maintenance', 'title' => 'Damage'])
            ->assertForbidden();

        $this->assertSame(0, Task::query()->count());
    }

    public function test_the_kind_is_maintenance_or_cleaning_only(): void
    {
        [$conversation] = $this->bookingConversation();
        $file = $this->guestFile($conversation, 'stain.png', 'image/png', $this->png());

        $this->postJson($this->ticketUrl($conversation, $file), ['kind' => 'inspection', 'title' => 'Look'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('kind');
    }

    // ------------------------------------------------------------------

    /** @return array{0: Conversation, 1: Reservation} */
    private function bookingConversation(): array
    {
        $guest = Guest::query()->create(['organization_id' => $this->organization->getKey(), 'first_name' => 'Ada', 'last_name' => 'Example']);
        $listing = Listing::factory()->published()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey()]);

        $reservation = Reservation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'unit_id' => $this->unit->getKey(),
            'listing_id' => $listing->getKey(),
            'guest_id' => $guest->getKey(),
            'source' => 'channex',
            'external_reservation_id' => (string) Str::uuid(),
            'confirmation_code' => 'HM-TEST-1',
            'status' => 'confirmed',
            'check_in_date' => now()->subDay()->toDateString(),
            'check_out_date' => now()->addDays(2)->toDateString(),
            'nights' => 3,
            'adults' => 2,
            'currency' => 'GBP',
        ]);

        $conversation = (new Conversation)->forceFill([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'guest_id' => $guest->getKey(),
            'reservation_id' => $reservation->getKey(),
            'participant_type' => 'guest',
            'channel' => 'channex',
            'status' => 'open',
            'last_message_at' => now(),
        ]);
        $conversation->save();

        return [$conversation, $reservation];
    }

    private function guestFile(Conversation $conversation, string $name, string $mime, string $bytes, string $kind = MessageAttachment::KIND_IMAGE): MessageAttachment
    {
        $message = (new Message)->forceFill([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $conversation->getKey(),
            'direction' => Message::INBOUND,
            'transport' => 'channel',
            'channel' => 'channex',
            'author_type' => 'guest',
            'body' => 'Look at this',
            'sent_at' => now(),
        ]);
        $message->save();

        $path = AttachmentStorage::newPath((string) $this->organization->getKey(), (string) $conversation->getKey());
        AttachmentStorage::disk()->put($path, $bytes);

        return MessageAttachment::query()->create([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $conversation->getKey(),
            'message_id' => $message->getKey(),
            'source' => MessageAttachment::SOURCE_CHANNEL,
            'kind' => $kind,
            'name' => $name,
            'mime_type' => $mime,
            'size_bytes' => strlen($bytes),
            'position' => 0,
            'disk' => AttachmentStorage::DISK,
            'path' => $path,
            'fetched_at' => now(),
            'external_reference' => 'https://files.example.test/'.Str::random(10),
        ]);
    }

    private function ticketUrl(Conversation $conversation, MessageAttachment $file): string
    {
        return '/api/v1/conversations/'.$conversation->getKey().'/attachments/'.$file->getKey().'/ticket';
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(12, 12);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 180, 30, 30));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
