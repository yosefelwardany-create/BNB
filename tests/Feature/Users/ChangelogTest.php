<?php

declare(strict_types=1);

namespace Tests\Feature\Users;

use App\Domain\Organization\Models\Organization;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\Changelog;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "What's New" (config/changelog.php): public releases for the person's role,
 * shown once, and internal ones never.
 */
class ChangelogTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $host;

    protected function setUp(): void
    {
        parent::setUp();

        ['organization' => $this->organization, 'user' => $this->host] = $this->createTenantWithAdmin();

        config(['changelog.releases' => [
            $this->release('2026-12-12-internal', '2026-12-12', 'internal', ['all']),
            $this->release('2026-12-11-hosts', '2026-12-11', 'public', ['host']),
            $this->release('2026-12-10-cleaners', '2026-12-10', 'public', ['cleaner']),
            $this->release('2026-12-09-everyone', '2026-12-09', 'public', ['all']),
        ]]);
    }

    public function test_internal_releases_are_never_returned(): void
    {
        $this->actingAsUser($this->host, $this->organization);

        $response = $this->getJson('/api/v1/changelog')->assertOk();

        $this->assertSame(['2026-12-11-hosts', '2026-12-09-everyone'], array_column($response->json('releases'), 'id'));
        $this->assertNotContains('2026-12-12-internal', array_column($response->json('unseen_releases'), 'id'));
        $response->assertJsonPath('latest_id', '2026-12-11-hosts');
        $this->assertStringNotContainsString('internal', $response->getContent());
    }

    public function test_a_release_without_a_visibility_is_treated_as_internal(): void
    {
        $release = $this->release('2026-12-13-forgot', '2026-12-13', 'public', ['all']);
        unset($release['visibility']);
        config(['changelog.releases' => [$release]]);

        $this->actingAsUser($this->host, $this->organization);

        $this->getJson('/api/v1/changelog')
            ->assertOk()
            ->assertJsonPath('releases', [])
            ->assertJsonPath('latest_id', null)
            ->assertJsonPath('has_unseen', false);
    }

    public function test_an_internal_only_deploy_never_sets_has_unseen(): void
    {
        $this->actingAsUser($this->host, $this->organization);
        $this->postJson('/api/v1/changelog/seen')->assertOk()->assertJsonPath('has_unseen', false);

        // The next deploy adds only internal entries, newest first.
        config(['changelog.releases' => [
            $this->release('2026-12-14-refactor', '2026-12-14', 'internal', ['all']),
            $this->release('2026-12-13-indexes', '2026-12-13', 'internal', ['host']),
            ...config('changelog.releases'),
        ]]);

        $this->getJson('/api/v1/changelog')
            ->assertOk()
            ->assertJsonPath('has_unseen', false)
            ->assertJsonPath('unseen_releases', [])
            ->assertJsonPath('latest_id', '2026-12-11-hosts');
    }

    public function test_marking_an_internal_release_seen_is_refused(): void
    {
        $this->actingAsUser($this->host, $this->organization);

        $this->postJson('/api/v1/changelog/seen', ['release_id' => '2026-12-12-internal'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('release_id');

        $this->assertNull($this->host->fresh()->last_seen_changelog_id);
    }

    public function test_each_role_sees_only_the_releases_for_it(): void
    {
        $cleaner = $this->createUser($this->organization, [RoleRegistry::CLEANER]);
        $this->actingAsUser($cleaner, $this->organization);

        $this->getJson('/api/v1/changelog')
            ->assertOk()
            ->assertJsonPath('latest_id', '2026-12-10-cleaners')
            ->assertJsonPath('has_unseen', true);

        $this->assertSame(
            ['2026-12-10-cleaners', '2026-12-09-everyone'],
            array_column($this->getJson('/api/v1/changelog')->json('releases'), 'id'),
        );

        // A cleaner cannot put away a host-only release.
        $this->postJson('/api/v1/changelog/seen', ['release_id' => '2026-12-11-hosts'])->assertUnprocessable();
    }

    public function test_a_client_sees_client_and_everyone_releases_only(): void
    {
        config(['changelog.releases' => [
            $this->release('2026-12-11-hosts', '2026-12-11', 'public', ['host']),
            $this->release('2026-12-10-clients', '2026-12-10', 'public', ['client']),
            $this->release('2026-12-09-everyone', '2026-12-09', 'public', ['all']),
        ]]);

        ['organization' => $organization, 'user' => $client] = $this->createClientOrganization();
        $this->actingAsUser($client, $organization);

        $this->assertSame(
            ['2026-12-10-clients', '2026-12-09-everyone'],
            array_column($this->getJson('/api/v1/changelog')->assertOk()->json('releases'), 'id'),
        );
    }

    public function test_the_platform_owner_without_an_account_sees_host_releases(): void
    {
        $this->actingAs($this->createPlatformAdmin(), 'sanctum');

        $this->assertSame(
            ['2026-12-11-hosts', '2026-12-09-everyone'],
            array_column($this->getJson('/api/v1/changelog')->assertOk()->json('releases'), 'id'),
        );
    }

    public function test_marking_seen_clears_has_unseen(): void
    {
        $this->actingAsUser($this->host, $this->organization);

        $this->getJson('/api/v1/changelog')
            ->assertJsonPath('has_unseen', true)
            ->assertJsonPath('last_seen_id', null);
        $this->assertCount(2, $this->getJson('/api/v1/changelog')->json('unseen_releases'));

        $this->postJson('/api/v1/changelog/seen', ['release_id' => '2026-12-11-hosts'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('last_seen_changelog_id', '2026-12-11-hosts')
            ->assertJsonPath('has_unseen', false);

        $this->assertSame('2026-12-11-hosts', $this->host->fresh()->last_seen_changelog_id);
        $this->getJson('/api/v1/changelog')
            ->assertJsonPath('has_unseen', false)
            ->assertJsonPath('unseen_releases', []);
    }

    public function test_marking_seen_without_an_id_puts_away_the_latest(): void
    {
        $this->actingAsUser($this->host, $this->organization);

        $this->postJson('/api/v1/changelog/seen')
            ->assertOk()
            ->assertJsonPath('last_seen_changelog_id', '2026-12-11-hosts');
    }

    public function test_marking_an_older_release_seen_never_moves_the_marker_back(): void
    {
        $this->actingAsUser($this->host, $this->organization);

        $this->postJson('/api/v1/changelog/seen', ['release_id' => '2026-12-11-hosts'])->assertOk();
        $this->postJson('/api/v1/changelog/seen', ['release_id' => '2026-12-09-everyone'])
            ->assertOk()
            ->assertJsonPath('last_seen_changelog_id', '2026-12-11-hosts')
            ->assertJsonPath('has_unseen', false);
    }

    public function test_a_newer_public_release_brings_has_unseen_back(): void
    {
        $this->actingAsUser($this->host, $this->organization);
        $this->postJson('/api/v1/changelog/seen')->assertOk();

        config(['changelog.releases' => [
            $this->release('2026-12-15-round-10', '2026-12-15', 'public', ['host']),
            ...config('changelog.releases'),
        ]]);

        $response = $this->getJson('/api/v1/changelog')
            ->assertOk()
            ->assertJsonPath('has_unseen', true)
            ->assertJsonPath('latest_id', '2026-12-15-round-10');

        $this->assertSame(['2026-12-15-round-10'], array_column($response->json('unseen_releases'), 'id'));
    }

    public function test_a_newer_release_for_another_role_does_not_bring_it_back(): void
    {
        $this->actingAsUser($this->host, $this->organization);
        $this->postJson('/api/v1/changelog/seen')->assertOk();

        config(['changelog.releases' => [
            $this->release('2026-12-15-cleaners', '2026-12-15', 'public', ['cleaner']),
            ...config('changelog.releases'),
        ]]);

        $this->getJson('/api/v1/changelog')->assertOk()->assertJsonPath('has_unseen', false);
    }

    public function test_a_marker_whose_release_was_removed_still_orders_by_its_date(): void
    {
        $this->host->forceFill(['last_seen_changelog_id' => '2026-12-10-removed'])->save();
        $this->actingAsUser($this->host, $this->organization);

        $this->assertSame(
            ['2026-12-11-hosts'],
            array_column($this->getJson('/api/v1/changelog')->json('unseen_releases'), 'id'),
        );
    }

    public function test_the_changelog_needs_a_signed_in_person(): void
    {
        $this->getJson('/api/v1/changelog')->assertUnauthorized();
        $this->postJson('/api/v1/changelog/seen')->assertUnauthorized();
    }

    /**
     * The real registry, as shipped: a mistake here fails CI instead of
     * reaching anybody.
     */
    public function test_the_shipped_registry_is_well_formed(): void
    {
        $shipped = require base_path('config/changelog.php');
        $releases = $shipped['releases'];

        $this->assertNotEmpty($releases);

        $ids = array_column($releases, 'id');
        $this->assertSame(array_values(array_unique($ids)), $ids, 'Release ids must be unique.');

        $previousDate = null;

        foreach ($releases as $release) {
            $where = 'Release '.($release['id'] ?? '?');

            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}[a-z0-9-]*$/', $release['id'], $where.': id starts with its date.');
            $this->assertStringStartsWith($release['date'], $release['id'], $where.': id starts with its date.');
            $this->assertNotFalse(\DateTimeImmutable::createFromFormat('!Y-m-d', $release['date']), $where.': date is YYYY-MM-DD.');
            $this->assertNotSame('', trim($release['title']), $where.': title.');
            $this->assertContains($release['visibility'] ?? null, Changelog::VISIBILITIES, $where.': visibility.');
            $this->assertNotEmpty($release['audience'], $where.': audience.');

            foreach ($release['audience'] as $audience) {
                $this->assertContains($audience, Changelog::knownAudiences(), $where.": unknown audience '{$audience}'.");
            }

            $this->assertNotEmpty($release['items'], $where.': items.');

            foreach ($release['items'] as $item) {
                $this->assertContains($item['category'], Changelog::CATEGORIES, $where.': item category.');
                $this->assertNotSame('', trim($item['title']), $where.': item title.');
                $this->assertNotSame('', trim($item['description']), $where.': item description.');
            }

            if ($previousDate !== null) {
                $this->assertLessThanOrEqual($previousDate, $release['date'], $where.': newest first.');
            }

            $previousDate = $release['date'];
        }
    }

    public function test_the_shipped_round_9_reaches_hosts_and_cleaners_and_hides_its_internal_entry(): void
    {
        config(['changelog.releases' => (require base_path('config/changelog.php'))['releases']]);

        $this->actingAsUser($this->host, $this->organization);
        $hostIds = array_column($this->getJson('/api/v1/changelog')->json('releases'), 'id');
        $this->assertContains('2026-12-13-round-9', $hostIds);
        $this->assertNotContains('2026-12-13-round-9-cleaners', $hostIds);
        $this->assertNotContains('2026-12-13-round-9-internal', $hostIds);

        $cleaner = $this->createUser($this->organization, [RoleRegistry::CLEANER]);
        $this->actingAsUser($cleaner, $this->organization);
        $cleanerIds = array_column($this->getJson('/api/v1/changelog')->json('releases'), 'id');
        $this->assertContains('2026-12-13-round-9-cleaners', $cleanerIds);
        $this->assertNotContains('2026-12-13-round-9', $cleanerIds);
        $this->assertNotContains('2026-12-13-round-9-internal', $cleanerIds);
    }

    /**
     * @param  list<string>  $audience
     * @return array<string, mixed>
     */
    private function release(string $id, string $date, string $visibility, array $audience): array
    {
        return [
            'id' => $id,
            'date' => $date,
            'title' => "Release {$id}",
            'visibility' => $visibility,
            'audience' => $audience,
            'items' => [
                ['category' => 'new', 'title' => "Item of {$id}", 'description' => 'Something people can now do.'],
            ],
        ];
    }
}
