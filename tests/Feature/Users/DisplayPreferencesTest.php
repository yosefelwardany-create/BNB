<?php

declare(strict_types=1);

namespace Tests\Feature\Users;

use App\Domain\Organization\Models\Organization;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\DisplayPreferences;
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
            ->assertJsonPath('user.display', ['date_style' => 'medium', 'clock' => '24h', 'pinned_nav' => [], 'seen_features' => [], 'temperature_unit' => 'auto', 'background_animation' => true, 'inbox_hide_held_replies' => false, 'inbox_header_details' => ['local_time']]);
    }

    public function test_a_choice_is_kept_and_returned(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['date_style' => 'long', 'clock' => '12h']])
            ->assertOk()
            ->assertJsonPath('data.display', ['date_style' => 'long', 'clock' => '12h', 'pinned_nav' => [], 'seen_features' => [], 'temperature_unit' => 'auto', 'background_animation' => true, 'inbox_hide_held_replies' => false, 'inbox_header_details' => ['local_time']]);

        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.display.date_style', 'long');
    }

    public function test_choosing_the_clock_keeps_the_date_style_chosen_before(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['date_style' => 'dmy']])->assertOk();
        $this->patchJson('/api/v1/auth/profile', ['display' => ['clock' => '12h']])->assertOk();

        $this->assertEquals(['date_style' => 'dmy', 'clock' => '12h', 'pinned_nav' => [], 'seen_features' => [], 'temperature_unit' => 'auto', 'background_animation' => true, 'inbox_hide_held_replies' => false, 'inbox_header_details' => ['local_time']], $this->user->fresh()->display_preferences);
    }

    public function test_an_unknown_style_is_refused(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['date_style' => 'klingon', 'clock' => '25h']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['display.date_style', 'display.clock']);

        $this->assertNull($this->user->fresh()->display_preferences);
    }

    /*
     * Pinned sidebar pages: the person's own, in their order, on the account
     * so they follow them from one device to the next.
     */

    public function test_pinned_pages_are_kept_in_the_order_given_and_returned(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['pinned_nav' => ['/inbox', '/', '/reports']]])
            ->assertOk()
            ->assertJsonPath('data.display.pinned_nav', ['/inbox', '/', '/reports']);

        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.display.pinned_nav', ['/inbox', '/', '/reports']);

        // Reordered: the whole list is sent again and replaces the last one.
        $this->patchJson('/api/v1/auth/profile', ['display' => ['pinned_nav' => ['/reports', '/inbox']]])
            ->assertOk()
            ->assertJsonPath('data.display.pinned_nav', ['/reports', '/inbox']);

        // And unpinning everything is a list too, not a missing key.
        $this->patchJson('/api/v1/auth/profile', ['display' => ['pinned_nav' => []]])
            ->assertOk()
            ->assertJsonPath('data.display.pinned_nav', []);
    }

    public function test_pinning_keeps_the_date_choices_and_choosing_a_date_style_keeps_the_pins(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['date_style' => 'long']])->assertOk();
        $this->patchJson('/api/v1/auth/profile', ['display' => ['pinned_nav' => ['/calendar']]])->assertOk();
        $this->patchJson('/api/v1/auth/profile', ['display' => ['clock' => '12h']])->assertOk();

        $this->assertEquals(
            ['date_style' => 'long', 'clock' => '12h', 'pinned_nav' => ['/calendar'], 'seen_features' => [], 'temperature_unit' => 'auto', 'background_animation' => true, 'inbox_hide_held_replies' => false, 'inbox_header_details' => ['local_time']],
            $this->user->fresh()->display_preferences,
        );
    }

    public function test_a_page_pinned_twice_is_kept_once(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['pinned_nav' => ['/inbox', '/guests', '/inbox']]])
            ->assertOk()
            ->assertJsonPath('data.display.pinned_nav', ['/inbox', '/guests']);
    }

    public function test_only_sidebar_pages_may_be_pinned_and_only_so_many(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['pinned_nav' => ['/inbox', 'https://example.com/elsewhere', '/admin/secret']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['display.pinned_nav.1', 'display.pinned_nav.2']);

        $this->patchJson('/api/v1/auth/profile', ['display' => ['pinned_nav' => '/inbox']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['display.pinned_nav']);

        $this->patchJson('/api/v1/auth/profile', ['display' => ['pinned_nav' => array_fill(0, DisplayPreferences::MAX_PINNED + 1, '/inbox')]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['display.pinned_nav']);

        $this->assertNull($this->user->fresh()->display_preferences);
    }

    public function test_a_stored_page_the_sidebar_no_longer_has_is_dropped_when_read(): void
    {
        $this->user->forceFill(['display_preferences' => [
            'date_style' => 'medium',
            'clock' => '24h',
            'pinned_nav' => ['/inbox', '/retired-page', 42, '/inbox', '/calendar'],
        ]])->save();

        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.display.pinned_nav', ['/inbox', '/calendar']);
    }

    public function test_the_allowed_pages_are_exactly_the_sidebar_s(): void
    {
        // The sidebar is drawn in the browser; this is the list it is drawn
        // from. A page added there and not here could never be pinned, and
        // one removed there would linger here.
        $layout = (string) file_get_contents(base_path('frontend/src/components/AppLayout.tsx'));
        $navigation = substr($layout, (int) strpos($layout, 'const NAVIGATION'), (int) strpos($layout, 'const STATUS_COLOURS') - (int) strpos($layout, 'const NAVIGATION'));

        preg_match_all("/\\bto: '([^']+)'/", $navigation, $matches);

        $this->assertNotEmpty($matches[1]);
        $this->assertEqualsCanonicalizing($matches[1], DisplayPreferences::NAV_PATHS);
        $this->assertLessThanOrEqual(DisplayPreferences::MAX_PINNED, count(DisplayPreferences::NAV_PATHS));
    }

    /*
     * "New" labels a person has dismissed or used. Kept on the account so a
     * label put away on the laptop stays away on the phone.
     */

    public function test_nobody_has_seen_a_new_feature_until_they_do(): void
    {
        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.display.seen_features', []);
    }

    public function test_seen_features_are_added_to_what_was_seen_before_never_replacing_it(): void
    {
        // Two tabs each putting a different label away must not undo each other.
        $this->patchJson('/api/v1/auth/profile', ['display' => ['seen_features' => ['inbox-translation']]])
            ->assertOk()
            ->assertJsonPath('data.display.seen_features', ['inbox-translation']);

        $this->patchJson('/api/v1/auth/profile', ['display' => ['seen_features' => ['reports-charts', 'inbox-translation']]])
            ->assertOk()
            ->assertJsonPath('data.display.seen_features', ['inbox-translation', 'reports-charts']);
    }

    public function test_marking_a_feature_seen_keeps_the_other_display_choices(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['clock' => '12h', 'pinned_nav' => ['/inbox']]])->assertOk();
        $this->patchJson('/api/v1/auth/profile', ['display' => ['seen_features' => ['pricing-redesign']]])->assertOk();

        $this->assertEquals(
            ['date_style' => 'medium', 'clock' => '12h', 'pinned_nav' => ['/inbox'], 'seen_features' => ['pricing-redesign'], 'temperature_unit' => 'auto', 'background_animation' => true, 'inbox_hide_held_replies' => false, 'inbox_header_details' => ['local_time']],
            $this->user->fresh()->display_preferences,
        );
    }

    public function test_a_save_builds_on_what_is_stored_not_on_the_copy_the_request_started_with(): void
    {
        // A pin saved by another request after this one loaded the person: a
        // "New" label put away at the same moment must not wipe it.
        User::query()->whereKey($this->user->getKey())->update([
            'display_preferences' => json_encode(['pinned_nav' => ['/inbox']]),
        ]);

        $this->patchJson('/api/v1/auth/profile', ['display' => ['seen_features' => ['pinned-nav']]])->assertOk();

        $stored = $this->user->fresh()->display_preferences;
        $this->assertSame(['/inbox'], $stored['pinned_nav']);
        $this->assertSame(['pinned-nav'], $stored['seen_features']);
    }

    public function test_a_feature_key_must_be_a_short_plain_name(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['seen_features' => ['Inbox Translation']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('display.seen_features.0');

        $this->patchJson('/api/v1/auth/profile', ['display' => ['seen_features' => [str_repeat('a', 61)]]])
            ->assertUnprocessable();

        $this->patchJson('/api/v1/auth/profile', ['display' => ['seen_features' => 'inbox-translation']])
            ->assertUnprocessable();
    }

    public function test_the_seen_list_keeps_only_the_most_recent_when_it_grows_long(): void
    {
        $old = array_map(static fn (int $i): string => "feature-{$i}", range(1, DisplayPreferences::MAX_SEEN));
        $this->user->forceFill(['display_preferences' => ['seen_features' => $old]])->save();

        $this->patchJson('/api/v1/auth/profile', ['display' => ['seen_features' => ['brand-new']]])->assertOk();

        $seen = $this->user->fresh()->display_preferences['seen_features'];
        $this->assertCount(DisplayPreferences::MAX_SEEN, $seen);
        $this->assertSame('brand-new', end($seen));
        $this->assertNotContains('feature-1', $seen);
    }

    /*
     * The dashboard's weather in °C or °F, and the faint moving background.
     * Neither changes anything for somebody who never chooses: Automatic and
     * on.
     */

    public function test_the_temperature_unit_is_automatic_until_somebody_chooses(): void
    {
        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.display.temperature_unit', 'auto');

        $this->patchJson('/api/v1/auth/profile', ['display' => ['temperature_unit' => 'f']])
            ->assertOk()
            ->assertJsonPath('data.display.temperature_unit', 'f');

        $this->patchJson('/api/v1/auth/profile', ['display' => ['temperature_unit' => 'kelvin']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('display.temperature_unit');

        $this->assertSame('f', $this->user->fresh()->display_preferences['temperature_unit']);
    }

    public function test_the_background_animation_is_on_until_somebody_turns_it_off_and_is_kept_as_a_true_or_false(): void
    {
        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.display.background_animation', true);

        $this->patchJson('/api/v1/auth/profile', ['display' => ['background_animation' => '0']])
            ->assertOk()
            ->assertJsonPath('data.display.background_animation', false);

        $this->assertFalse($this->user->fresh()->display_preferences['background_animation']);

        $this->patchJson('/api/v1/auth/profile', ['display' => ['background_animation' => 'sometimes']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('display.background_animation');
    }

    public function test_choosing_the_new_settings_keeps_the_pins_and_the_seen_labels(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['pinned_nav' => ['/inbox'], 'seen_features' => ['pinned-nav']]])->assertOk();
        $this->patchJson('/api/v1/auth/profile', ['display' => ['temperature_unit' => 'c', 'background_animation' => false, 'inbox_hide_held_replies' => false, 'inbox_header_details' => ['local_time']]])->assertOk();

        $stored = $this->user->fresh()->display_preferences;
        $this->assertSame(['/inbox'], $stored['pinned_nav']);
        $this->assertSame(['pinned-nav'], $stored['seen_features']);
        $this->assertSame('c', $stored['temperature_unit']);
        $this->assertFalse($stored['background_animation']);
    }

    public function test_the_inbox_shows_held_replies_and_the_local_time_until_somebody_chooses_otherwise(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertJsonPath('user.display.inbox_hide_held_replies', false)
            ->assertJsonPath('user.display.inbox_header_details', ['local_time']);
    }

    public function test_the_inbox_choices_are_kept_and_leave_the_other_choices_alone(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['date_style' => 'dmy', 'pinned_nav' => ['/inbox']]])->assertOk();

        $this->patchJson('/api/v1/auth/profile', ['display' => ['inbox_hide_held_replies' => '1']])
            ->assertOk()
            ->assertJsonPath('data.display.inbox_hide_held_replies', true);
        $this->assertTrue($this->user->fresh()->display_preferences['inbox_hide_held_replies']);

        // Kept in the header's own order, each once, whatever order they came in.
        $this->patchJson('/api/v1/auth/profile', ['display' => ['inbox_header_details' => ['money', 'channel', 'money', 'code']]])
            ->assertOk()
            ->assertJsonPath('data.display.inbox_header_details', ['channel', 'code', 'money'])
            ->assertJsonPath('data.display.inbox_hide_held_replies', true)
            ->assertJsonPath('data.display.date_style', 'dmy')
            ->assertJsonPath('data.display.pinned_nav', ['/inbox']);

        // None at all is a choice too: the essentials alone.
        $this->patchJson('/api/v1/auth/profile', ['display' => ['inbox_header_details' => []]])
            ->assertOk()
            ->assertJsonPath('data.display.inbox_header_details', []);
        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.display.inbox_header_details', []);
    }

    public function test_the_header_details_are_exactly_the_inbox_s_in_its_order(): void
    {
        // The header is drawn in the browser from this list; a detail added
        // there and not here could never be chosen.
        $source = (string) file_get_contents(base_path('frontend/src/components/inbox/inboxDisplay.ts'));
        $list = substr($source, (int) strpos($source, 'export const HEADER_DETAILS'), (int) strpos($source, 'export const DEFAULT_HEADER_DETAILS') - (int) strpos($source, 'export const HEADER_DETAILS'));

        preg_match_all("/\\bvalue: '([^']+)'/", $list, $matches);

        $this->assertSame(DisplayPreferences::INBOX_HEADER_DETAILS, $matches[1]);
    }

    public function test_only_known_header_details_are_accepted(): void
    {
        $this->patchJson('/api/v1/auth/profile', ['display' => ['inbox_header_details' => ['channel', 'passport_number']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('display.inbox_header_details.1');
        $this->patchJson('/api/v1/auth/profile', ['display' => ['inbox_hide_held_replies' => 'sometimes']])
            ->assertUnprocessable();

        $this->assertSame(['local_time'], DisplayPreferences::resolve($this->user->fresh()->display_preferences)['inbox_header_details']);
        // Something stored that the header no longer knows is dropped when read.
        $this->assertSame(['code'], DisplayPreferences::resolve(['inbox_header_details' => ['retired', 'code']])['inbox_header_details']);
    }
}
