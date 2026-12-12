<?php

declare(strict_types=1);

namespace Tests\Unit\Channels;

use App\Domain\Channels\Support\ChannelCancellationPolicy;
use PHPUnit\Framework\TestCase;

/**
 * The cancellation policy a channel names on a booking revision, when it
 * names one, and nothing when it does not.
 */
class ChannelCancellationPolicyTest extends TestCase
{
    public function test_a_revision_without_a_policy_gives_nothing(): void
    {
        $this->assertNull(ChannelCancellationPolicy::fromRevision([
            'ota_reservation_code' => 'HMTEST1234',
            'ota_name' => 'Airbnb',
            'rooms' => [['room_type_id' => 'c0ffee00-0000-4000-8000-000000000001']],
        ]));
    }

    public function test_a_named_policy_is_read_wherever_the_channel_put_it(): void
    {
        $this->assertSame(['name' => 'firm'], ChannelCancellationPolicy::fromRevision(['cancellation_policy' => 'firm']));
        $this->assertSame(['name' => 'Strict'], ChannelCancellationPolicy::fromRevision(['meta' => ['cancellation_policy_category' => ' Strict ']]));
        $this->assertSame(['name' => 'moderate'], ChannelCancellationPolicy::fromRevision(['rooms' => [['meta' => ['cancellation_policy' => ['name' => 'moderate']]]]]));
    }

    public function test_a_long_term_policy_is_kept_beside_it(): void
    {
        $this->assertSame(
            ['name' => 'flexible', 'long_term_name' => 'long_term_firm'],
            ChannelCancellationPolicy::fromRevision(['cancellation_policy' => 'flexible', 'long_term_cancellation_policy' => 'long_term_firm']),
        );
    }

    public function test_blank_or_overlong_values_are_ignored(): void
    {
        $this->assertNull(ChannelCancellationPolicy::fromRevision(['cancellation_policy' => '   ']));
        $this->assertNull(ChannelCancellationPolicy::fromRevision(['cancellation_policy' => str_repeat('x', 81)]));
        $this->assertNull(ChannelCancellationPolicy::fromRevision(['cancellation_policy' => ['id' => 7]]));
    }
}
