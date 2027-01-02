<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Domain\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A platform owner created from the deployment's settings, for an operator
 * who has no shell on the server.
 */
class CreatePlatformAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        foreach (['PLATFORM_ADMIN_EMAIL', 'PLATFORM_ADMIN_PASSWORD', 'PLATFORM_ADMIN_NAME'] as $name) {
            putenv($name);
        }

        parent::tearDown();
    }

    public function test_it_creates_a_platform_owner_who_can_sign_in(): void
    {
        putenv('PLATFORM_ADMIN_EMAIL=New.Admin@Example.com');
        putenv('PLATFORM_ADMIN_PASSWORD=temporary-pass-2027');

        $this->artisan('platform:create-admin')
            ->expectsOutputToContain('new.admin@example.com was created as a platform owner')
            ->doesntExpectOutputToContain('temporary-pass-2027')
            ->assertSuccessful();

        $user = User::query()->where('email', 'new.admin@example.com')->firstOrFail();
        $this->assertTrue($user->isPlatformAdmin());
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame(['New', 'Admin'], [$user->first_name, $user->last_name]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'new.admin@example.com',
            'password' => 'temporary-pass-2027',
            'device_name' => 'admin-web',
        ])->assertOk()->assertJsonStructure(['token']);
    }

    public function test_an_existing_account_is_upgraded_and_keeps_its_password(): void
    {
        $user = User::query()->create([
            'first_name' => 'Existing',
            'last_name' => 'Person',
            'email' => 'existing@example.com',
            'password' => 'their-own-password-1',
            'status' => 'active',
        ]);

        putenv('PLATFORM_ADMIN_EMAIL=existing@example.com');
        putenv('PLATFORM_ADMIN_PASSWORD=a-different-password-2');

        $this->artisan('platform:create-admin')->assertSuccessful();

        $user->refresh();
        $this->assertTrue($user->isPlatformAdmin());
        $this->assertTrue(Hash::check('their-own-password-1', $user->password));

        // Running again on the next deploy changes nothing.
        $this->artisan('platform:create-admin')
            ->expectsOutputToContain('already a platform owner')
            ->assertSuccessful();
        $this->assertSame(1, User::query()->where('email', 'existing@example.com')->count());
    }

    public function test_nothing_is_created_without_a_long_enough_password(): void
    {
        putenv('PLATFORM_ADMIN_EMAIL=short@example.com');
        putenv('PLATFORM_ADMIN_PASSWORD=short');

        $this->artisan('platform:create-admin')->assertFailed();

        $this->assertFalse(User::query()->where('email', 'short@example.com')->exists());
    }

    public function test_it_does_nothing_when_no_email_is_set(): void
    {
        $count = User::query()->count();

        $this->artisan('platform:create-admin')
            ->expectsOutputToContain('Nothing to do')
            ->assertSuccessful();

        $this->assertSame($count, User::query()->count());
    }
}
