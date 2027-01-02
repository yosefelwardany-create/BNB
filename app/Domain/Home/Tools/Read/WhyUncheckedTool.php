<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Services\HomeSettings;
use App\Domain\Home\Services\HomeStays;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoShot;
use App\Domain\Operations\Models\PhotoStandard;
use App\Domain\Operations\PhotoChecks\PhotoCheckPresenter;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;

/**
 * "Why is this apartment still unchecked?"
 *
 * Names the requirement that is missing or the comparison that failed, and
 * shows the photo that was sent beside the reference. Approving by hand stays
 * what it is on its own screen: a manager's decision, with a reason.
 */
class WhyUncheckedTool extends Looks
{
    public function __construct(
        private readonly HomeStays $stays,
        private readonly PhotoCheckPresenter $presenter,
        private readonly HomeSettings $settings,
    ) {}

    public static function key(): string
    {
        return 'why_unchecked';
    }

    public function describe(): string
    {
        return 'Why an apartment is not checked yet, with the photos sent and the reference photos';
    }

    public function permissions(): array
    {
        return ['inspections.manage|inspections.perform'];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $property = $context->one();

        return $property === null ? $this->several($context) : $this->single($context, $property);
    }

    private function single(HomeContext $context, Property $property): HomeAnswer
    {
        $name = $property->displayName();
        $arrival = $this->nextArrival($context, $property);
        $when = $arrival === null ? null : HomeStays::checkInWords($arrival).' ('.Words::localTime($arrival->arrivalMoment(), $property).').';
        $standards = PhotoStandard::query()->where('property_id', $property->getKey())->get();

        if (! $standards->contains(fn (PhotoStandard $standard): bool => $standard->is_active)) {
            // Off is off. It is shown, and never switched on from a question.
            return new HomeAnswer(
                "No photo check is switched on at {$name}, so nothing here is compared with reference photos."
                    .($standards->isEmpty() ? ' No reference photos have been taken either.' : '')
                    .($arrival === null ? '' : ' '.$this->cleanLine($arrival)),
                [Blocks::setting($property, HomeSettings::PHOTO_CHECK, $this->settings->value($property, HomeSettings::PHOTO_CHECK)), Blocks::coverage($context)],
            );
        }

        $check = $this->check($context, $property, $arrival);

        if ($check === null) {
            return new HomeAnswer(
                "{$name} is unchecked because no photo check has been started since the last guest left. Somebody has to run it in the supervisor app.".($when === null ? '' : ' '.$when),
                [
                    Blocks::buttons([
                        $context->can('tasks.create') ? Blocks::tool('Ask for it with a task', 'create_task', ['title' => 'Run the photo check at '.$name, 'kind' => 'inspection', 'priority' => 'high'], [$property->getKey()]) : null,
                        Blocks::link('Open photo checks', '/turnovers/photo-checks'),
                    ]),
                    Blocks::coverage($context),
                ],
                open: true,
            );
        }

        $shown = $this->presenter->check($check);
        $wrong = $missing = $photos = $waiting = [];

        foreach ($shown['angles'] as $angle) {
            $label = trim($angle['room'].($angle['name'] === null || $angle['name'] === '' ? '' : ' ('.$angle['name'].')'));
            $shot = $angle['shot'];
            $status = $shot['status'] ?? null;

            if ($shot === null || $shot['photo'] === null) {
                $missing[] = $label;
            } elseif ($status === PhotoShot::CHECKING) {
                $waiting[] = $label;
            } elseif ($status !== PhotoShot::PASS) {
                $wrong[] = $label.': '.$this->because($shot);
            }

            if ($status !== PhotoShot::PASS) {
                $photos[] = ['title' => $label, 'shot_id' => $shot['id'] ?? null, 'reference_id' => $angle['reference']['id'] ?? null];
            }
        }

        $cleared = in_array($check->status, PhotoCheck::CLEARS_A_CLEAN, true);
        $reasons = array_values(array_filter([
            ...$wrong,
            $missing === [] ? null : 'No photo yet of '.Words::list(array_map('lcfirst', $missing), 4),
            $waiting === [] ? null : 'Still being compared: '.Words::list(array_map('lcfirst', $waiting), 4),
        ]));

        $body = $cleared
            ? sprintf('%s is checked: %s.', $name, lcfirst((string) $shown['status_label']))
            : sprintf('%s is unchecked. %s', $name, $reasons === [] ? 'Its check is '.lcfirst((string) $shown['status_label']).'.' : ucfirst(implode('. ', array_map(static fn (string $one): string => rtrim($one, '.'), $reasons))).'.');

        $open = ! $cleared && in_array($check->status, PhotoCheck::OPEN, true);

        $buttons = array_values(array_filter([
            $open && ! $check->isCheckout() && $context->can('inspections.manage')
                ? Blocks::tool('Approve by hand', 'approve_photo_check', ['photo_check_id' => $check->getKey()], [$property->getKey()])
                : null,
            // The photos carry their own way into the check.
            $photos === [] ? Blocks::link('Open the photo check', '/turnovers/photo-checks?check='.$check->getKey()) : null,
        ]));

        return new HomeAnswer(
            $body.($when === null ? '' : ' '.$when),
            array_values(array_filter([
                $photos === [] ? null : Blocks::photos((string) $check->getKey(), $photos),
                $open && ! $context->can('inspections.manage') ? Blocks::notice('Approving it by hand needs a manager. You can take the missing photos again in the supervisor app.') : null,
                $buttons === [] ? null : Blocks::buttons($buttons),
                Blocks::coverage($context),
            ])),
            record: new HomeRecord(HomeRecord::PHOTO_CHECK, (string) $check->getKey(), 'Photo check at '.$name),
            open: $open,
        );
    }

    /** Across several properties: the ones somebody arrives at soon. */
    private function several(HomeContext $context): HomeAnswer
    {
        $arrivals = $context->can('reservations.view')
            ? $this->stays->arrivals($context)->concat($this->stays->arrivals($context, 1))
            : collect();
        $unchecked = $arrivals->filter(fn (Reservation $stay): bool => $this->stays->readiness($stay)['state'] !== HomeStays::READY)->values();

        return new HomeAnswer(
            $unchecked->isEmpty()
                ? ($arrivals->isEmpty() ? 'Nobody arrives today or tomorrow at these properties.' : 'Every place with an arrival today or tomorrow is ready.')
                : Words::spelled($unchecked->count(), 'arrival').' today or tomorrow '.($unchecked->count() === 1 ? 'is' : 'are').' not confirmed ready. Pick one to see its photos.',
            [
                ...($unchecked->isEmpty() ? [] : [Blocks::records(null, $unchecked->map(fn (Reservation $stay): array => $this->arrivalRecord($context, $stay, $this->stays))->all())]),
                Blocks::coverage($context),
            ],
            open: $unchecked->isNotEmpty(),
        );
    }

    private function nextArrival(HomeContext $context, Property $property): ?Reservation
    {
        if (! $context->can('reservations.view')) {
            return null;
        }

        return Reservation::query()
            ->with(['guest', 'unit'])
            ->where('property_id', $property->getKey())
            ->where('status', ReservationStatus::Confirmed->value)
            ->whereBetween('check_in_date', [$property->localNow()->toDateString(), $property->localNow()->addDays(30)->toDateString()])
            ->orderBy('check_in_date')
            ->orderBy('id')
            ->first()
            ?->setRelation('property', $property);
    }

    private function check(HomeContext $context, Property $property, ?Reservation $arrival): ?PhotoCheck
    {
        $picked = $context->record(HomeRecord::PHOTO_CHECK);

        if ($picked !== null) {
            return PhotoCheck::query()->where('property_id', $property->getKey())->whereKey($picked->id)->first();
        }

        if ($arrival !== null && ($check = $this->stays->readiness($arrival)['check']) !== null) {
            return $check;
        }

        // With nobody due, the newest clean's check is the one in question.
        return $arrival !== null ? null : PhotoCheck::query()
            ->where('property_id', $property->getKey())
            ->where('kind', PhotoCheck::CLEANING)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->first();
    }

    private function cleanLine(Reservation $arrival): string
    {
        $readiness = $this->stays->readiness($arrival);

        return HomeStays::checkInWords($arrival).'. '.($readiness['reason'] ?? 'The place is ready.');
    }

    /** @param  array<string, mixed>  $shot */
    private function because(array $shot): string
    {
        $notes = array_values(array_filter(array_map(
            static fn (array $finding): ?string => $finding['status'] === 'open' ? trim((string) ($finding['note'] ?? $finding['fix'])) : null,
            $shot['findings'],
        )));

        return match (true) {
            $notes !== [] => implode('; ', array_slice($notes, 0, 3)),
            trim((string) $shot['reason']) !== '' => trim((string) $shot['reason']),
            trim((string) $shot['summary']) !== '' => trim((string) $shot['summary']),
            $shot['status'] === PhotoShot::RETAKE => 'the photo has to be taken again',
            $shot['status'] === PhotoShot::UNCHECKED => 'the photo could not be compared, so somebody has to look',
            default => 'it does not match the reference photo',
        };
    }
}
