<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Contracts\ReadTool;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Services\HomeAttention;
use App\Domain\Home\Services\HomeStays;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Reservations\Models\Reservation;

/** What the reading tools share. */
abstract class Looks implements ReadTool
{
    public function perAgent(): bool
    {
        return true;
    }

    public function arguments(): array
    {
        return [];
    }

    /** Where a list of several properties says which one a row is about. */
    protected function place(HomeContext $context, ?string $propertyId): ?string
    {
        return $context->properties->count() > 1 ? $context->property($propertyId)?->displayName() : null;
    }

    /** "Loft · 15:00 · Airbnb", without the empty parts. */
    protected function line(?string ...$parts): ?string
    {
        $parts = array_values(array_filter($parts, static fn (?string $part): bool => $part !== null && $part !== ''));

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * A waiting conversation, with what can be done about it from here.
     *
     * @return array<string, mixed>
     */
    protected function threadRecord(HomeContext $context, Conversation $thread): array
    {
        $since = HomeAttention::waitingSince($thread);
        $property = $context->property($thread->property_id);
        $record = new HomeRecord(HomeRecord::CONVERSATION, (string) $thread->getKey(), $thread->displayTitle());

        return Blocks::record(
            title: $thread->displayTitle(),
            subtitle: HomeAttention::why($thread),
            meta: $this->line($this->place($context, $thread->property_id), $since === null ? null : 'waiting since '.Words::until($since)),
            tone: 'warning',
            propertyId: $thread->property_id,
            buttons: [
                $property === null ? null : Blocks::ask('Show the last messages', 'Show me the last 5 messages.', collect([$property]), $record),
                Blocks::link('Open in the inbox', '/inbox?conversation='.$thread->getKey()),
            ],
        );
    }

    /**
     * An arrival, and whether its place is ready.
     *
     * @return array<string, mixed>
     */
    protected function arrivalRecord(HomeContext $context, Reservation $stay, HomeStays $stays): array
    {
        $readiness = $stays->readiness($stay);

        return Blocks::record(
            title: HomeStays::guest($stay),
            subtitle: $readiness['label'].($readiness['reason'] === null ? '' : ': '.$readiness['reason']),
            meta: $this->line(
                $this->place($context, $stay->property_id),
                'check-in '.Words::localTime($stay->arrivalMoment(), $stay->property),
                Words::count((int) $stay->nights, 'night'),
            ),
            tone: match ($readiness['state']) {
                HomeStays::READY => 'good',
                HomeStays::NOT_READY => 'warning',
                default => 'neutral',
            },
            propertyId: $stay->property_id,
            buttons: [
                $readiness['state'] === HomeStays::NOT_READY && $readiness['task'] === null
                    ? Blocks::ask('Why is it unchecked?', 'Why is this apartment still unchecked?', collect([$stay->property]))
                    : null,
                Blocks::link('Open the booking', '/reservations?search='.$stay->confirmation_code),
            ],
        );
    }
}
