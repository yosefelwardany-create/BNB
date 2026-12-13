<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\ReservationFeeClaim;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Operations\Concerns\BuildsTurnovers;
use Tests\TestCase;

/**
 * A photo or video a cleaner took, turned into a maintenance ticket or a
 * damage claim on the booking in one click. Each happens once per piece of
 * media: a second click opens what the first one made.
 *
 * Nothing here charges a guest or files anything with a channel: a damage
 * claim is a record, as in round 8.
 */
class TaskMediaConversionTest extends TestCase
{
    use BuildsTurnovers;
    use RefreshDatabase;

    private Organization $organization;

    private User $manager;

    private User $rita;

    private Property $property;

    private Task $clean;

    private TaskPhoto $photo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00:00', 'UTC'));
        Storage::fake('local');
        Storage::fake(AttachmentStorage::DISK);

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'Europe/Lisbon']);
        $this->manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $this->rita = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Rita', 'last_name' => 'Moss']);
        $this->property = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Alfama Loft']);

        $this->clean = $this->turnoverFor($this->stay($this->property, '2026-12-08', '2026-12-12', ['currency' => 'EUR']));
        app(TaskService::class)->assign($this->clean, $this->rita->getKey());
        $this->clean->forceFill(['status' => TaskStatus::InProgress, 'issue_flagged_at' => now(), 'issue_summary' => 'Cracked bathroom mirror'])->save();

        $this->photo = $this->mediaOn($this->clean, 'bathroom.jpg', 'image/jpeg', TaskPhoto::IMAGE, 'Mirror cracked top left');
    }

    public function test_a_photo_becomes_a_maintenance_ticket_with_the_photo_on_it_once(): void
    {
        $this->actingAsUser($this->manager, $this->organization);

        $response = $this->postJson('/api/v1/operations/task-media/'.$this->photo->getKey().'/maintenance-ticket')
            ->assertCreated()
            ->assertJsonPath('created', true);

        $ticket = Task::query()->findOrFail($response->json('data.ticket.id'));

        $this->assertSame(TaskKind::Maintenance, $ticket->kind);
        $this->assertSame($this->property->getKey(), $ticket->property_id);
        $this->assertSame($this->clean->reservation_id, $ticket->reservation_id);
        $this->assertSame('Mirror cracked top left', $ticket->title);
        $this->assertStringContainsString('Cracked bathroom mirror', (string) $ticket->description);
        $this->assertStringContainsString($this->clean->reference, (string) $ticket->description);
        $this->assertSame($this->clean->getKey(), $ticket->metadata['source_task_id']);
        $this->assertSame($this->photo->getKey(), $ticket->metadata['task_photo_id']);

        // The picture is copied onto the ticket, so it stays if the clean's is removed.
        $copy = $ticket->photos()->first();
        $this->assertNotNull($copy);
        $this->assertNotSame($this->photo->path, $copy->path);
        Storage::disk('local')->assertExists($copy->path);
        $this->assertSame('photo-bytes:bathroom.jpg', Storage::disk('local')->get($copy->path));

        $this->assertSame($ticket->reference, $response->json('data.ticket.reference'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'task.media_converted', 'auditable_id' => $ticket->getKey()]);

        // A second click opens the same ticket.
        $this->postJson('/api/v1/operations/task-media/'.$this->photo->getKey().'/maintenance-ticket')
            ->assertOk()
            ->assertJsonPath('created', false)
            ->assertJsonPath('data.ticket.id', $ticket->getKey());

        $this->assertSame(1, Task::query()->where('kind', TaskKind::Maintenance->value)->count());

        // And the turnover's detail links to it.
        $media = $this->getJson('/api/v1/operations/turnovers/schedule/'.$this->clean->getKey())->assertOk()->json('data.media.0');
        $this->assertSame($ticket->getKey(), $media['maintenance_ticket']['id']);
    }

    public function test_a_video_becomes_a_damage_claim_with_the_video_as_evidence_once(): void
    {
        $video = $this->mediaOn($this->clean, 'walkthrough.mp4', 'video/mp4', TaskPhoto::VIDEO, null);
        $this->actingAsUser($this->manager, $this->organization);

        $response = $this->postJson('/api/v1/operations/task-media/'.$video->getKey().'/damage-claim')
            ->assertCreated()
            ->assertJsonPath('created', true);

        $claim = ReservationFeeClaim::query()->findOrFail($response->json('data.claim.id'));

        $this->assertSame(ReservationFeeClaim::KIND_DAMAGE, $claim->kind);
        $this->assertSame(ReservationFeeClaim::PENDING, $claim->status);
        $this->assertSame(0, $claim->amount);
        $this->assertSame('EUR', $claim->currency);
        $this->assertSame($this->clean->reservation_id, $claim->reservation_id);
        $this->assertStringContainsString('Cracked bathroom mirror', $claim->description);

        $evidence = $claim->evidence()->first();
        $this->assertSame('task', $evidence->source);
        $this->assertSame($video->getKey(), $evidence->task_photo_id);
        $this->assertSame('video/mp4', $evidence->mime_type);

        // Readable where every other piece of evidence is read.
        $file = $this->get(sprintf('/api/v1/reservations/%s/fee-claims/%s/evidence/%s', $claim->reservation_id, $claim->getKey(), $evidence->getKey()));
        $file->assertOk();
        $this->assertSame('photo-bytes:walkthrough.mp4', $file->streamedContent());

        $this->assertFalse($response->json('data.claim.is_airbnb'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'reservation.fee_claim.created', 'auditable_id' => $claim->getKey()]);

        $this->postJson('/api/v1/operations/task-media/'.$video->getKey().'/damage-claim')
            ->assertOk()
            ->assertJsonPath('created', false)
            ->assertJsonPath('data.claim.id', $claim->getKey());

        $this->assertSame(1, ReservationFeeClaim::query()->count());
    }

    public function test_a_damage_claim_needs_a_booking(): void
    {
        $deepClean = app(TaskService::class)->create([
            'kind' => TaskKind::Cleaning,
            'title' => 'Deep clean',
            'property_id' => $this->property->getKey(),
        ]);
        $photo = $this->mediaOn($deepClean, 'sofa.jpg', 'image/jpeg', TaskPhoto::IMAGE, 'Torn sofa');

        $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/operations/task-media/'.$photo->getKey().'/damage-claim')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This clean is not tied to a booking, so there is no booking to record a damage claim on. Create a maintenance ticket instead.');

        $this->assertSame(0, ReservationFeeClaim::query()->count());
    }

    public function test_who_may_convert_media(): void
    {
        // A cleaner may report damage, not raise tickets or claims from the host side.
        $this->actingAsUser($this->rita, $this->organization)
            ->postJson('/api/v1/operations/task-media/'.$this->photo->getKey().'/maintenance-ticket')
            ->assertForbidden();
        $this->postJson('/api/v1/operations/task-media/'.$this->photo->getKey().'/damage-claim')
            ->assertForbidden();

        // An operations manager runs tickets but does not change bookings.
        $ops = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER]);
        $this->actingAsUser($ops, $this->organization)
            ->postJson('/api/v1/operations/task-media/'.$this->photo->getKey().'/damage-claim')
            ->assertForbidden();
        $this->postJson('/api/v1/operations/task-media/'.$this->photo->getKey().'/maintenance-ticket')
            ->assertCreated();

        // Somebody limited to another property sees neither.
        $other = $this->propertyIn($this->organization, 'Europe/Lisbon');
        $limited = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($other->getKey());

        $this->actingAsUser($limited, $this->organization)
            ->postJson('/api/v1/operations/task-media/'.$this->photo->getKey().'/damage-claim')
            ->assertForbidden();

        $this->assertSame(0, ReservationFeeClaim::query()->count());
    }

    private function mediaOn(Task $task, string $name, string $mime, string $type, ?string $caption): TaskPhoto
    {
        $path = sprintf('organizations/%s/tasks/%s/%s', $task->organization_id, $task->getKey(), $name);
        Storage::disk('local')->put($path, 'photo-bytes:'.$name);

        return TaskPhoto::query()->create([
            'organization_id' => $task->organization_id,
            'task_id' => $task->getKey(),
            'disk' => 'local',
            'path' => $path,
            'mime_type' => $mime,
            'size_bytes' => strlen('photo-bytes:'.$name),
            'caption' => $caption,
            'stage' => 'damage',
            'media_type' => $type,
            'uploaded_by_id' => $this->rita->getKey(),
        ]);
    }
}
