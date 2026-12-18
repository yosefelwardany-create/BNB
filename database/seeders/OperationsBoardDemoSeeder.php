<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Operations\Board\BotSettings;
use App\Domain\Operations\Board\CardActions;
use App\Domain\Operations\Bots\OperationsBot;
use App\Domain\Operations\Models\Task;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;

/**
 * The Operations board as the property agents keep it, for the demo account.
 *
 * Adds three guest messages of the kind the bots act on to the demo's own
 * stays (the guest in the flat now reports a leaking shower and wifi that
 * stopped working; a guest arriving soon asks to check in early), then runs
 * the real bot rules over the account: every guest message in its inbox,
 * every stay to come, and one round of the sweep. The cards, labels,
 * deadlines, history and responsible agents on the board are the rules' own
 * work.
 *
 * Nothing is sent to anybody: the messages are recorded as an import records
 * them (no inbox event, no automatic reply), and the bots only write to the
 * board. It runs on the demo account, or the sample account that replaced it,
 * and on no other.
 *
 * Not called by DatabaseSeeder or DemoSeeder. Run it on its own, after the
 * migrations:
 *
 *     php artisan db:seed --class=OperationsBoardDemoSeeder
 *
 * A second run adds no messages and no cards: the rules find their own work.
 */
class OperationsBoardDemoSeeder extends Seeder
{
    public const MARK = 'operations-board-demo';

    /** The accounts it runs on: the demo, or the sample account that replaced it. */
    public const ORGANIZATIONS = ['demo-hospitality-group', BogotaColombiaSampleSeeder::SLUG];

    /** What the guest staying now writes, oldest first. */
    public const IN_HOUSE = [
        'Hi again. The shower in the bathroom is leaking at the base and water runs across the floor every time we use it. Could someone take a look today?',
        'Also, the wifi is not working since this morning. The router lights are red.',
    ];

    /** What a guest arriving soon writes. */
    public const ARRIVING = 'Hello! We arrive on the morning train. Could we check in early, around 11am?';

    public function run(): void
    {
        $tenancy = app(TenantContext::class);

        $organization = $tenancy->withoutScope(fn (): ?Organization => Organization::query()
            ->whereIn('slug', self::ORGANIZATIONS)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first());

        if ($organization === null) {
            $this->command?->warn('There is no demo account to show the Operations board on. Nothing was changed.');

            return;
        }

        $settings = app(BotSettings::class);

        if (! $settings->enabled($organization)) {
            $this->command?->warn(sprintf('The bots are switched off for %s. Nothing was changed.', $organization->name));

            return;
        }

        $tenancy->runAs($organization, function () use ($organization, $settings): void {
            $properties = Property::query()->orderBy('created_at')->orderBy('id')->get()
                ->filter(fn (Property $property): bool => $settings->mayAct($property, $organization))
                ->values();

            if ($properties->isEmpty()) {
                $this->command?->warn(sprintf('No property of %s has its agent switched on. Nothing was changed.', $organization->name));

                return;
            }

            $added = $this->addGuestMessages($properties);
            $read = $this->runTheBots($properties);

            $this->command?->info(sprintf(
                '%s: %d guest messages added and %d read; %d cards made by the bots, %d cards with a bot responsible.',
                $organization->name,
                $added,
                $read,
                Task::query()->where('generated_by', CardActions::GENERATED_BY)->count(),
                Task::query()->whereHas('responsibleAgents')->count(),
            ));
        });
    }

    /**
     * The demo's guests write what the bots act on, once: the guest staying
     * now at a property with its agent on, and the next guest to arrive at
     * one who has not written yet.
     *
     * @param  Collection<int, Property>  $properties
     */
    private function addGuestMessages(Collection $properties): int
    {
        if (Message::query()->where('metadata->seeded_by', self::MARK)->exists()) {
            return 0;
        }

        $service = app(ConversationService::class);
        $ids = $properties->modelKeys();
        $today = CarbonImmutable::now()->toDateString();
        $added = 0;

        $staying = Reservation::query()
            ->whereIn('property_id', $ids)
            ->where('status', ReservationStatus::CheckedIn->value)
            ->where('check_out_date', '>', $today)
            ->orderBy('check_in_date')
            ->orderBy('id')
            ->first();

        if ($staying !== null) {
            $conversation = $service->forReservation($staying);

            foreach (self::IN_HOUSE as $index => $body) {
                $this->write($service, $conversation, $body, 45 - $index * 25);
                $added++;
            }
        }

        $arriving = Reservation::query()
            ->whereIn('property_id', $ids)
            ->where('status', ReservationStatus::Confirmed->value)
            ->where('check_in_date', '>', $today)
            ->orderBy('check_in_date')
            ->orderBy('id')
            ->get()
            ->first(fn (Reservation $reservation): bool => ! Message::query()
                ->where('direction', Message::INBOUND)
                ->whereHas('conversation', fn ($query) => $query->where('reservation_id', $reservation->getKey()))
                ->exists());

        if ($arriving !== null) {
            $this->write($service, $service->forReservation($arriving), self::ARRIVING, 10);
            $added++;
        }

        return $added;
    }

    /** Recorded as an import records a message: no inbox event, no automatic reply. */
    private function write(ConversationService $service, Conversation $conversation, string $body, int $minutesAgo): void
    {
        $service->recordInbound(
            $conversation->fresh(),
            [
                'body' => $body,
                'sent_at' => now()->subMinutes($minutesAgo),
                'metadata' => ['seeded_by' => self::MARK],
            ],
            dispatchEvent: false,
            allowAutomaticReply: false,
        );
    }

    /**
     * What the bots' listeners and their scheduled round would have done:
     * every guest message read, oldest first, every stay still to come or
     * under way looked at, then one sweep.
     *
     * @param  Collection<int, Property>  $properties
     */
    private function runTheBots(Collection $properties): int
    {
        $bot = app(OperationsBot::class);
        $ids = $properties->modelKeys();
        $read = 0;

        Message::query()
            ->where('direction', Message::INBOUND)
            ->whereHas('conversation', fn ($query) => $query->where('participant_type', 'guest')->whereIn('property_id', $ids))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->each(function (Message $message) use ($bot, &$read): void {
                $bot->onGuestMessage($message);
                $read++;
            });

        Reservation::query()
            ->with(['property', 'guest'])
            ->whereIn('property_id', $ids)
            ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value])
            ->where('check_out_date', '>=', CarbonImmutable::now()->toDateString())
            ->orderBy('check_in_date')
            ->orderBy('id')
            ->get()
            ->each(fn (Reservation $reservation) => $bot->onReservationBooked($reservation));

        $bot->sweep();

        return $read;
    }
}
