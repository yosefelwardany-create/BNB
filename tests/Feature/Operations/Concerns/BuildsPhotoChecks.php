<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\Concerns;

use App\Domain\Integrations\Providers\AI\EchoAIProvider;
use App\Domain\Operations\Models\PhotoAngle;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoStandard;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakePhotoAI;

/**
 * The cleaner portal's portfolio, with a supervisor and an apartment whose
 * kitchen and bedroom have reference photos.
 */
trait BuildsPhotoChecks
{
    use BuildsCleanerPortal;

    protected User $sam;

    protected FakePhotoAI $ai;

    protected PhotoStandard $standard;

    protected PhotoAngle $kitchen;

    protected PhotoAngle $bedroom;

    protected function buildPhotoChecks(bool $active = true): void
    {
        $this->buildPortal();
        config()->set('pms.providers.ai', 'echo');
        $this->ai = new FakePhotoAI;
        $this->app->instance(EchoAIProvider::class, $this->ai);

        $this->sam = $this->createUser($this->organization, [RoleRegistry::SUPERVISOR], ['first_name' => 'Sam', 'last_name' => 'Reed']);

        $this->standard = PhotoStandard::query()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey()]);
        $this->kitchen = $this->angle('Kitchen', 'From the door');
        $this->bedroom = $this->angle('Bedroom', 'From the window');
        $this->standard->update(['is_active' => $active]);
    }

    protected function angle(string $room, string $name, bool $reference = true): PhotoAngle
    {
        $angle = PhotoAngle::query()->create([
            'organization_id' => $this->organization->getKey(), 'photo_standard_id' => $this->standard->getKey(), 'room' => $room, 'name' => $name,
        ]);

        if ($reference) {
            $this->actingAsUser($this->sam, $this->organization)
                ->post("/api/v1/photo-checks/angles/{$angle->getKey()}/reference", ['photo' => $this->photo()], ['Accept' => 'application/json'])
                ->assertOk();
        }

        return $angle;
    }

    protected function start(string $kind = PhotoCheck::CLEANING): PhotoCheck
    {
        $id = $this->actingAsUser($this->sam, $this->organization)
            ->postJson('/api/v1/photo-checks/checks', ['kind' => $kind, 'task_id' => $this->task->getKey()])
            ->assertOk()->json('data.id');

        return PhotoCheck::query()->findOrFail($id);
    }

    /** Open the camera for an angle and send what it took. */
    protected function shoot(PhotoCheck $check, PhotoAngle $angle, ?UploadedFile $photo = null, ?User $as = null): TestResponse
    {
        $as ??= $this->sam;
        $shot = $this->actingAsUser($as, $this->organization)
            ->postJson("/api/v1/photo-checks/checks/{$check->getKey()}/angles/{$angle->getKey()}/shots")
            ->assertCreated()->json('data.id');

        return $this->send($shot, $photo ?? $this->photo(), $as);
    }

    protected function send(string $shotId, UploadedFile $photo, ?User $as = null): TestResponse
    {
        return $this->actingAsUser($as ?? $this->sam, $this->organization)
            ->post("/api/v1/photo-checks/shots/{$shotId}/photo", ['photo' => $photo], ['Accept' => 'application/json']);
    }

    /** A sharp, well-lit picture, never the same twice; or a blurry or dark one. */
    protected function photo(string $like = 'sharp'): UploadedFile
    {
        $image = imagecreatetruecolor(640, 480);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 225, 220, 210));

        for ($i = 0; $i < 250; $i++) {
            $shade = random_int(20, 240);
            $x = random_int(0, 600);
            $y = random_int(0, 440);
            imagefilledrectangle($image, $x, $y, $x + random_int(8, 60), $y + random_int(8, 60), (int) imagecolorallocate($image, $shade, $shade, 255 - $shade));
        }

        if ($like === 'blurry') {
            for ($i = 0; $i < 40; $i++) {
                imagefilter($image, IMG_FILTER_GAUSSIAN_BLUR);
            }
            $image = imagescale(imagescale($image, 40, 30, IMG_BILINEAR_FIXED), 640, 480, IMG_BILINEAR_FIXED);
        }

        if ($like === 'dark') {
            imagefilter($image, IMG_FILTER_BRIGHTNESS, -235);
        }

        ob_start();
        imagejpeg($image, null, 92);

        return UploadedFile::fake()->createWithContent('camera.jpg', (string) ob_get_clean());
    }
}
