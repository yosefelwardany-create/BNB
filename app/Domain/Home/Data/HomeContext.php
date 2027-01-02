<?php

declare(strict_types=1);

namespace App\Domain\Home\Data;

use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Everything a tool is given: who asks, in which account, on which day, and
 * the properties it may look at. A tool never widens it.
 */
final readonly class HomeContext
{
    /** @param  Collection<int, Property>  $properties */
    public function __construct(
        public User $user,
        public Organization $organization,
        public HomeScope $scope,
        public Collection $properties,
        /** The workspace's own day, at midnight in its timezone. */
        public CarbonImmutable $today,
        private Notebook $notes = new Notebook,
    ) {}

    /** @param  Collection<int, Property>  $properties */
    public function only(Collection $properties): self
    {
        return new self($this->user, $this->organization, $this->scope, $properties->values(), $this->today, $this->notes);
    }

    public function about(HomeRecord $record): self
    {
        return new self($this->user, $this->organization, new HomeScope($this->scope->mode, $this->scope->properties, $record), $this->properties, $this->today, $this->notes);
    }

    public function can(string $permission): bool
    {
        $can = app(AccessControl::class)->allowsAny($this->user, explode('|', $permission), $this->organization);

        if ($can) {
            $this->notes->leaned($permission);
        }

        return $can;
    }

    /**
     * The permissions an answer leaned on: the ones that let it show
     * something. Kept with it, so that losing one closes the answer too.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return array{0: T, 1: list<string>}
     */
    public function noting(callable $read): array
    {
        return $this->notes->during($read);
    }

    /**
     * Worked out once for everything one request draws.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function once(string $key, callable $work): mixed
    {
        return $this->notes->once($key, $work);
    }

    /**
     * The day it is where something happens: a property's own, when it is
     * about one property, and the workspace's otherwise.
     */
    public function dayThere(): CarbonImmutable
    {
        return $this->one()?->localNow()->startOfDay() ?? $this->today;
    }

    /** @return list<string> */
    public function ids(): array
    {
        return $this->properties->pluck('id')->values()->all();
    }

    public function property(?string $id): ?Property
    {
        return $id === null ? null : $this->properties->firstWhere('id', $id);
    }

    public function one(): ?Property
    {
        return $this->properties->count() === 1 ? $this->properties->first() : null;
    }

    public function record(string $type): ?HomeRecord
    {
        return $this->scope->record?->type === $type ? $this->scope->record : null;
    }

    public function zone(): string
    {
        return $this->today->getTimezone()->getName();
    }
}
