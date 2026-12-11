<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Agents\Models\AgentActivity;
use App\Domain\Availability\Models\CalendarBlock;
use App\Domain\Channels\Jobs\PreapproveInquiryAutomatically;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Channels\Services\InquiryAnswers;
use App\Domain\Channels\Services\InquiryAutoApproval;
use App\Domain\Guests\Models\Guest;
use App\Domain\Listings\Models\Listing;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The property's agent pre-approving Airbnb inquiries on its own.
 *
 * Off until a person switches it on for the property; then only Channex
 * inquiries that arrive after that and after go-live, only a pre-approval,
 * only once, and only when Habitat's own calendar could sell the nights.
 * Anything else is left for a person with why. Channex is faked; every name
 * and id here is made up.
 */
class InquiryAutoApprovalTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private Listing $listing;

    private ChannelAccount $account;

    private User $manager;

    private int $events = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);
        $this->property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'currency' => 'CAD',
            'max_occupancy' => 6,
            'settings' => ['agent' => ['enabled' => true, 'bot_name' => 'Alex']],
        ]);
        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'currency' => 'CAD',
            'minimum_nights' => 2,
            'maximum_nights' => 10,
            'max_occupancy' => 4,
        ]);
        $this->account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key'],
        ]);
        ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $this->account->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'external_listing_id' => 'room-type-0001',
        ]);
        $this->manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);

        $this->goLiveAt(now()->subDays(3));

        Http::preventStrayRequests();
        Http::fake(['*/live_feed/*/resolve' => Http::response(['data' => ['type' => 'live_feed_event', 'attributes' => ['event' => 'inquiry']]])]);
    }

    // ------------------------------------------------------------------
    // The setting
    // ------------------------------------------------------------------

    public function test_it_is_off_until_a_person_switches_it_on_and_records_who_and_when(): void
    {
        $this->actingAsUser($this->manager, $this->organization)->getJson($this->agentUrl())
            ->assertOk()
            ->assertJsonPath('data.inquiry_preapproval.enabled', false)
            ->assertJsonPath('data.inquiry_preapproval.supported', true);

        $this->travelTo($switchedOn = CarbonImmutable::parse('2026-12-01 09:30:00'));
        $this->switchOn()
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.authorized_by.id', $this->manager->getKey())
            ->assertJsonPath('data.authorized_by.name', $this->manager->name);
        $this->travelBack();

        $agent = $this->property->fresh()->settings['agent'];
        $this->assertTrue($agent['auto_preapprove_inquiries']);
        $this->assertSame($this->manager->getKey(), $agent['auto_preapprove_authorized_by']);
        $this->assertTrue(CarbonImmutable::parse($agent['auto_preapprove_since'])->equalTo($switchedOn));
        // The rest of the agent's settings are left as they were.
        $this->assertSame('Alex', $agent['bot_name']);
        $this->assertTrue($agent['enabled']);

        $this->actingAsUser($this->manager, $this->organization)->patchJson($this->agentUrl('inquiry-preapproval'), ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.authorized_by', null);
    }

    public function test_only_someone_who_configures_the_property_and_messages_guests_may_switch_it(): void
    {
        $this->switchOn($this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]))->assertForbidden();
        $this->switchOn($this->createUser($this->organization, [RoleRegistry::READ_ONLY]))->assertForbidden();

        $this->assertFalse(app(InquiryAutoApproval::class)->enabledFor($this->property->fresh()));
    }

    public function test_hostex_cannot_pre_approve_so_it_cannot_be_switched_on_and_says_why(): void
    {
        ChannelListing::query()->delete();
        $hostex = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'hostex',
            'name' => 'Hostex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key'],
        ]);
        ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $hostex->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'external_listing_id' => 'hostex-0001',
        ]);

        $this->actingAsUser($this->manager, $this->organization)->getJson($this->agentUrl())
            ->assertJsonPath('data.inquiry_preapproval.supported', false)
            ->assertJsonPath('data.inquiry_preapproval.unsupported_reason', 'This property’s Airbnb inquiries come through Hostex, which cannot pre-approve from Habitat. Answer them on Airbnb.');

        $this->switchOn()->assertUnprocessable();
        $this->assertFalse(app(InquiryAutoApproval::class)->enabledFor($this->property->fresh()));

        // Even if the setting were there, a Hostex inquiry is not the agent's.
        $this->enable(now()->subDay());
        $inquiry = $this->inquiry(['source' => 'hostex', 'channel_account_id' => $hostex->getKey()]);
        $this->runJob($inquiry);

        Http::assertNothingSent();
        $this->assertSame(ReservationStatus::Inquiry, $inquiry->fresh()->status);
        $this->assertArrayNotHasKey(InquiryAutoApproval::META, $inquiry->fresh()->source_metadata ?? []);
    }

    // ------------------------------------------------------------------
    // An inquiry arriving
    // ------------------------------------------------------------------

    public function test_a_new_inquiry_for_free_nights_is_pre_approved_by_the_agent_and_recorded(): void
    {
        $this->enable(now()->subDay());
        $inquiry = $this->inquiry();

        $this->runJob($inquiry);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/live_feed/'.$this->eventOf($inquiry).'/resolve')
            && $request->data() === ['resolution' => ['type' => 'preapproval', 'block_instant_booking' => true]]);

        $fresh = $inquiry->fresh();
        $this->assertSame(ReservationStatus::PreApproved, $fresh->status);
        $answer = $fresh->source_metadata[InquiryAnswers::META];
        $this->assertSame('preapproval', $answer['type']);
        $this->assertTrue($answer['by_agent']);
        $this->assertSame('Alex', $answer['answered_by']);
        $this->assertNull($answer['answered_by_id'] ?? null);
        $this->assertSame($this->manager->getKey(), $answer['authorized_by_id']);
        $this->assertSame('preapproved', $fresh->source_metadata[InquiryAutoApproval::META]['status']);

        $activity = AgentActivity::query()->where('reservation_id', $inquiry->getKey())->sole();
        $this->assertSame(AgentActivity::KIND_ACTED, $activity->kind);
        $this->assertTrue($activity->is_autonomous);
        $this->assertSame('preapprove_inquiry', $activity->detail['action']);
        $this->assertStringContainsString('Pre-approved Marta Example’s inquiry', $activity->summary);

        $this->assertSame(1, Notification::query()->where('type', 'agent.preapproved')->count());

        // Shown on the inquiry as answered by the agent, so the card can go.
        $this->actingAsUser($this->manager, $this->organization)->getJson('/api/v1/reservations/'.$inquiry->getKey())
            ->assertOk()
            ->assertJsonPath('data.inquiry_answer.sent.type', 'preapproval')
            ->assertJsonPath('data.inquiry_answer.sent.by_agent', true)
            ->assertJsonPath('data.inquiry_answer.sent.answered_by', 'Alex')
            ->assertJsonPath('data.inquiry_answer.auto', null);
    }

    public function test_nothing_happens_while_it_is_off(): void
    {
        Queue::fake();
        $inquiry = $this->inquiry();

        app(InquiryAutoApproval::class)->consider($inquiry);
        Queue::assertNothingPushed();

        $this->runJob($inquiry);

        Http::assertNothingSent();
        $this->assertSame(ReservationStatus::Inquiry, $inquiry->fresh()->status);
        $this->assertArrayNotHasKey(InquiryAutoApproval::META, $inquiry->fresh()->source_metadata ?? []);
        $this->assertSame(0, AgentActivity::query()->count());
    }

    public function test_an_agent_switched_off_pre_approves_nothing(): void
    {
        $this->enable(now()->subDay());
        $settings = $this->property->fresh()->settings;
        $settings['agent']['enabled'] = false;
        $this->property->forceFill(['settings' => $settings])->save();
        $inquiry = $this->inquiry();

        $this->runJob($inquiry);

        Http::assertNothingSent();
        $this->assertSame(ReservationStatus::Inquiry, $inquiry->fresh()->status);
    }

    public function test_switching_it_on_sends_new_inquiries_to_the_agent_in_the_background(): void
    {
        Queue::fake();
        $this->enable(now()->subDay());

        app(InquiryAutoApproval::class)->consider($this->inquiry());
        app(InquiryAutoApproval::class)->consider($this->inquiry(['status' => ReservationStatus::Confirmed->value]));

        Queue::assertPushed(PreapproveInquiryAutomatically::class, 1);
    }

    public function test_an_inquiry_from_before_it_was_switched_on_or_before_go_live_is_left_alone(): void
    {
        $this->enable(now()->subHour());
        $before = $this->inquiry(['booked_at' => now()->subHours(2)]);
        $this->runJob($before);

        $this->enable(now()->subDays(5));
        $this->goLiveAt(now()->subHour());
        $beforeGoLive = $this->inquiry(['booked_at' => now()->subHours(3)]);
        $this->runJob($beforeGoLive);

        Http::assertNothingSent();
        foreach ([$before, $beforeGoLive] as $inquiry) {
            $this->assertSame(ReservationStatus::Inquiry, $inquiry->fresh()->status);
            $this->assertArrayNotHasKey(InquiryAutoApproval::META, $inquiry->fresh()->source_metadata ?? []);
        }
        $this->assertSame(0, AgentActivity::query()->count());
    }

    public function test_nights_that_are_blocked_or_booked_are_left_for_a_person_with_why(): void
    {
        $this->enable(now()->subDay());

        CalendarBlock::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'kind' => CalendarBlock::KIND_OWNER_STAY,
            'start_date' => now()->addDays(21)->toDateString(),
            'end_date' => now()->addDays(22)->toDateString(),
        ]);
        $blocked = $this->inquiry();
        $this->runJob($blocked);

        Http::assertNothingSent();
        $fresh = $blocked->fresh();
        $this->assertSame(ReservationStatus::Inquiry, $fresh->status);
        $this->assertSame('skipped', $fresh->source_metadata[InquiryAutoApproval::META]['status']);
        $this->assertStringContainsString('Those dates are blocked', implode(' ', $fresh->source_metadata[InquiryAutoApproval::META]['reasons']));

        $activity = AgentActivity::query()->where('reservation_id', $blocked->getKey())->sole();
        $this->assertSame(AgentActivity::KIND_HELD, $activity->kind);
        $this->assertStringContainsString('for a person', $activity->summary);
        $this->assertSame(1, Notification::query()->where('type', 'agent.inquiry_held')->count());

        $this->actingAsUser($this->manager, $this->organization)->getJson('/api/v1/reservations/'.$blocked->getKey())
            ->assertJsonPath('data.inquiry_answer.auto.status', 'skipped')
            ->assertJsonPath('data.inquiry_answer.can_preapprove', true);

        // Nights somebody has booked are not for sale either.
        $this->inquiry([
            'status' => ReservationStatus::Confirmed->value,
            'external_reservation_id' => 'booking-0001',
            'confirmation_code' => 'T-BOOKED01',
            'check_in_date' => now()->addDays(30)->toDateString(),
            'check_out_date' => now()->addDays(33)->toDateString(),
            'nights' => 3,
        ]);
        $booked = $this->inquiry(['check_in_date' => now()->addDays(31)->toDateString(), 'check_out_date' => now()->addDays(34)->toDateString(), 'nights' => 3]);
        $this->runJob($booked);

        Http::assertNothingSent();
        $this->assertStringContainsString('Booking T-BOOKED01 already has', implode(' ', $booked->fresh()->source_metadata[InquiryAutoApproval::META]['reasons']));
    }

    public function test_a_stay_the_rooms_minimum_or_maximum_does_not_allow_is_left_for_a_person(): void
    {
        $this->enable(now()->subDay());

        $tooShort = $this->inquiry(['check_in_date' => now()->addDays(40)->toDateString(), 'check_out_date' => now()->addDays(41)->toDateString(), 'nights' => 1]);
        $tooLong = $this->inquiry(['check_in_date' => now()->addDays(60)->toDateString(), 'check_out_date' => now()->addDays(75)->toDateString(), 'nights' => 15]);
        $this->runJob($tooShort);
        $this->runJob($tooLong);

        Http::assertNothingSent();
        $this->assertStringContainsString('minimum stay of 2 nights', implode(' ', $tooShort->fresh()->source_metadata[InquiryAutoApproval::META]['reasons']));
        $this->assertStringContainsString('maximum stay is 10 nights', implode(' ', $tooLong->fresh()->source_metadata[InquiryAutoApproval::META]['reasons']));
    }

    public function test_an_inquiry_already_answered_is_never_answered_again(): void
    {
        $this->enable(now()->subDay());
        $inquiry = $this->inquiry();

        app(InquiryAnswers::class)->preapprove($inquiry, $this->manager);
        Http::assertSentCount(1);

        $this->runJob($inquiry);

        Http::assertSentCount(1);
        $this->assertSame(ReservationStatus::PreApproved, $inquiry->fresh()->status);
        $this->assertFalse($inquiry->fresh()->source_metadata[InquiryAnswers::META]['by_agent'] ?? false);
        $this->assertSame(0, AgentActivity::query()->count());
    }

    public function test_two_copies_of_the_job_pre_approve_once(): void
    {
        $this->enable(now()->subDay());
        $inquiry = $this->inquiry();

        $this->runJob($inquiry);
        $this->runJob($inquiry);

        Http::assertSentCount(1);
        $this->assertSame(1, AgentActivity::query()->where('reservation_id', $inquiry->getKey())->count());
        $this->assertSame(1, Notification::query()->where('type', 'agent.preapproved')->count());
    }

    public function test_while_a_person_is_answering_it_the_agent_waits_and_sends_nothing(): void
    {
        $this->enable(now()->subDay());
        $inquiry = $this->inquiry();

        $lock = app(InquiryAnswers::class)->lock($inquiry);
        $this->assertTrue($lock->get());

        try {
            $this->runJob($inquiry);
        } finally {
            $lock->release();
        }

        Http::assertNothingSent();
        $this->assertArrayNotHasKey(InquiryAutoApproval::META, $inquiry->fresh()->source_metadata ?? []);
    }

    public function test_the_agent_stops_when_the_person_who_switched_it_on_no_longer_could(): void
    {
        $this->enable(now()->subDay(), $this->createUser($this->organization, [RoleRegistry::READ_ONLY]));
        $inquiry = $this->inquiry();

        $this->runJob($inquiry);

        Http::assertNothingSent();
        $this->assertSame('skipped', $inquiry->fresh()->source_metadata[InquiryAutoApproval::META]['status']);
    }

    // ------------------------------------------------------------------

    private function enable(\DateTimeInterface $since, ?User $by = null): void
    {
        $settings = $this->property->fresh()->settings;
        $settings['agent'] = [...($settings['agent'] ?? []),
            InquiryAutoApproval::ENABLED => true,
            InquiryAutoApproval::SINCE => CarbonImmutable::instance($since)->toIso8601String(),
            InquiryAutoApproval::AUTHORIZED_BY => ($by ?? $this->manager)->getKey(),
        ];
        $this->property->forceFill(['settings' => $settings])->save();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function inquiry(array $overrides = []): Reservation
    {
        $guest = Guest::query()->create(['organization_id' => $this->organization->getKey(), 'first_name' => 'Marta', 'last_name' => 'Example', 'email' => 'marta@example.com']);
        $event = sprintf('c0ffee00-0000-4000-8000-%012d', ++$this->events);

        return Reservation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'guest_id' => $guest->getKey(),
            'channel_account_id' => $this->account->getKey(),
            'external_reservation_id' => 'inquiry:'.$event,
            'confirmation_code' => 'T-'.Str::upper(Str::random(8)),
            'status' => ReservationStatus::Inquiry->value,
            'source' => 'channex',
            'check_in_date' => now()->addDays(20)->toDateString(),
            'check_out_date' => now()->addDays(24)->toDateString(),
            'nights' => 4,
            'adults' => 2,
            'currency' => 'CAD',
            'booked_at' => now(),
            ...$overrides,
        ]);
    }

    private function eventOf(Reservation $reservation): string
    {
        return Str::after((string) $reservation->external_reservation_id, 'inquiry:');
    }

    private function runJob(Reservation $reservation): void
    {
        app()->call([new PreapproveInquiryAutomatically($reservation->getKey(), $reservation->organization_id), 'handle']);
    }

    private function switchOn(?User $user = null): TestResponse
    {
        return $this->actingAsUser($user ?? $this->manager, $this->organization)
            ->patchJson($this->agentUrl('inquiry-preapproval'), ['enabled' => true]);
    }

    private function agentUrl(string $path = ''): string
    {
        return rtrim('/api/v1/properties/'.$this->property->getKey().'/agent/'.$path, '/');
    }

    private function goLiveAt(\DateTimeInterface $at): void
    {
        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'channels.act_on_messages_from'],
            ['value' => json_encode(['value' => CarbonImmutable::instance($at)->toIso8601String()]), 'updated_at' => now(), 'created_at' => now()],
        );
    }
}
