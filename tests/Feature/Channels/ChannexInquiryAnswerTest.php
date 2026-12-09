<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Answering an Airbnb inquiry from Habitat: pre-approve the guest or send a
 * special offer, through Channex's `live_feed/{id}/resolve`, only when a
 * person confirms it. Channex has no decline, and an offer cannot be
 * withdrawn. Channex is faked; every name and id here is made up.
 */
class ChannexInquiryAnswerTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT = 'c0ffee00-0000-4000-8000-0000000000e9';

    private Organization $organization;

    private ChannelAccount $account;

    private Property $property;

    private Listing $listing;

    private Reservation $inquiry;

    private bool $channexRefuses = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'CAD']);
        $this->listing = Listing::factory()->published()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey(), 'currency' => 'CAD']);
        $this->account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key'],
        ]);
        $this->inquiry = $this->reservation('inquiry:'.self::EVENT);

        Http::preventStrayRequests();
        Http::fake(['*/live_feed/*/resolve' => fn () => $this->channexRefuses
            ? Http::response(['errors' => ['code' => 'validation_error', 'title' => 'Validation Error']], 422)
            : Http::response(['data' => ['id' => self::EVENT, 'type' => 'live_feed_event', 'attributes' => ['event' => 'inquiry', 'payload' => ['status' => 'preapproval']]]])]);
    }

    public function test_a_person_pre_approves_an_inquiry_and_channex_is_told_exactly_that(): void
    {
        $this->answer(['type' => 'preapproval', 'confirm' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'pre_approved')
            ->assertJsonPath('data.inquiry_answer.sent.type', 'preapproval')
            ->assertJsonPath('data.inquiry_answer.can_preapprove', false);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/live_feed/'.self::EVENT.'/resolve')
            && $request->data() === ['resolution' => ['type' => 'preapproval', 'block_instant_booking' => true]]);
        $this->assertSame(ReservationStatus::PreApproved, $this->inquiry->fresh()->status);
    }

    public function test_a_special_offer_is_sent_as_a_whole_number_for_the_whole_stay(): void
    {
        $this->answer(['type' => 'special_offer', 'total_price' => 450, 'confirm' => true])
            ->assertOk()
            ->assertJsonPath('data.inquiry_answer.sent.type', 'special_offer')
            ->assertJsonPath('data.inquiry_answer.sent.total_price', 450)
            ->assertJsonPath('data.inquiry_answer.sent.currency', 'CAD');

        Http::assertSent(fn (Request $request): bool => $request->data() === ['resolution' => ['type' => 'special_offer', 'total_price' => 450]]);
        $this->assertSame(ReservationStatus::Inquiry, $this->inquiry->fresh()->status);
    }

    public function test_nothing_is_sent_without_the_dialogs_confirmation_or_a_price(): void
    {
        $this->answer(['type' => 'preapproval'])->assertUnprocessable()->assertJsonValidationErrors('confirm');
        $this->answer(['type' => 'special_offer', 'confirm' => true])->assertUnprocessable()->assertJsonValidationErrors('total_price');
        $this->answer(['type' => 'special_offer', 'total_price' => 450.5, 'confirm' => true])->assertUnprocessable()->assertJsonValidationErrors('total_price');
        $this->answer(['type' => 'decline', 'confirm' => true])->assertUnprocessable()->assertJsonValidationErrors('type');

        Http::assertNothingSent();
    }

    public function test_someone_who_may_not_message_guests_cannot_answer(): void
    {
        $this->answer(['type' => 'preapproval', 'confirm' => true], $this->createUser($this->organization, [RoleRegistry::READ_ONLY]))
            ->assertForbidden();

        Http::assertNothingSent();
        $this->assertSame(ReservationStatus::Inquiry, $this->inquiry->fresh()->status);
    }

    public function test_when_channex_refuses_the_reason_is_shown_and_nothing_is_recorded(): void
    {
        $this->channexRefuses = true;

        $response = $this->answer(['type' => 'special_offer', 'total_price' => 450, 'confirm' => true])->assertUnprocessable();

        $this->assertStringContainsString('Channex did not take the answer', (string) $response->json('message'));
        $this->assertArrayNotHasKey('inquiry_answer', $this->inquiry->fresh()->source_metadata ?? []);
    }

    public function test_an_inquiry_known_only_from_its_thread_says_it_must_be_answered_on_airbnb(): void
    {
        $this->inquiry = $this->reservation('inquiry:thread:c0ffee00-0000-4000-8000-0000000000f9');

        $this->answer(['type' => 'preapproval', 'confirm' => true])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Channex did not say which live-feed event this inquiry is, so it can only be answered on Airbnb.');

        Http::assertNothingSent();
    }

    public function test_a_guest_is_pre_approved_once_and_a_booking_is_not_an_inquiry(): void
    {
        $this->answer(['type' => 'preapproval', 'confirm' => true])->assertOk();
        $this->answer(['type' => 'preapproval', 'confirm' => true])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This guest is already pre-approved.');

        $this->inquiry = $this->reservation('c0ffee00-0000-4000-8000-0000000000d9', ReservationStatus::Confirmed);
        $this->answer(['type' => 'special_offer', 'total_price' => 450, 'confirm' => true])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Only an inquiry can be pre-approved or sent an offer.');

        Http::assertSentCount(1);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function answer(array $body, ?User $user = null): TestResponse
    {
        return $this->actingAsUser($user ?? $this->createUser($this->organization), $this->organization)
            ->postJson('/api/v1/reservations/'.$this->inquiry->getKey().'/inquiry-answer', $body);
    }

    private function reservation(string $externalId, ReservationStatus $status = ReservationStatus::Inquiry): Reservation
    {
        return Reservation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'channel_account_id' => $this->account->getKey(),
            'external_reservation_id' => $externalId,
            'confirmation_code' => 'T-'.Str::upper(Str::random(8)),
            'status' => $status->value,
            'source' => 'channex',
            'check_in_date' => now()->addDays(20)->toDateString(),
            'check_out_date' => now()->addDays(24)->toDateString(),
            'nights' => 4,
            'adults' => 2,
            'currency' => 'CAD',
        ]);
    }
}
