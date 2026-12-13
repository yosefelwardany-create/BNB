<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\Concerns;

use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskChecklistItem;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * A small portfolio for the cleaner portal: a host who runs the day, two
 * cleaners, a property with a way in, and a turnover clean given to Rita.
 *
 * Every name, address, number and code here is invented.
 */
trait BuildsCleanerPortal
{
    use BuildsTurnovers;

    protected Organization $organization;

    protected Property $property;

    protected User $host;

    protected User $rita;

    protected User $omar;

    protected Task $task;

    protected function buildPortal(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12 09:00:00', 'UTC'));
        Storage::fake('local');
        Storage::fake('attachments');
        Http::fake();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'Europe/Lisbon']);
        $this->host = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER], ['first_name' => 'Nora', 'last_name' => 'Vale']);
        $this->rita = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Rita', 'last_name' => 'Moss']);
        $this->omar = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Omar', 'last_name' => 'Lind']);

        $this->property = $this->propertyIn($this->organization, 'Europe/Lisbon', [
            'name' => 'Alfama Loft',
            'address_line_1' => '12 Rua Inventada',
            'city' => 'Lisbon',
            'postal_code' => '1100-000',
            'country_code' => 'PT',
            'cleaner_access_notes' => 'Lockbox left of the blue door. Park in bay 4.',
        ]);

        $this->task = $this->cleanFor($this->rita, $this->localDate($this->property));
    }

    /** A departure on the given local day, its clean given to somebody. */
    protected function cleanFor(User $cleaner, string $checkOut, ?Property $property = null, array $stay = []): Task
    {
        $property ??= $this->property;
        $checkIn = CarbonImmutable::parse($checkOut)->subDays(3)->toDateString();
        $task = $this->turnoverFor($this->stay($property, $checkIn, $checkOut, $stay));
        $this->app->make(TaskService::class)->assign($task, $cleaner->getKey());

        return $task->fresh();
    }

    /**
     * @param  list<array{label: string, section?: string, proof?: string|null}>  $items
     */
    protected function checklist(Task $task, array $items): void
    {
        foreach (array_values($items) as $position => $item) {
            TaskChecklistItem::query()->create([
                'organization_id' => $task->organization_id,
                'task_id' => $task->getKey(),
                'section' => $item['section'] ?? null,
                'label' => $item['label'],
                'position' => $position,
                'proof' => $item['proof'] ?? null,
            ]);
        }
    }

    protected function portal(User $as, string $path = '', array $query = []): string
    {
        $url = '/api/v1/cleaner/turnovers'.$path;

        return $query === [] ? $url : $url.'?'.http_build_query($query);
    }

    /** A photo a phone would send: JPEG bytes, whatever it is called. */
    protected function jpeg(string $name = 'kitchen.jpg', int $kilobytes = 0): UploadedFile
    {
        $bytes = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00".str_repeat("\x00", 256 + $kilobytes * 1024);

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    /** A walkthrough video: an MP4 container's opening box, and padding. */
    protected function mp4(string $name = 'walkthrough.mp4', int $kilobytes = 0): UploadedFile
    {
        $bytes = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08free".str_repeat("\x00", 256 + $kilobytes * 1024);

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    /** A QuickTime movie, as an iPhone records one. */
    protected function mov(string $name = 'walkthrough.mov'): UploadedFile
    {
        $bytes = "\x00\x00\x00\x14ftypqt  \x00\x00\x00\x00qt  \x00\x00\x00\x08wide".str_repeat("\x00", 256);

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }
}
