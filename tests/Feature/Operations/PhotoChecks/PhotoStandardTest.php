<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\PhotoChecks;

use App\Domain\Operations\Models\PhotoReference;
use App\Domain\Operations\Models\PhotoStandard;
use App\Domain\Operations\PhotoChecks\PhotoFile;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Properties\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Operations\Concerns\BuildsPhotoChecks;
use Tests\TestCase;

class PhotoStandardTest extends TestCase
{
    use BuildsPhotoChecks, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPhotoChecks(active: false);
    }

    public function test_a_supervisor_sets_an_apartment_up_and_a_manager_turns_it_on(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Apartment 33']);
        $open = fn () => $this->actingAsUser($this->sam, $this->organization)
            ->postJson('/api/v1/photo-checks/standards', ['property_id' => $property->getKey()])->assertOk()->json('data.id');
        $id = $open();
        $this->assertSame($id, $open(), 'One standard for each apartment.');

        $turnOn = fn ($user) => $this->actingAsUser($user, $this->organization)->patchJson("/api/v1/photo-checks/standards/{$id}", ['is_active' => true]);
        $turnOn($this->sam)->assertForbidden();
        $turnOn($this->host)->assertUnprocessable();

        $angle = $this->actingAsUser($this->sam, $this->organization)
            ->postJson("/api/v1/photo-checks/standards/{$id}/angles", ['room' => 'Bathroom', 'name' => 'From the door', 'look_for' => 'Hair in the shower'])
            ->assertCreated()->json('data.id');
        $this->takeReference($angle, 'blurry')->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->takeReference($angle)->assertOk()->assertJsonPath('data.reference.taken_by', 'Sam Reed');

        $turnOn($this->host)->assertOk()->assertJsonPath('data.is_active', true);

        // In use, it is a manager's to change.
        $this->takeReference($angle)->assertUnprocessable();
        $this->actingAsUser($this->sam, $this->organization)
            ->postJson("/api/v1/photo-checks/standards/{$id}/angles", ['room' => 'Hall', 'name' => 'From the stairs'])->assertForbidden();
        $this->takeReference($angle, 'sharp', $this->host)->assertOk();
        $this->assertSame(2, PhotoReference::query()->where('photo_angle_id', $angle)->count(), 'The old photo is kept.');
        $this->assertSame(1, PhotoReference::query()->where('photo_angle_id', $angle)->whereNull('retired_at')->count());
    }

    public function test_each_unit_of_a_property_has_its_own_standard(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Harbour House']);
        [$first, $second] = collect(['Unit 1', 'Unit 2'])->map(fn (string $name): Unit => Unit::query()->create([
            'organization_id' => $this->organization->getKey(), 'property_id' => $property->getKey(), 'name' => $name,
        ]))->all();

        $this->actingAsUser($this->sam, $this->organization)
            ->postJson('/api/v1/photo-checks/standards', ['property_id' => $property->getKey()])->assertUnprocessable();
        $this->actingAsUser($this->sam, $this->organization)
            ->postJson('/api/v1/photo-checks/standards', ['property_id' => $property->getKey(), 'unit_id' => $first->getKey()])->assertOk();

        $this->assertNotNull(PhotoStandard::forPlace((string) $property->getKey(), (string) $first->getKey()));
        $this->assertNull(PhotoStandard::forPlace((string) $property->getKey(), (string) $second->getKey()));

        $places = $this->actingAsUser($this->sam, $this->organization)->getJson('/api/v1/photo-checks/places')->assertOk()->json('data');
        $this->assertSame([null, 'Unit 1', 'Unit 2'], array_column($places, 'unit_name'));
        $this->assertSame([2, 0, null], array_map(fn (array $place): ?int => $place['standard']['ready_angles'] ?? null, $places));
        $this->assertSame($this->task->getKey(), $places[0]['clean']['id']);
    }

    public function test_the_list_costs_the_same_however_many_apartments_there_are(): void
    {
        $count = function (): int {
            \DB::enableQueryLog();
            \DB::flushQueryLog();
            $this->actingAsUser($this->sam, $this->organization)->getJson('/api/v1/photo-checks/places')->assertOk();

            return count(\DB::getQueryLog());
        };

        $count();
        $one = $count();
        $this->actingForOrganization($this->organization);
        foreach (range(1, 6) as $n) {
            $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Flat '.$n]);
        }

        $this->assertSame($one, $count());
    }

    public function test_the_clean_to_check_is_the_one_nearest_to_now(): void
    {
        $this->task->update(['scheduled_start' => now()->subHours(2)]);
        foreach ([now()->subWeeks(3), now()->addHours(20)] as $start) {
            $this->cleanFor($this->rita, $start->toDateString())->update(['scheduled_start' => $start]);
        }

        $this->actingAsUser($this->sam, $this->organization)->getJson('/api/v1/photo-checks/places')
            ->assertJsonPath('data.0.clean.id', $this->task->getKey());
    }

    public function test_turning_it_on_holds_cleans_already_on_the_list(): void
    {
        $this->assertSame([], app(TaskService::class)->completionBlockers($this->task));
        $this->actingAsUser($this->host, $this->organization)
            ->patchJson("/api/v1/photo-checks/standards/{$this->standard->getKey()}", ['is_active' => true])->assertOk();
        $this->assertCount(1, app(TaskService::class)->completionBlockers($this->task));
    }

    public function test_a_photo_is_turned_upright_made_smaller_and_loses_its_location(): void
    {
        $image = imagecreatetruecolor(3000, 2000);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 60, 60));
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        // Orientation 6: the camera was held upright.
        $exif = "Exif\0\0II*\0\x08\0\0\0\x01\0\x12\x01\x03\0\x01\0\0\0\x06\0\0\0\0\0\0\0";
        $jpeg = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);

        $photo = PhotoFile::from(UploadedFile::fake()->createWithContent('camera.jpg', $jpeg));

        $this->assertSame([1365, 2048], [$photo->width, $photo->height]);
        $this->assertStringNotContainsString('Exif', $photo->bytes);
        $this->assertNotNull($photo->problem(), 'A plain wall of one colour has nothing to compare.');
    }

    public function test_how_the_phone_was_held_guides_the_next_photo(): void
    {
        $this->buildPhotoChecks();
        $angle = $this->angle('Kitchen', 'From the door', reference: false);

        $this->takeReference($angle->getKey(), pose: ['pitch' => 120])->assertUnprocessable()->assertJsonValidationErrors('pitch');
        $this->takeReference($angle->getKey(), pose: ['pitch' => -12.5, 'roll' => 2, 'heading' => 271.25])
            ->assertOk()->assertJsonPath('data.reference.pose', ['pitch' => -12.5, 'roll' => 2, 'heading' => 271.25]);

        $check = $this->start();
        $angles = $this->actingAsUser($this->sam, $this->organization)->getJson("/api/v1/photo-checks/checks/{$check->getKey()}")->assertOk()->json('data.angles');
        $this->assertSame(-12.5, collect($angles)->firstWhere('id', $angle->getKey())['reference']['pose']['pitch']);

        // A phone without the sensors still takes a reference photo.
        $plain = $this->angle('Bathroom', 'From the door', reference: false);
        $this->takeReference($plain->getKey())->assertOk()->assertJsonPath('data.reference.pose', null);
    }

    private function takeReference(string $angle, string $like = 'sharp', $as = null, array $pose = [])
    {
        return $this->actingAsUser($as ?? $this->sam, $this->organization)
            ->post("/api/v1/photo-checks/angles/{$angle}/reference", ['photo' => $this->photo($like), ...$pose], ['Accept' => 'application/json']);
    }
}
