<?php

declare(strict_types=1);

namespace Tests\Feature\Users;

use App\Domain\Organization\Models\Organization;
use App\Domain\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * How each person likes dates and times written.
 *
 * The browser does the writing; the server only keeps the choice, so it
 * follows the person from one device to the next. Nobody's screen changes
 * until they choose: no choice reads as the style everybody saw before.
 */
class DisplayPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        ['organization' => $this->organization, 'user' => $this->user] = $this->createTenantWithAdmin();
        $this->actingAsUser($this->user, $this->organization);
    }

    public function test_somebody_who_never_chose_sees_the_style_everybody_saw_before(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.display', ['date_style' => 'medium', 'clock' => '24h']);
    }

    public function test_a_choice_is_kept_and_returned(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['date_style' => 'long', 'clock' => '12h']])
            ->assertOk()
            ->assertJsonPath('data.display', ['date_style' => 'long', 'clock' => '12h']);

        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.display.date_style', 'long');
    }

    public function test_choosing_the_clock_keeps_the_date_style_chosen_before(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['date_style' => 'dmy']])->assertOk();
        $this->patchJson('/api/v1/auth/profile', ['display' => ['clock' => '12h']])->assertOk();

        $this->assertEquals(['date_style' => 'dmy', 'clock' => '12h'], $this->user->fresh()->display_preferences);
    }

    public function test_an_unknown_style_is_refused(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['date_style' => 'klingon', 'clock' => '25h']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['display.date_style', 'display.clock']);

        $this->assertNull($this->user->fresh()->display_preferences);
    }
}
