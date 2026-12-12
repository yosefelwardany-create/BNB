<?php

declare(strict_types=1);

namespace Tests\Feature\Reviews;

use App\Domain\Agents\Services\ScriptedAIProvider;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Guests\Models\Guest;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reviews\Models\GuestReview;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Services\GuestReviews;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The host's review of an Airbnb guest, from the guest's chat.
 *
 * Pending only between checkout (on the property's clock) and Airbnb's
 * fourteen days after it, and only while no host review is known. Posted
 * through Channex only after a person's confirmed click, once, and marked
 * posted only when Channex says so. Every request is faked; names, codes and
 * contact details are invented.
 */
class GuestReviewTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private User $admin;

    private ChannelAccount $channex;

    protected function setUp(): void
    {
        parent::setUp();

        // 10:00 in New York on 12 December: a stay that ended at 11:00 two
        // days ago has 12 days and an hour left, which reads as 13.
        $this->travelTo(CarbonImmutable::parse('2026-12-12 15:00:00', 'UTC'));

        $this->organization = $this->createOrganization();
        $this->property = Property::factory()->active()->inTimezone('America/New_York', 'USD')->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Harbour Loft',
            'check_out_time' => '11:00',
        ]);
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->channex = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key'],
        ]);

        Http::preventStrayRequests();
        $this->actingAsUser($this->admin, $this->organization);
    }

    public function test_a_guest_who_left_an_airbnb_stay_is_pending_with_the_deadline_on_the_thread(): void
    {
        [$conversation] = $this->stay(checkOut: '2026-12-10');
        $this->channexReview();

        $pending = $this->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->json('data.pending_guest_review');

        $this->assertNotNull($pending);
        $this->assertTrue($pending['pending']);
        $this->assertSame(13, $pending['days_left']);
        $this->assertSame('2026-12-10T11:00:00-05:00', $pending['checked_out_at']);
        $this->assertSame('2026-12-24T11:00:00-05:00', $pending['deadline']);
        $this->assertTrue($pending['can_post']);
        $this->assertNull($pending['reason']);
        $this->assertTrue($pending['may_post']);
        $this->assertSame('HMTESTCODE1', $pending['confirmation_code']);
        $this->assertSame('https://www.airbnb.com/hosting/reservations/details/HMTESTCODE1', $pending['airbnb_url']);
        $this->assertSame('Maya', $pending['guest_name']);
        $this->assertNull($pending['draft']);
    }

    public function test_departure_is_read_on_the_propertys_clock_and_the_window_closes_after_fourteen_days(): void
    {
        // Checkout today at 11:00 in New York, which is 16:00 UTC: an hour
        // from now, so not yet.
        [$today] = $this->stay(checkOut: '2026-12-12', code: 'HMTODAY0001');
        $this->assertNull($this->pending($today));

        $this->travelTo(CarbonImmutable::parse('2026-12-12 16:01:00', 'UTC'));
        $this->assertSame(14, $this->pending($today)['days_left']);

        // Fourteen days on, the window has closed.
        $this->travelTo(CarbonImmutable::parse('2026-12-26 16:01:00', 'UTC'));
        $this->assertNull($this->pending($today));
    }

    public function test_only_stayed_airbnb_bookings_with_no_host_review_are_pending(): void
    {
        [$booking] = $this->stay(checkOut: '2026-12-10', code: 'BOOKING0001', metadata: ['booking_channel' => 'BookingCom']);
        $this->assertNull($this->pending($booking));

        [$cancelled, $cancelledStay] = $this->stay(checkOut: '2026-12-10', code: 'HMCANCEL001');
        $cancelledStay->forceFill(['status' => 'cancelled'])->save();
        $this->assertNull($this->pending($cancelled));

        // Airbnb shows the guest's review inside the window only once the
        // host has reviewed them.
        [$visible, $visibleStay] = $this->stay(checkOut: '2026-12-10', code: 'HMVISIBLE01');
        $this->channexReview($visibleStay, 'rev-visible', hidden: false);
        $this->assertNull($this->pending($visible));

        [$hostReviewed, $hostReviewedStay] = $this->stay(checkOut: '2026-12-10', code: 'HMHOSTREV01');
        $this->channexReview($hostReviewedStay, 'rev-host', direction: Review::HOST_TO_GUEST);
        $this->assertNull($this->pending($hostReviewed));

        [$hidden, $hiddenStay] = $this->stay(checkOut: '2026-12-10', code: 'HMHIDDEN001');
        $this->channexReview($hiddenStay, 'rev-hidden');
        $this->assertNotNull($this->pending($hidden));
    }

    public function test_a_confirmed_review_is_posted_to_channex_with_its_documented_body_and_only_then_marked_posted(): void
    {
        [$conversation, $reservation] = $this->stay(checkOut: '2026-12-10');
        $this->channexReview($reservation);
        $this->fakeChannex(Http::response(['success' => true]));

        $this->postJson($this->url($conversation, 'post'), $this->body())
            ->assertOk()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.pending', false)
            ->assertJsonPath('data.can_post', false);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/v1/reviews/rev-1/guest_review')
            && $request->data() === ['review' => [
                'scores' => [
                    ['category' => 'cleanliness', 'rating' => 5],
                    ['category' => 'communication', 'rating' => 4],
                    ['category' => 'respect_house_rules', 'rating' => 5],
                ],
                'public_review' => 'A thoughtful guest who left the flat spotless.',
                'private_review' => 'Thank you for the kind note.',
                'is_reviewee_recommended' => true,
                'tags' => [],
            ]]);

        $review = GuestReview::query()->where('reservation_id', $reservation->getKey())->firstOrFail();
        $this->assertSame(GuestReview::POSTED, $review->status);
        $this->assertSame(GuestReview::VIA_CHANNEX, $review->posted_via);
        $this->assertSame('rev-1', $review->channel_review_id);
        $this->assertSame($this->admin->getKey(), $review->posted_by_id);
        $this->assertNotNull($review->posted_at);

        // The card has gone, and the review cannot be posted again.
        $this->assertNull($this->pending($conversation));
        $this->postJson($this->url($conversation, 'post'), $this->body())->assertStatus(422);
        $this->assertSame(1, $this->posts());
    }

    public function test_a_refused_review_is_failed_with_channexs_reason_and_may_be_tried_again(): void
    {
        [$conversation, $reservation] = $this->stay(checkOut: '2026-12-10');
        $this->channexReview($reservation);
        $this->fakeChannex(Http::response(['errors' => ['code' => 'validation_error', 'title' => 'Public review is too short']], 422));

        $state = $this->postJson($this->url($conversation, 'post'), $this->body())
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.pending', true)
            ->json('data');

        $this->assertNotEmpty($state['error']);
        $this->assertTrue($state['can_post']);
        $this->assertNull(GuestReview::query()->firstOrFail()->posted_at);

        $this->fakeChannex(Http::response(['success' => true]));
        $this->postJson($this->url($conversation, 'post'), $this->body())->assertOk()->assertJsonPath('data.status', 'posted');
    }

    public function test_an_answer_without_success_is_not_taken_as_posted(): void
    {
        [$conversation, $reservation] = $this->stay(checkOut: '2026-12-10');
        $this->channexReview($reservation);
        $this->fakeChannex(Http::response(['data' => []]));

        $this->postJson($this->url($conversation, 'post'), $this->body())
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error', 'Channex did not confirm the review was posted. Check Airbnb before trying again.');
    }

    public function test_a_review_being_posted_is_not_posted_again_until_it_is_lost(): void
    {
        [$conversation, $reservation] = $this->stay(checkOut: '2026-12-10');
        $this->channexReview($reservation);
        $row = $this->row($reservation, ['status' => GuestReview::POSTING, 'posting_started_at' => now()->subMinutes(2)]);
        $this->fakeChannex(Http::response(['success' => true]));

        $this->postJson($this->url($conversation, 'post'), $this->body())
            ->assertStatus(422)
            ->assertJsonPath('message', GuestReviews::POSTING_NOW);
        $this->assertSame(0, $this->posts());

        // Lost: said so, and may be posted after a person checked Airbnb.
        $row->forceFill(['posting_started_at' => now()->subMinutes(20)])->save();
        $this->assertSame('failed', $this->pending($conversation)['status']);
        $this->assertSame(GuestReviews::STALE, $this->pending($conversation)['error']);

        $this->postJson($this->url($conversation, 'post'), $this->body())->assertOk()->assertJsonPath('data.status', 'posted');
        $this->assertSame(1, $this->posts());
    }

    public function test_without_a_channex_review_for_the_stay_it_says_why_and_offers_the_airbnb_fallback(): void
    {
        [$conversation] = $this->stay(checkOut: '2026-12-10');

        $pending = $this->pending($conversation);
        $this->assertFalse($pending['can_post']);
        $this->assertSame(GuestReviews::NO_CHANNEX_REVIEW, $pending['reason']);
        $this->assertSame('https://www.airbnb.com/hosting/reservations/details/HMTESTCODE1', $pending['airbnb_url']);

        $this->postJson($this->url($conversation, 'post'), $this->body())
            ->assertStatus(422)
            ->assertJsonPath('message', GuestReviews::NO_CHANNEX_REVIEW);

        // Posted on Airbnb by a person: the card goes away.
        $this->postJson($this->url($conversation, 'posted-by-hand'), ['public_review' => 'Lovely guest.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.posted_via', 'by_hand')
            ->assertJsonPath('data.pending', false);
        $this->assertNull($this->pending($conversation));
        $this->assertSame(0, $this->posts());
    }

    public function test_a_hostex_airbnb_stay_is_pending_but_honestly_cannot_be_posted_from_here(): void
    {
        [$conversation] = $this->stay(checkOut: '2026-12-10', source: 'hostex', metadata: ['hostex' => ['channel_type' => 'airbnb']]);

        $pending = $this->pending($conversation);
        $this->assertFalse($pending['can_post']);
        $this->assertSame(GuestReviews::HOSTEX, $pending['reason']);

        $this->postJson($this->url($conversation, 'post'), $this->body())
            ->assertStatus(422)
            ->assertJsonPath('message', GuestReviews::HOSTEX);
        $this->assertSame(0, $this->posts());
    }

    public function test_a_draft_is_kept_and_a_posted_review_is_not_changed(): void
    {
        [$conversation] = $this->stay(checkOut: '2026-12-10');

        $this->putJson($this->url($conversation), ['scores' => ['cleanliness' => 4], 'public_review' => '  Tidy and kind.  ', 'recommend' => true])
            ->assertOk()
            ->assertJsonPath('data.draft.scores', ['cleanliness' => 4, 'communication' => null, 'respect_house_rules' => null])
            ->assertJsonPath('data.draft.public_review', 'Tidy and kind.')
            ->assertJsonPath('data.draft.recommend', true)
            ->assertJsonPath('data.status', 'draft');

        $this->putJson($this->url($conversation), ['scores' => ['cleanliness' => 9]])->assertStatus(422);

        GuestReview::query()->firstOrFail()->forceFill(['status' => GuestReview::POSTED, 'posted_via' => GuestReview::VIA_HAND, 'posted_at' => now()])->save();
        $this->putJson($this->url($conversation), ['public_review' => 'Changed.'])->assertStatus(422);
        $this->assertSame('Tidy and kind.', GuestReview::query()->firstOrFail()->public_review);
    }

    public function test_writing_and_posting_take_the_review_permission_and_restricted_members_see_only_their_properties(): void
    {
        [$conversation, $reservation] = $this->stay(checkOut: '2026-12-10');
        $this->channexReview($reservation);

        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $this->actingAsUser($agent, $this->organization);

        $this->assertFalse($this->pending($conversation)['may_post']);
        $this->postJson($this->url($conversation, 'post'), $this->body())->assertForbidden();
        $this->putJson($this->url($conversation), ['public_review' => 'x'])->assertForbidden();
        $this->postJson($this->url($conversation, 'draft'))->assertForbidden();

        $elsewhere = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        $restricted = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $this->membershipOf($restricted, $this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->sync([$elsewhere->getKey()]);
        $this->app->make(AccessControl::class)->forget($membership);
        $this->actingAsUser($restricted, $this->organization);

        $this->getJson($this->url($conversation))->assertForbidden();
        $this->postJson($this->url($conversation, 'post'), $this->body())->assertForbidden();
        $this->assertSame(0, $this->posts());
    }

    public function test_the_agent_drafts_from_the_chat_and_staff_notes_without_the_guests_contact_details(): void
    {
        [$conversation] = $this->stay(checkOut: '2026-12-10');
        $this->message($conversation, Message::INBOUND, 'Hi! Reach me on +1 555 010 9999 or maya.guest@example.test if needed.');
        $this->message($conversation, Message::OUTBOUND, 'Thanks Maya, enjoy your stay.');
        $this->message($conversation, Message::INTERNAL, 'Left the flat very tidy, keys in the box.', note: true);

        $provider = $this->scriptedAi(implode("\n", [
            'CLEANLINESS: 5',
            'COMMUNICATION: 4',
            'HOUSE RULES: 5',
            'RECOMMEND: yes',
            'PUBLIC: Maya was a wonderful guest and left everything spotless.',
            'Call her on +1 555 010 9999 any time.',
            'PRIVATE: Thank you for looking after the flat.',
        ]));

        $state = $this->postJson($this->url($conversation, 'draft'))->assertOk()->json('data');

        $this->assertSame(['cleanliness' => 5, 'communication' => 4, 'respect_house_rules' => 5], $state['draft']['scores']);
        $this->assertTrue($state['draft']['recommend']);
        $this->assertTrue($state['draft']['drafted_by_agent']);
        $this->assertStringStartsWith('Maya was a wonderful guest', $state['draft']['public_review']);
        $this->assertStringNotContainsString('555', $state['draft']['public_review']);
        $this->assertSame('Thank you for looking after the flat.', $state['draft']['private_note']);

        // What the agent read: the chat and the note, never the guest's
        // contact details or the booking's codes.
        $context = $provider->seen[0];
        $read = json_encode([$context->messages, $context->reservation, $context->property, $context->guestName]);
        $this->assertStringContainsString('Left the flat very tidy', $read);
        $this->assertStringContainsString('Staff note', $read);
        $this->assertStringNotContainsString('555 010', $read);
        $this->assertStringNotContainsString('maya.guest@example.test', $read);
        $this->assertStringNotContainsString('HMTESTCODE1', $read);
        $this->assertSame('Maya', $context->guestName);
        $this->assertSame(0, $this->posts());

        // Drafting posts nothing and the stay is still waiting.
        $this->assertSame('draft', $this->pending($conversation)['status']);
    }

    public function test_without_a_live_ai_the_agent_says_it_cannot_draft(): void
    {
        [$conversation] = $this->stay(checkOut: '2026-12-10');
        $this->scriptedAi('unused', live: false);

        $this->postJson($this->url($conversation, 'draft'))
            ->assertStatus(422)
            ->assertJsonPath('message', 'No AI is connected that can write this review, so the agent cannot draft it. Write it below instead.');
    }

    // ------------------------------------------------------------------

    /**
     * An Airbnb stay through Channex, and its guest's chat.
     *
     * @param  array<string, mixed>  $metadata
     * @return array{0: Conversation, 1: Reservation}
     */
    private function stay(string $checkOut, string $code = 'HMTESTCODE1', string $source = 'channex', array $metadata = ['booking_channel' => 'Airbnb']): array
    {
        $guest = Guest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'first_name' => 'Maya',
            'last_name' => 'Example',
            'email' => 'maya.guest@example.test',
            'phone' => '+1 555 010 9999',
        ]);
        $listing = Listing::factory()->published()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey()]);

        $reservation = Reservation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $listing->getKey(),
            'guest_id' => $guest->getKey(),
            'source' => $source,
            'channel_account_id' => $source === 'channex' ? $this->channex->getKey() : null,
            'external_reservation_id' => (string) Str::uuid(),
            'external_confirmation_code' => $code,
            'confirmation_code' => 'T-'.Str::upper(Str::random(8)),
            'status' => 'confirmed',
            'check_in_date' => CarbonImmutable::parse($checkOut)->subDays(3)->toDateString(),
            'check_out_date' => $checkOut,
            'nights' => 3,
            'adults' => 2,
            'currency' => 'USD',
            'source_metadata' => $metadata,
        ]);

        $conversation = (new Conversation)->forceFill([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'guest_id' => $guest->getKey(),
            'reservation_id' => $reservation->getKey(),
            'channel' => $source,
            'external_thread_id' => 'thread-'.Str::lower(Str::random(6)),
            'participant_type' => 'guest',
            'subject' => 'Maya',
            'status' => 'open',
        ]);
        $conversation->save();

        return [$conversation, $reservation];
    }

    /**
     * The guest's review of the stay as Channex brought it in, hidden by
     * Airbnb until the host has reviewed them.
     */
    private function channexReview(?Reservation $reservation = null, string $id = 'rev-1', bool $hidden = true, string $direction = Review::GUEST_TO_HOST): Review
    {
        $reservation ??= Reservation::query()->latest()->firstOrFail();

        return Review::query()->forceCreate([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'reservation_id' => $reservation->getKey(),
            'source' => 'channex',
            'external_id' => $id,
            'channel_account_id' => $this->channex->getKey(),
            'ota' => 'airbnb',
            'direction' => $direction,
            'rating' => null,
            'rating_scale' => 10,
            'hidden_on_channel' => $hidden,
            'status' => Review::PUBLISHED,
            'submitted_at' => now()->subDay(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function row(Reservation $reservation, array $attributes): GuestReview
    {
        return GuestReview::query()->forceCreate($attributes + [
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'reservation_id' => $reservation->getKey(),
            'scores' => ['cleanliness' => 5, 'communication' => 4, 'respect_house_rules' => 5],
            'public_review' => 'Tidy and kind.',
            'recommend' => true,
        ]);
    }

    private function message(Conversation $conversation, string $direction, string $body, bool $note = false): void
    {
        Message::query()->forceCreate([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $conversation->getKey(),
            'direction' => $direction,
            'author_type' => $direction === Message::INBOUND ? 'guest' : 'user',
            'channel' => 'channex',
            'transport' => $note ? 'internal' : 'channel',
            'body' => $body,
            'is_internal_note' => $note,
            'status' => 'sent',
            'sent_at' => now()->subDays(4),
        ]);
    }

    /**
     * Channex answering a read of review rev-1 (an Airbnb review) and the
     * host's review of the guest.
     */
    private function fakeChannex(mixed $answer): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            '*/api/v1/reviews/rev-1/guest_review' => $answer,
            '*/api/v1/reviews/rev-1' => Http::response(['data' => [
                'type' => 'review',
                'id' => 'rev-1',
                'attributes' => [
                    'id' => 'rev-1',
                    'content' => null,
                    'is_hidden' => true,
                    'is_replied' => false,
                    'ota' => 'AirBNB',
                    'reply' => null,
                    'received_at' => now()->subDay()->format('Y-m-d\TH:i:s.u'),
                ],
            ]]),
        ]);
    }

    private function scriptedAi(string $reply, bool $live = true): ScriptedAIProvider
    {
        $provider = new ScriptedAIProvider(reply: $reply, live: $live);
        $this->app->make(AIProviderRegistry::class)->register('scripted', static fn () => $provider);
        $this->app->make('config')->set('pms.providers.ai', 'scripted');

        return $provider;
    }

    /** @return array<string, mixed> */
    private function body(): array
    {
        return [
            'scores' => ['cleanliness' => 5, 'communication' => 4, 'respect_house_rules' => 5],
            'public_review' => 'A thoughtful guest who left the flat spotless.',
            'private_note' => 'Thank you for the kind note.',
            'recommend' => true,
        ];
    }

    private function url(Conversation $conversation, string $action = ''): string
    {
        return '/api/v1/conversations/'.$conversation->getKey().'/guest-review'.($action === '' ? '' : '/'.$action);
    }

    /** @return array<string, mixed>|null */
    private function pending(Conversation $conversation): ?array
    {
        return $this->getJson('/api/v1/conversations/'.$conversation->getKey())->assertOk()->json('data.pending_guest_review');
    }

    private function posts(): int
    {
        return Http::recorded()->filter(fn (array $pair): bool => $pair[0]->method() === 'POST')->count();
    }
}
