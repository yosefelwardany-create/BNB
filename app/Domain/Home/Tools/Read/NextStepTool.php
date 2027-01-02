<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Support\Blocks;
use App\Domain\Integrations\Registries\LockProviderRegistry;
use Illuminate\Validation\Rule;

/**
 * What Home will not do itself, and exactly where it is done instead.
 *
 * Money, doors, prices and cancellations keep their own screens and their own
 * safeguards. Saying so, with the step, is the whole of it: nothing here
 * pretends that a charge, a refund or an unlocked door happened.
 */
class NextStepTool extends Looks
{
    /** @var array<string, array{0: string, 1: string, 2: string}> */
    private const STEPS = [
        'refund' => ['Home does not move money. A refund is made from the booking’s payments, where the provider confirms it.', 'Open bookings', '/reservations'],
        'charge' => ['Home does not charge anybody, and recording a fee or a claim never does either. A payment is taken from the booking’s payments.', 'Open bookings', '/reservations'],
        'cancel_booking' => ['Cancelling a booking is done on the booking itself, where its policy and refund are shown first.', 'Open bookings', '/reservations'],
        'door' => ['Home does not open doors. Access codes are managed in Operations.', 'Open Operations', '/operations'],
        'price' => ['Prices, automatic pricing and minimum nightly prices are changed on the Pricing page, where each change is approved.', 'Open Pricing', '/pricing'],
        'ready' => ['A place is marked ready by finishing its clean with photos, not by saying so here.', 'Open Turnovers', '/turnovers'],
        'team' => ['People and what they may see are managed in Settings.', 'Open Settings', '/settings'],
        'connect' => ['Connecting a channel is done on the Channels page, where the other side is verified.', 'Open Channels', '/channels'],
        'owners' => ['Owners and their statements are handled on the Owners page.', 'Open Owners', '/owners'],
    ];

    public function __construct(private readonly LockProviderRegistry $locks) {}

    public static function key(): string
    {
        return 'next_step';
    }

    public function describe(): string
    {
        return 'Where to do what Home does not do itself: refunds, charges, cancellations, doors, prices';
    }

    public function permissions(): array
    {
        return ['properties.view'];
    }

    public function arguments(): array
    {
        return ['what' => ['required', Rule::in(array_keys(self::STEPS))]];
    }

    public function perAgent(): bool
    {
        return false;
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        [$text, $label, $href] = self::STEPS[$arguments['what']];

        if ($arguments['what'] === 'door' && ! $this->locks->default()->isLive()) {
            $text = 'The smart locks here are simulated: no real door is connected, so none can be opened from Habitat and none can be shown to have opened. Access codes are managed in Operations.';
        }

        return new HomeAnswer('That is not done from here, and nothing has changed.', [Blocks::step($text, $label, $href)]);
    }
}
