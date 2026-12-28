<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\PhotoChecks;

use App\Domain\Integrations\DataObjects\AIPhotoComparison;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoFinding;
use App\Domain\Operations\Models\PhotoShot;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\PhotoChecks\PhotoCheckNotifications;
use App\Domain\Reservations\Models\ReservationFeeClaim;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Operations\Concerns\BuildsPhotoChecks;
use Tests\Support\FakePhotoAI;
use Tests\TestCase;

/**
 * How a guest left the place: what it is compared with, what counts, and what
 * operations can do about it.
 */
class PhotoDamageTest extends TestCase
{
    use BuildsPhotoChecks, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPhotoChecks();
    }

    public function test_a_checkout_is_compared_with_the_last_photos_that_passed_and_never_blocks_the_clean(): void
    {
        // The stay before: its clean passed.
        $before = $this->start();
        $this->shoot($before, $this->kitchen);
        $this->shoot($before, $this->bedroom);
        $passed = PhotoShot::query()->where('photo_check_id', $before->getKey())->where('photo_angle_id', $this->kitchen->getKey())->sole();

        // A guest stays and leaves.
        $this->travel(4)->days();
        $this->actingForOrganization($this->organization);
        $this->task = $this->cleanFor($this->rita, $this->localDate($this->property));
        $this->ai->willSay(FakePhotoAI::found(['damage', 'Cracked hob'], ['cleanliness', 'Dirty dishes'], ['missing', 'Kettle is gone']));

        $check = $this->start(PhotoCheck::CHECKOUT);
        $this->shoot($check, $this->kitchen)->assertOk()
            ->assertJsonPath('data.status', PhotoShot::PASS)
            ->assertJsonPath('data.compared_with.id', $passed->getKey())
            ->assertJsonPath('data.compared_with.is_standard', false);

        $asked = $this->ai->asked[2];
        $this->assertSame(AIPhotoComparison::CHECKOUT, $asked->purpose);
        $this->assertSame(Storage::disk('local')->get($passed->path), $asked->before);

        $this->shoot($check, $this->bedroom);
        $this->assertSame(PhotoCheck::RECORDED, $check->refresh()->status);

        // Dirt before a clean is nothing to report; damage and a missing kettle are.
        $this->assertEqualsCanonicalizing(['Cracked hob', 'Kettle is gone'], PhotoFinding::query()->where('kind', PhotoFinding::DAMAGE)->pluck('note')->all());
        $this->assertSame(1, Notification::query()->where('user_id', $this->host->getKey())->where('type', PhotoCheckNotifications::DAMAGE)->count());
        $this->assertSame(0, Notification::query()->where('type', PhotoCheckNotifications::FIX)->count());
        $this->assertTrue($this->task->fresh()->status->isOpen(), 'The clean has yet to happen.');

        // The clean's own check is told what is already on record, and passes.
        $clean = $this->start();
        $this->shoot($clean, $this->kitchen);
        $this->assertSame(['Kettle is gone (by the window)', 'Cracked hob (by the window)'], end($this->ai->asked)->known);
        $this->shoot($clean, $this->bedroom);
        $this->assertSame(TaskStatus::Completed, $this->task->fresh()->status);
    }

    public function test_damage_found_while_cleaning_is_reported_but_does_not_hold_the_clean(): void
    {
        $this->ai->willSay(FakePhotoAI::found(['damage', 'Torn curtain']));
        $check = $this->start();
        $this->shoot($check, $this->kitchen)->assertJsonPath('data.status', PhotoShot::PASS);
        $this->shoot($check, $this->bedroom);
        $this->assertSame(TaskStatus::Completed, $this->task->fresh()->status);

        $this->actingAsUser($this->host, $this->organization)->getJson('/api/v1/photo-checks/damage')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.note', 'Torn curtain')
            ->assertJsonPath('data.0.angle', 'Kitchen: From the door')
            ->assertJsonPath('data.0.reservation.id', $this->task->reservation_id);
        $this->actingAsUser($this->host, $this->organization)->getJson('/api/v1/photo-checks/places')
            ->assertJsonPath('data.0.open_damage', 1)->assertJsonPath('data.0.last_cleaning.status', PhotoCheck::PASSED);
    }

    public function test_damage_becomes_one_ticket_and_one_pending_claim_with_its_photo(): void
    {
        $this->ai->willSay(FakePhotoAI::found(['damage', 'Torn curtain']));
        $this->shoot($this->start(PhotoCheck::CHECKOUT), $this->bedroom);
        $finding = PhotoFinding::query()->sole();
        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $url = "/api/v1/photo-checks/findings/{$finding->getKey()}";

        $this->actingAsUser($this->sam, $this->organization)->postJson($url.'/ticket')->assertForbidden();
        $first = $this->actingAsUser($manager, $this->organization)->postJson($url.'/ticket')->assertOk()->json('data.ticket.id');
        $this->assertSame($first, $this->actingAsUser($manager, $this->organization)->postJson($url.'/ticket')->json('data.ticket.id'));

        $ticket = Task::query()->findOrFail($first);
        $this->assertSame('Bedroom: Torn curtain', $ticket->title);
        $this->assertSame(1, $ticket->photos()->count());

        $this->actingAsUser($manager, $this->organization)->postJson($url.'/claim')->assertOk();
        $this->actingAsUser($manager, $this->organization)->postJson($url.'/claim')->assertOk();
        $claim = ReservationFeeClaim::query()->sole();
        $this->assertSame([$this->task->reservation_id, 'damage', 'pending'], [$claim->reservation_id, $claim->kind, $claim->status]);

        $this->actingAsUser($manager, $this->organization)->patchJson($url, ['status' => 'resolved'])->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->actingAsUser($manager, $this->organization)->getJson('/api/v1/photo-checks/damage')->assertJsonCount(0, 'data');
        $this->actingAsUser($manager, $this->organization)->getJson('/api/v1/photo-checks/damage?status=resolved')->assertJsonCount(1, 'data');
    }
}
