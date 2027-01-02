<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Integrations\Registries\LockProviderRegistry;
use App\Domain\Integrations\Registries\MessageTransportRegistry;
use App\Domain\Integrations\Registries\PaymentProviderRegistry;
use App\Domain\Users\Services\AccessControl;
use Throwable;

/**
 * What is really connected, and what only pretends to be.
 *
 * Each integration is asked itself. One that is simulated says so, one that
 * was never verified is called that, and nothing is called connected because
 * somebody once typed in a key.
 */
class ConnectionsTool extends Looks
{
    public function __construct(
        private readonly ChannelAdapterRegistry $channels,
        private readonly LockProviderRegistry $locks,
        private readonly PaymentProviderRegistry $payments,
        private readonly MessageTransportRegistry $messaging,
        private readonly AIProviderRegistry $ai,
        private readonly AccessControl $access,
    ) {}

    public static function key(): string
    {
        return 'connections';
    }

    public function describe(): string
    {
        return 'Which connections work, and which are simulated or not verified';
    }

    public function permissions(): array
    {
        return ['channels.view|channels.manage'];
    }

    /** They belong to the whole account, so no single agent speaks for them. */
    public function perAgent(): bool
    {
        return false;
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        if ($this->access->restrictedPropertyIds($context->user, $context->organization) !== null) {
            return new HomeAnswer('Connections belong to the whole account, and your access is limited to some of its properties.');
        }

        $accounts = ChannelAccount::query()->orderBy('channel')->orderBy('name')->get();
        $broken = $accounts->where('status', ChannelAccount::STATUS_ERROR)->count();
        $items = $accounts->map(fn (ChannelAccount $account): array => $this->channel($account))->values()->all();

        foreach ([['Smart locks', $this->locks], ['Payments', $this->payments], ['Email', $this->messaging], ['AI answers', $this->ai]] as [$name, $registry]) {
            try {
                $provider = $registry->default();
                $live = $provider->isLive();
                $items[] = Blocks::record($name, $live ? 'Live' : 'Simulated', $live ? null : $provider->simulationReason(), $live ? 'good' : 'neutral');
            } catch (Throwable $e) {
                report($e);
                $items[] = Blocks::record($name, 'Not known', 'Its state could not be read just now.', 'warning');
            }
        }

        return new HomeAnswer(
            match (true) {
                $broken > 0 => Words::spelled($broken, 'connection has', 'connections have').' stopped working.',
                $accounts->isEmpty() => 'No booking channel is connected.',
                default => 'No connection reports an error.',
            },
            [Blocks::records(null, $items), Blocks::buttons([Blocks::link('Open channels', '/channels')])],
            propertyIds: [],
            open: $broken > 0,
        );
    }

    /** @return array<string, mixed> */
    private function channel(ChannelAccount $account): array
    {
        $live = null;

        try {
            $live = $this->channels->make($account->channel)->isLive();
        } catch (Throwable $e) {
            report($e);
        }

        [$state, $tone] = match (true) {
            $account->status === ChannelAccount::STATUS_ERROR => ['Stopped working', 'danger'],
            $account->status === ChannelAccount::STATUS_DISCONNECTED => ['Disconnected', 'warning'],
            $account->status === ChannelAccount::STATUS_PENDING => ['Not finished connecting', 'warning'],
            $live === false => ['Simulated. Nothing really reaches this channel', 'neutral'],
            $account->last_verified_at === null => ['Connected, never verified', 'warning'],
            default => ['Connected', 'good'],
        };

        return Blocks::record(
            title: $account->name,
            subtitle: $state,
            meta: $this->line(
                $account->last_error === null ? null : 'last error: '.mb_substr((string) $account->last_error, 0, 160),
                $account->last_pull_succeeded_at === null ? null : 'last updated '.Words::until($account->last_pull_succeeded_at),
            ),
            tone: $tone,
        );
    }
}
