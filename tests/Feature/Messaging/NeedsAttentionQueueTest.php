<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageTemplate;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The inbox's "Needs attention" queue: threads somebody should look at now,
 * each with why, most urgent first, counted in the summary's one statement.
 *
 * Every name and code here is made up.
 */
class NeedsAttentionQueueTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $property;

    private Listing $listing;

    protected function setUp(): void
    {
        parent::setUp();

        // Mid-morning in Auckland, the evening before in UTC: "today" is the
        // property's day, not the server's.
        $this->travelTo(CarbonImmutable::parse('2026-12-12 21:00:00', 'UTC'));

        $this->organization = $this->createOrganization();
        $this->actingAsUser($this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]), $this->organization);
        $this->property = Property::factory()->active()->inTimezone('Pacific/Auckland', 'NZD')->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Harbour House',
        ]);
        $this->listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'name' => 'Harbour House',
            'is_primary' => true,
        ]);
        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'channels.act_on_messages_from'],
            ['value' => json_encode(['value' => now()->subDays(2)->toIso8601String()]), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    public function test_each_reason_puts_a_thread_in_the_queue_and_says_why(): void
    {
        $handed = $this->thread('Handed', ['needs_human_at' => now()->subMinutes(5), 'last_inbound_at' => now()->subMinutes(5)]);
        $complaint = $this->thread('Complaint', ['topics' => ['complaint'], 'last_inbound_at' => now()->subMinutes(3)]);
        $claim = $this->thread('Claim', ['topics' => ['money_claim'], 'last_inbound_at' => now()->subMinutes(2)]);
        $risk = $this->thread('Risk', ['topics' => ['review_risk'], 'last_inbound_at' => now()->subMinutes(2)]);
        $change = $this->thread('Change', ['last_message_at' => now()->subHour()], $this->reservation(10, 14));
        $this->changeRequest($change->reservation_id);
        $arriving = $this->thread('Arriving', ['last_message_at' => now()->subHour()], $this->reservation(0, 3));
        $waiting = $this->thread('Waiting', ['last_inbound_at' => now()->subMinutes(42)]);

        $rows = $this->queue();

        $this->assertEqualsCanonicalizing(
            [$handed->getKey(), $complaint->getKey(), $claim->getKey(), $risk->getKey(), $change->getKey(), $arriving->getKey(), $waiting->getKey()],
            array_column($rows, 'id'),
        );
        $reasons = array_column($rows, 'attention_reasons', 'id');
        $this->assertSame(['needs_help'], array_column($reasons[$handed->getKey()], 'key'));
        $this->assertSame(['complaint'], array_column($reasons[$complaint->getKey()], 'key'));
        $this->assertSame(['money_claim'], array_column($reasons[$claim->getKey()], 'key'));
        $this->assertSame(['review_risk'], array_column($reasons[$risk->getKey()], 'key'));
        $this->assertSame([['key' => 'pending_change', 'label' => 'Change request']], $reasons[$change->getKey()]);
        $this->assertSame([['key' => 'arrival', 'label' => 'Arrives today · no code sent']], $reasons[$arriving->getKey()]);
        $this->assertSame('waiting', $reasons[$waiting->getKey()][0]['key']);
        $this->assertSame(42, $reasons[$waiting->getKey()][0]['minutes']);

        $this->getJson('/api/v1/conversations/summary')->assertOk()->assertJsonPath('data.needs_attention', 7);
    }

    public function test_what_does_not_need_attention_stays_out(): void
    {
        // A guest waiting ten minutes, a complaint already answered, a change
        // request already answered, one arriving tomorrow, and a filed thread
        // the agent once handed over.
        $this->thread('Fresh', ['last_inbound_at' => now()->subMinutes(10)]);
        $this->thread('Answered', ['topics' => ['complaint'], 'last_inbound_at' => now()->subHours(2), 'last_outbound_at' => now()->subHour()]);
        $answered = $this->thread('Answered change', ['last_message_at' => now()->subHour()], $this->reservation(10, 14));
        $this->changeRequest($answered->reservation_id, ['status' => ReservationAlterationRequest::ACCEPTED]);
        $this->thread('Tomorrow', ['last_message_at' => now()->subHour()], $this->reservation(1, 3));
        $this->thread('Filed', ['needs_human_at' => now()->subHour(), 'status' => 'archived']);
        // A check-in topic alone is not urgent: a question about the code.
        $this->thread('Question', ['topics' => ['check_in_issue'], 'last_inbound_at' => now()->subMinutes(5)]);

        $this->assertSame([], $this->queue());
        $this->getJson('/api/v1/conversations/summary')->assertOk()->assertJsonPath('data.needs_attention', 0);
    }

    public function test_arrival_details_sent_from_a_template_or_a_scheduled_message_take_a_thread_out(): void
    {
        $arrival = $this->template('Arrival', 'Hi {{ guest.first_name }}, the code is {{ property.door_code }}.');
        $plain = $this->template('Thanks', 'Thanks for booking, {{ guest.first_name }}!');

        $direct = $this->thread('Direct', ['last_message_at' => now()->subHour()], $this->reservation(0, 2));
        $this->outbound($direct, ['template_id' => $arrival->getKey()]);

        $scheduled = $this->thread('Scheduled', ['last_message_at' => now()->subHour()], $this->reservation(0, 2));
        $sent = $this->outbound($scheduled, []);
        ScheduledMessage::query()->create([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $scheduled->getKey(),
            'reservation_id' => $scheduled->reservation_id,
            'message_template_id' => $this->template('Arrival 2', 'Your way in: {{ property.check_in_instructions }}')->getKey(),
            'body' => 'Your way in: rendered',
            'send_at' => now()->subHours(3),
        ])->forceFill(['status' => 'sent', 'message_id' => $sent->getKey(), 'sent_at' => now()->subHours(3)])->save();

        // Still waiting: a thank-you is not a way in, a failed send and a
        // simulated delivery did not reach the guest.
        $thanked = $this->thread('Thanked', ['last_message_at' => now()->subHour()], $this->reservation(0, 2));
        $this->outbound($thanked, ['template_id' => $plain->getKey()]);
        $failed = $this->thread('Failed', ['last_message_at' => now()->subHour()], $this->reservation(0, 2));
        $this->outbound($failed, ['template_id' => $arrival->getKey(), 'status' => 'failed', 'failed_at' => now()]);
        $simulated = $this->thread('Simulated', ['last_message_at' => now()->subHour()], $this->reservation(0, 2));
        $this->outbound($simulated, ['template_id' => $arrival->getKey(), 'metadata' => ['delivery' => ['simulated' => true]]]);

        $this->assertEqualsCanonicalizing(
            [$thanked->getKey(), $failed->getKey(), $simulated->getKey()],
            array_column($this->queue(), 'id'),
        );
    }

    public function test_the_short_unit_variables_count_as_arrival_details_too(): void
    {
        // Round 8's stay presets write {{ door_code }}, not {{ property.door_code }}.
        $preset = $this->template('24 hours before arrival', 'See you tomorrow! Your door code is {{ door_code }}.');

        $sentFromPreset = $this->thread('Preset', ['last_message_at' => now()->subHour()], $this->reservation(0, 2));
        $this->outbound($sentFromPreset, ['template_id' => $preset->getKey()]);
        $waiting = $this->thread('Waiting', ['last_message_at' => now()->subHour()], $this->reservation(0, 2));

        $this->assertSame([$waiting->getKey()], array_column($this->queue(), 'id'));
    }

    public function test_the_most_urgent_come_first_then_whoever_has_waited_longest(): void
    {
        $waitedLong = $this->thread('Waited long', ['last_inbound_at' => now()->subHours(3)]);
        $waitedLess = $this->thread('Waited less', ['last_inbound_at' => now()->subMinutes(30)]);
        $arriving = $this->thread('Arriving', ['last_message_at' => now()->subHour()], $this->reservation(0, 3));
        $change = $this->thread('Change', ['last_message_at' => now()->subHour()], $this->reservation(10, 14));
        $this->changeRequest($change->reservation_id);
        $complaint = $this->thread('Complaint', ['topics' => ['complaint'], 'last_inbound_at' => now()->subMinutes(20)]);
        $handed = $this->thread('Handed', ['needs_human_at' => now()->subMinutes(50), 'last_inbound_at' => now()->subMinutes(50)]);

        $this->assertSame(
            [$handed->getKey(), $complaint->getKey(), $change->getKey(), $arriving->getKey(), $waitedLong->getKey(), $waitedLess->getKey()],
            array_column($this->queue(), 'id'),
        );

        // The order is the queue's, whatever sort the inbox was on.
        $this->assertSame(
            [$handed->getKey(), $complaint->getKey(), $change->getKey(), $arriving->getKey(), $waitedLong->getKey(), $waitedLess->getKey()],
            array_column($this->getJson('/api/v1/conversations?filter=needs_attention&sort=recent')->assertOk()->json('data'), 'id'),
        );
    }

    public function test_threads_from_before_go_live_are_history(): void
    {
        $this->thread('Old wait', ['last_inbound_at' => now()->subDays(5)]);
        $this->thread('Old complaint', ['topics' => ['complaint'], 'last_inbound_at' => now()->subDays(5)]);
        $this->thread('Old hand-over', ['needs_human_at' => now()->subDays(5)]);
        // Arriving today, but nothing on the thread since before go-live.
        $old = $this->thread('Old arrival', ['last_message_at' => now()->subDays(5)], $this->reservation(0, 2));
        $old->forceFill(['created_at' => now()->subDays(6)])->save();
        // A change request that arrived before go-live.
        $history = $this->thread('Old change', ['last_message_at' => now()->subHour()], $this->reservation(10, 14));
        $this->changeRequest($history->reservation_id, ['is_history' => true]);

        $this->assertSame([], $this->queue());
        $this->getJson('/api/v1/conversations/summary')->assertOk()->assertJsonPath('data.needs_attention', 0);
    }

    public function test_the_dashboards_attention_count_is_unchanged(): void
    {
        $this->thread('Waiting', ['last_inbound_at' => now()->subMinutes(42)]);
        $this->thread('Handed', ['needs_human_at' => now()->subMinutes(5)]);

        $this->getJson('/api/v1/conversations/summary')->assertOk()
            ->assertJsonPath('data.attention', 1)
            ->assertJsonPath('data.needs_attention', 2);
    }

    public function test_a_login_limited_to_other_properties_does_not_see_them(): void
    {
        $this->thread('Handed', ['needs_human_at' => now()->subHour()]);
        $other = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        $limited = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($other->getKey());
        $this->actingAsUser($limited, $this->organization);

        $this->assertSame([], $this->queue());
        $this->getJson('/api/v1/conversations/summary')->assertOk()->assertJsonPath('data.needs_attention', 0);
    }

    public function test_the_summary_and_the_list_read_a_fixed_number_of_queries_however_many_threads(): void
    {
        $this->crowd(2);
        // Who is asking is read once and remembered; measured after that.
        $this->queries('/api/v1/conversations/summary');
        $fewSummary = $this->queries('/api/v1/conversations/summary');
        $fewList = $this->queries('/api/v1/conversations?filter=needs_attention');

        $this->crowd(12);
        $manySummary = $this->queries('/api/v1/conversations/summary');
        $manyList = $this->queries('/api/v1/conversations?filter=needs_attention');

        $this->assertSame($fewSummary, $manySummary);
        $this->assertSame($fewList, $manyList);
        $this->getJson('/api/v1/conversations/summary')->assertOk()->assertJsonPath('data.needs_attention', 14 * 4);
    }

    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    private function queue(): array
    {
        return $this->getJson('/api/v1/conversations?filter=needs_attention')->assertOk()->json('data');
    }

    private function queries(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /** Threads of every kind, each with its own guest and booking. */
    private function crowd(int $times): void
    {
        foreach (range(1, $times) as $i) {
            $this->thread('Waiting '.$i, ['last_inbound_at' => now()->subMinutes(30 + $i)]);
            $this->thread('Handed '.$i, ['needs_human_at' => now()->subMinutes(5)]);
            $change = $this->thread('Change '.$i, ['last_message_at' => now()->subHour()], $this->reservation(10 + $i, 12 + $i));
            $this->changeRequest($change->reservation_id);
            $this->thread('Arriving '.$i, ['last_message_at' => now()->subHour()], $this->reservation(0, 1 + $i));
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function thread(string $subject, array $attributes, ?Reservation $reservation = null): Conversation
    {
        $conversation = Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'reservation_id' => $reservation?->getKey(),
            'participant_type' => 'guest',
            'channel' => 'channex',
            'status' => $attributes['status'] ?? 'open',
            'subject' => $subject,
        ]);
        unset($attributes['status']);
        $attributes['last_message_at'] ??= $attributes['last_inbound_at'] ?? $attributes['needs_human_at'] ?? now()->subHour();
        $conversation->forceFill(array_map(
            fn (mixed $value): mixed => $value instanceof \DateTimeInterface ? CarbonImmutable::instance($value) : $value,
            $attributes,
        ))->save();

        return $conversation;
    }

    /** A confirmed stay, in days from today on the property's clock. */
    private function reservation(int $from, int $to): Reservation
    {
        $today = CarbonImmutable::now('Pacific/Auckland')->startOfDay();

        return Reservation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'confirmation_code' => 'T-'.Str::upper(Str::random(8)),
            'status' => 'confirmed',
            'check_in_date' => $today->addDays($from)->toDateString(),
            'check_out_date' => $today->addDays($to)->toDateString(),
            'nights' => $to - $from,
            'adults' => 2,
            'currency' => 'NZD',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function changeRequest(string $reservationId, array $attributes = []): ReservationAlterationRequest
    {
        return ReservationAlterationRequest::query()->create($attributes + [
            'organization_id' => $this->organization->getKey(),
            'reservation_id' => $reservationId,
            'status' => ReservationAlterationRequest::PENDING,
            'received_at' => now()->subHour(),
            'is_history' => false,
        ]);
    }

    private function template(string $name, string $body): MessageTemplate
    {
        return MessageTemplate::query()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => $name,
            'body' => $body,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function outbound(Conversation $conversation, array $attributes): Message
    {
        return Message::query()->create($attributes + [
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $conversation->getKey(),
            'direction' => Message::OUTBOUND,
            'author_type' => 'system',
            'body' => 'Sent from a template.',
            'channel' => 'channex',
            'transport' => 'channel',
            'status' => 'sent',
            'sent_at' => now()->subHours(3),
        ]);
    }
}
