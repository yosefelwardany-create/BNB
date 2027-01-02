<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Users\Models\Permission;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Operations\Concerns\BuildsPhotoChecks;
use Tests\Support\FakePhotoAI;
use Tests\TestCase;

/**
 * "Why is this apartment still unchecked?", with the photos that answer it,
 * and a manager's override that keeps its reason.
 */
class HomePhotoChecksTest extends TestCase
{
    use BuildsPhotoChecks, RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPhotoChecks();
        $this->manager = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN], ['first_name' => 'Nora', 'last_name' => 'Vale']);
    }

    public function test_it_names_the_failed_photo_and_shows_it_beside_its_reference(): void
    {
        $check = $this->failed();

        $entry = $this->why()->json('data.1');

        $this->assertStringContainsString('Alfama Loft is unchecked.', $entry['body']);
        $this->assertStringContainsString('towel', $entry['body']);
        $this->assertStringContainsString('bedroom', mb_strtolower($entry['body']));
        $photos = collect($entry['blocks'])->firstWhere('type', 'photos');
        $kitchen = collect($photos['items'])->first(fn (array $item): bool => str_contains($item['title'], 'Kitchen'));
        $this->assertNotNull($kitchen['submitted']['url']);
        $this->assertNotNull($kitchen['reference']['url']);
        $bedroom = collect($photos['items'])->first(fn (array $item): bool => str_contains($item['title'], 'Bedroom'));
        $this->assertSame(['No photo yet', null], [$bedroom['status_label'], $bedroom['submitted']]);
        $this->assertSame($check->getKey(), $photos['photo_check_id']);
    }

    public function test_a_manager_may_approve_by_hand_and_must_say_why(): void
    {
        $check = $this->failed();
        $this->why();

        $preview = $this->say('Approve it anyway', ['type' => 'photo_check', 'id' => $check->getKey()])->json('data.1');
        $this->assertSame('approve_photo_check', $preview['action']['tool']);
        $this->assertNotNull($preview['action']['reason_prompt']);
        $this->assertSame($check->status, $check->fresh()->status);

        $this->postJson("/api/v1/home/actions/{$preview['action']['id']}/confirm")->assertStatus(422)->assertJsonValidationErrors('reason');
        $done = $this->postJson("/api/v1/home/actions/{$preview['action']['id']}/confirm", ['reason' => 'Seen on a video call with Sam'])->assertOk()->json('data');

        $this->assertSame('succeeded', $done['action']['status']);
        $fresh = $check->fresh();
        $this->assertContains($fresh->status, PhotoCheck::CLEARS_A_CLEAN);
        $this->assertStringContainsString('Seen on a video call with Sam', json_encode($fresh->getAttributes()));
        $this->assertFalse($done['action']['can_undo']);
    }

    public function test_somebody_who_only_runs_the_check_sees_why_and_is_not_offered_the_override(): void
    {
        $this->failed();
        $membership = $this->manager->membershipFor($this->organization);
        $membership->permissionOverrides()->attach(Permission::query()->where('name', 'inspections.manage')->firstOrFail()->getKey(), ['effect' => 'deny']);
        $membership->touch();
        $this->app->make(AccessControl::class)->forget($membership);

        $entry = $this->why()->json('data.1');

        $this->assertStringContainsString('Alfama Loft is unchecked.', $entry['body']);
        $this->assertNotContains('approve_photo_check', collect($entry['blocks'])->where('type', 'buttons')->flatMap(fn (array $block): array => array_column($block['items'], 'tool'))->all());
        $this->assertStringContainsString('needs a manager', json_encode($entry['blocks']));
    }

    public function test_cleaners_and_supervisors_keep_their_own_screens(): void
    {
        foreach ([$this->sam, $this->rita] as $person) {
            $this->actingAsUser($person, $this->organization)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('home', 'off');
            $this->getJson('/api/v1/home/today')->assertForbidden();
        }
    }

    public function test_switched_off_is_said_and_never_switched_on_by_asking(): void
    {
        $this->standard->update(['is_active' => false]);

        $entry = $this->why()->json('data.1');

        $this->assertStringContainsString('No photo check is switched on', $entry['body']);
        $this->assertNull($entry['action']);
        $this->assertFalse($this->standard->fresh()->is_active);
    }

    public function test_an_arrival_to_an_unchecked_apartment_comes_forward_with_its_time(): void
    {
        $this->stay($this->property, $this->localDate($this->property), $this->localDate($this->property, 3));
        $this->failed();
        $this->travelTo(CarbonImmutable::parse('2026-12-12 14:18:00', 'UTC'));

        $item = $this->actingAsUser($this->manager, $this->organization)->getJson('/api/v1/home/room')->assertOk()->json('data.attention.0');

        $this->assertSame('unchecked_arrival', $item['kind']);
        $this->assertSame('Check-in in 42 minutes, and the apartment is unchecked', $item['title']);
        $this->assertSame('15:00', $item['deadline_local']);
        $this->assertStringContainsString('The kitchen photo needs another look.', $item['explanation']);

        // And with nothing switched on it is not known, which alarms nobody.
        $this->standard->update(['is_active' => false]);
        $this->assertSame([], $this->getJson('/api/v1/home/room')->json('data.attention'));
    }

    /** A check with a kitchen that does not match and a bedroom not yet taken. */
    private function failed(): PhotoCheck
    {
        $check = $this->start();
        $this->ai->willSay(FakePhotoAI::found(['cleanliness', 'A towel is on the worktop.', 'Put the towel away.']));
        $this->shoot($check, $this->kitchen);

        return $check->fresh();
    }

    private function why(?User $as = null): TestResponse
    {
        $this->actingAsUser($as ?? $this->manager, $this->organization);

        return $this->say('Why is this apartment still unchecked?')->assertCreated();
    }

    /** @param  array{type: string, id: string}|null  $record */
    private function say(string $text, ?array $record = null): TestResponse
    {
        return $this->postJson('/api/v1/home/messages', [
            'body' => $text, 'mode' => 'agent', 'property_ids' => [$this->property->getKey()], 'record' => $record, 'client_key' => (string) Str::uuid(),
        ]);
    }
}
